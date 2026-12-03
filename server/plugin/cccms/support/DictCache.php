<?php

declare(strict_types=1);

namespace plugin\cccms\support;

use support\Redis;
use Throwable;

/**
 * 字典数据缓存（Redis + 版本号失效）。
 *
 * 为什么需要：`GET /dict/data` 被各业务页下拉框反复拉取，字典是典型的高频只读数据，
 * 而 `DictLogic::dataList()` 原先每次直查库（无任何缓存）。
 *
 * 失效沿用 `PermissionCache` 的**全局版本号**范式：
 *   - 版本号是只增不减的整数（`cccms:dict:ver`），缓存键为 `cccms:dict:d:{版本}:{类型ID}`；
 *   - 任何字典类型 / 字典数据的写操作（含软删、分类变更）调用一次 `bump()`，
 *     版本 +1 → 旧键立刻不再被读取，**无需遍历删除**，也不怕漏删；
 *   - 旧的缓存键靠 TTL 自然过期回收；
 *   - 回源统一走 `remember()`：`bump()` 之后同一类型的并发只放一个请求查库（其余短暂等待）。
 *
 * 只缓存**回收站视图之外**的数据（`trashed = true` 时直查库）：回收站是低频管理动作，
 * 缓存它既无收益，又会和「恢复 / 彻底删除」产生更多失效点。
 *
 * Redis 不可用时全部降级：`version()` 返回 0、`load()` 返回 null、`store()` 无操作，
 * 等价于「不使用缓存」，完全退回原先的实时查库行为。
 */
final class DictCache
{
    private const VER_KEY  = 'cccms:dict:ver';
    private const DATA_KEY = 'cccms:dict:d:';

    /** 回源互斥锁：`bump()` 会让**所有**字典类型同时失效，同一类型的并发会一起查库 */
    private const BUILD_LOCK_KEY = 'cccms:dict:lock:';

    /** 回源锁 TTL（秒）：回源只是一条小查询，5 秒足够；持锁进程崩溃也能自动释放 */
    private const BUILD_LOCK_TTL = 5;

    /** 抢不到锁时的等待次数 / 间隔（微秒）：一次回源通常 10ms 内完成 */
    private const WAIT_ATTEMPTS = 3;
    private const WAIT_US = 20000;

    /** 兜底 TTL：即使漏了 `bump()`，字典变更最迟 10 分钟后生效 */
    private const TTL = 600;

    /** 版本号；0 = 不使用缓存（Redis 不可用） */
    public static function version(): int
    {
        try {
            $ver = Redis::get(self::VER_KEY);
        } catch (Throwable) {
            return 0;
        }

        // 键不存在时从 1 开始（不写 Redis，避免读操作产生写）
        return is_numeric($ver) ? (int)$ver : 1;
    }

    /** 版本 +1，使所有字典缓存立即失效。字典相关的写操作都要调用它。 */
    public static function bump(): void
    {
        try {
            if (!is_numeric(Redis::get(self::VER_KEY))) {
                // 首次 bump：直接写成 2，保证「之前按版本 1 缓存的条目」也被作废
                Redis::set(self::VER_KEY, '2');
                return;
            }
            Redis::incr(self::VER_KEY);
        } catch (Throwable) {
            // 降级：不动版本号，靠 TTL 兜底
        }
    }

    /**
     * 读取某字典类型的数据列表。
     *
     * @return array<int,array<string,mixed>>|null null = 未命中 / 不可用
     */
    public static function load(int $typeId): ?array
    {
        $version = self::version();
        if ($version <= 0 || $typeId <= 0) {
            return null;
        }

        try {
            $raw = Redis::get(self::key($version, $typeId));
        } catch (Throwable) {
            return null;
        }

        if (!is_string($raw) || $raw === '') {
            return null;
        }

        $data = json_decode($raw, true);

        return is_array($data) ? $data : null;
    }

    /**
     * 写入某字典类型的数据列表。
     *
     * @param array<int,array<string,mixed>> $list
     */
    public static function store(int $typeId, array $list): void
    {
        $version = self::version();
        if ($version <= 0 || $typeId <= 0) {
            return;
        }

        try {
            Redis::setex(
                self::key($version, $typeId),
                self::TTL,
                (string)json_encode($list, JSON_UNESCAPED_UNICODE)
            );
        } catch (Throwable) {
            // 写失败不影响本次请求
        }
    }

    /**
     * 「读缓存 → 未命中回源 → 写缓存」，回源带互斥锁（防击穿）。
     *
     * 为什么需要：一次 `bump()`（改字典类型 / 数据 / 状态）会让全站所有字典同时失效，
     * 下一秒各页面的下拉框并发请求会各自查一次库。这里让：
     *   1. 抢到锁的请求回源 + 写缓存；
     *   2. 没抢到的短暂等待（最多 ~60ms）后二次读缓存；
     *   3. Redis 不可用（`version() = 0`）时**不等待**，直接回源 —— 否则每个请求都白等。
     *
     * 拿不到锁且等不到结果时仍然自己回源：宁可多查一次库，也不能让下拉框空着（fail-open）。
     *
     * @param  callable():array<int,array<string,mixed>> $compute 回源取数
     * @return array<int,array<string,mixed>>
     */
    public static function remember(int $typeId, callable $compute): array
    {
        $cached = self::load($typeId);
        if ($cached !== null) {
            return $cached;
        }

        $token = self::acquireBuildLock($typeId);
        if ($token !== null) {
            try {
                // double-check：等锁期间可能已有别的请求写好
                $cached = self::load($typeId);
                if ($cached !== null) {
                    return $cached;
                }

                $list = (array)$compute();
                self::store($typeId, $list);

                return $list;
            } finally {
                self::releaseBuildLock($typeId, $token);
            }
        }

        if (self::version() > 0) {
            for ($i = 0; $i < self::WAIT_ATTEMPTS; $i++) {
                usleep(self::WAIT_US);
                $cached = self::load($typeId);
                if ($cached !== null) {
                    return $cached;
                }
            }
        }

        $list = (array)$compute();
        self::store($typeId, $list);

        return $list;
    }

    /**
     * 尝试获取回源锁。
     *
     * @return string|null 锁令牌（释放时校验持有者）；null = 没拿到 / Redis 不可用
     */
    private static function acquireBuildLock(int $typeId): ?string
    {
        if ($typeId <= 0) {
            return null;
        }

        $token = bin2hex(random_bytes(8));

        try {
            // 位置参数写法兼容 phpredis / predis（数组形式 ['nx'] 是 phpredis 专有）
            $ok = Redis::set(self::BUILD_LOCK_KEY . $typeId, $token, 'EX', self::BUILD_LOCK_TTL, 'NX');

            return $ok ? $token : null;
        } catch (Throwable) {
            // Redis 不可用：调用方会走「直接回源」，不能在这里阻塞
            return null;
        }
    }

    /** 释放回源锁（Lua 原子比较：TTL 过期后被别人重新拿到时不会误删） */
    private static function releaseBuildLock(int $typeId, string $token): void
    {
        try {
            Redis::eval(
                "if redis.call('get', KEYS[1]) == ARGV[1] then return redis.call('del', KEYS[1]) else return 0 end",
                1,
                self::BUILD_LOCK_KEY . $typeId,
                $token
            );
        } catch (Throwable) {
            // 释放失败不会死锁（有 TTL），只是把互斥窗口延长到 5 秒
        }
    }

    private static function key(int $version, int $typeId): string
    {
        return self::DATA_KEY . $version . ':' . $typeId;
    }
}
