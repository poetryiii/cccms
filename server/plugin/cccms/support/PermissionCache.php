<?php

declare(strict_types=1);

namespace plugin\cccms\support;

use support\Redis;
use Throwable;

/**
 * 角色 / 权限集合缓存（Redis + 版本号失效）。
 *
 * 为什么需要：`CheckLogin` 每个请求都要解析一次用户的角色与权限节点，
 * 角色多的环境下这是固定 3~4 条 SQL。本类把它缓存到 Redis。
 *
 * 缓存失效用**全局版本号**而不是逐用户删除：
 *   - 版本号是一个只增不减的整数（`cccms:auth:ver`），缓存键为
 *     `cccms:auth:ctx:{版本}:{用户ID}`；
 *   - 任何 RBAC 变更（角色、授权节点、菜单、用户角色关系）都会调用一次 `bump()`，
 *     版本 +1 → 旧键立刻不再被读取，**无需遍历删除**，也不怕漏删；
 *   - 旧的缓存键靠 TTL 自然过期回收。
 *
 * ## bump() 什么时候触发
 *
 * 由**写入口**自动触发，业务代码不需要记得调：
 *   - 模型声明 `$invalidatesRbac = true`（Role / RoleNode / UserRole / Menu），
 *     模型 save/delete 走 `BaseModel::onAfterWrite` / `onAfterDelete`；
 *   - 构造器写（`Model::where()->update()` / `insertAll()` / `delete()`）由
 *     `ScopedQuery` 在写入成功后统一调用。
 *
 * 仍然手写 `bump()` 的只有「绕过模型/构造器」的路径：`Db::name()` 直查
 * （MenuLogic）、回收站跨表恢复（RecycleLogic）、扫描同步（PermScanner / MenuSyncer）、
 * 维护模式。新增这类路径时必须自己补一次。
 *
 * 刻意**只缓存「角色 + 权限」**，用户行本身（状态 / 昵称）仍然每请求实时查库：
 * 否则「禁用 / 删除用户立即失效」这条硬约束就会被缓存破坏。
 *
 * Redis 不可用时全部降级：`version()` 返回 0，`load()` 返回 null、`store()` 无操作 ——
 * 等价于「不使用缓存」，完全退回原先的实时查库行为。
 */
final class PermissionCache
{
    private const VER_KEY   = 'cccms:auth:ver';
    private const CTX_KEY   = 'cccms:auth:ctx:';

    /** 构建互斥锁：缓存未命中时只放一个请求回源，其余短暂等待 */
    private const BUILD_LOCK_KEY = 'cccms:auth:lock:';

    /** 构建锁 TTL：构建只是 3~4 条 SQL，5 秒足够；进程崩溃也能自动释放 */
    private const BUILD_LOCK_TTL = 5;

    /** 兜底 TTL：即使漏了 `bump()`，权限变更最迟 5 分钟后生效 */
    private const TTL = 300;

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

    /**
     * 缓存是否可用（Redis 是否可达）。
     *
     * `load()` 返回 null 有两种含义：**没缓存** 与 **Redis 不可用**。
     * 前者值得等一下别的请求构建，后者等待纯属白等，调用方靠这个区分。
     */
    public static function enabled(): bool
    {
        return self::version() > 0;
    }

    /**
     * 尝试获取「构建缓存」互斥锁。
     *
     * 典型场景：一次 `bump()` 之后所有在线用户的缓存同时失效，
     * 下一秒的并发请求会各自跑 3~4 条 SQL 把库压住（缓存击穿）。
     * 拿到锁的请求负责回源 + 写缓存，其余请求短暂等待后直接读结果。
     *
     * @return string|null 锁令牌（释放时校验持有者）；null = 没拿到 / Redis 不可用
     */
    public static function acquireBuildLock(int $userId): ?string
    {
        if ($userId <= 0) {
            return null;
        }

        $token = bin2hex(random_bytes(8));
        try {
            // 位置参数写法兼容 phpredis / predis（数组形式 ['nx'] 是 phpredis 专有）
            $ok = Redis::set(self::BUILD_LOCK_KEY . $userId, $token, 'EX', self::BUILD_LOCK_TTL, 'NX');

            return $ok ? $token : null;
        } catch (Throwable) {
            // Redis 不可用：调用方会走「直接回源」，不能在这里阻塞
            return null;
        }
    }

    /** 释放构建锁（Lua 原子比较：TTL 过期后被别人重新拿到时不会误删） */
    public static function releaseBuildLock(int $userId, string $token): void
    {
        try {
            Redis::eval(
                "if redis.call('get', KEYS[1]) == ARGV[1] then return redis.call('del', KEYS[1]) else return 0 end",
                1,
                self::BUILD_LOCK_KEY . $userId,
                $token
            );
        } catch (Throwable) {
            // 释放失败不会死锁（有 TTL），只是把互斥窗口延长到 5 秒
        }
    }

    /**
     * 版本 +1，使所有权限缓存立即失效。
     *
     * 正常情况下**不应手写调用**：RBAC 相关表（Role / RoleNode / UserRole / Menu）的写入
     * 会在 `BaseModel` 事件与 `ScopedQuery` 里自动触发（见类注释）。
     * 只有绕过模型/构造器的路径（`Db::name()` 直查、跨表恢复、扫描同步）才需要显式调用。
     */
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
     * 读取缓存。
     *
     * @return array{roleIds:array<int,int>,roles:array<int,string>,permissions:array<int,string>,superAdmin:bool,readOnly:bool}|null
     */
    public static function load(int $userId): ?array
    {
        $version = self::version();
        if ($version <= 0 || $userId <= 0) {
            return null;
        }

        try {
            $raw = Redis::get(self::key($version, $userId));
        } catch (Throwable) {
            return null;
        }

        if (!is_string($raw) || $raw === '') {
            return null;
        }

        $data = json_decode($raw, true);

        // 五个键缺一不可：老版本写入的条目可能没有 superAdmin / readOnly，
        // 直接返回会让调用方读到未定义下标（PHP 8 是 warning，值却成了 null → 被当成非超管 / 非只读）。
        // 缺键按「缓存未命中」处理，让本次请求回源重建 —— 这也是发版时让新字段立即生效的兜底。
        $keys = ['roleIds', 'roles', 'permissions', 'superAdmin', 'readOnly'];
        if (!is_array($data) || count(array_diff($keys, array_keys($data))) > 0) {
            return null;
        }

        return $data;
    }

    /**
     * 写入缓存。
     *
     * @param array{roleIds:array<int,int>,roles:array<int,string>,permissions:array<int,string>,superAdmin:bool,readOnly:bool} $data
     */
    public static function store(int $userId, array $data): void
    {
        $version = self::version();
        if ($version <= 0 || $userId <= 0) {
            return;
        }

        try {
            Redis::setex(
                self::key($version, $userId),
                self::TTL,
                (string)json_encode($data, JSON_UNESCAPED_UNICODE)
            );
        } catch (Throwable) {
            // 写失败不影响本次请求
        }
    }

    private static function key(int $version, int $userId): string
    {
        return self::CTX_KEY . $version . ':' . $userId;
    }
}
