<?php

declare(strict_types=1);

namespace plugin\cccms\support;

use support\Log;
use support\Redis;
use Throwable;

/**
 * 在线会话登记表（供「在线用户 / 强制下线」使用）。
 *
 * JWT 无状态，这里用 Redis 维护辅助索引：
 *   - `cccms:online:s:{jti}` Hash：租户、用户、IP、UA、登录时间、最后活跃、过期时间；
 *   - `cccms:online:t:{tenantId}` ZSet：member = jti，score = 最后活跃时间；
 *   - `cccms:online:tenants` Set：出现过会话的租户，供 `prune()` 逐租户收敛。
 *
 * **索引按租户分片**：会话列表、强制下线、在线人数都是租户内视图。共用一个全局索引时，
 * 任何拿到 `cccms:online:*` 的租户管理员都能看到别的租户的 IP / UA / 设备指纹，
 * 并按 jti 把别人踢下线 —— 这条路径与「租户是硬边界」的契约直接冲突。
 *
 * 取舍：`touch()` 有 60 秒节流，同时兼作自愈入口（通过鉴权的请求本身即证明会话有效）；
 * 索引 ZSet 不设 TTL，过期成员由列表查询与 `prune()` 清理；Redis 不可用时全部静默降级。
 *
 * **用户维度二级索引** `cccms:online:u:{userId}`（member = jti，score = 登录时间）：
 * 登录时「退掉同设备旧会话」只需要看该用户自己的几条会话，不必扫全局索引。
 * 没有它时每次登录要把**全部**在线会话拉一遍（1000 人在线 = 1001 次 Redis 往返），
 * 登录高峰期会直接压在限流与审计链上。
 *
 * 列表分两条路径：无关键字走 Redis 服务端分页（zRevRange + zCard，不拉全量）；
 * 有关键字则分段扫描（SCAN_BATCH）后应用层过滤、内存分页。
 */
final class OnlineSession
{
    use OnlineSessionQueryTrait;
    use OnlineSessionRowTrait;

    private const SESSION_PREFIX = 'cccms:online:s:';

    /** 在线索引：member = jti，score = 登录时间 */
    private const INDEX_KEY = 'cccms:online:index';

    /** 用户维度索引前缀：`cccms:online:u:{userId}`，只存该用户自己的 jti */
    private const USER_INDEX_PREFIX = 'cccms:online:u:';

    /** 活跃时间刷新间隔（秒）：小于该间隔的请求不写 Redis */
    private const TOUCH_INTERVAL = 60;

    /** 续期互斥锁：同一旧 jti 只允许一个请求完成迁移 */
    private const RENEW_LOCK_PREFIX = 'cccms:online:renew:';

    /** 分段扫描批大小：有关键字过滤 / 清理 / 下线时按这个粒度拉取，避免一次性拉全量 */
    private const SCAN_BATCH = 200;

    /** 单轮 `prune()` 最多做多少次 EXISTS 探活：定时任务要有上界，残留下一轮继续收 */
    private const PRUNE_MAX_CHECKS = 2000;

    /**
     * 「重复提交」判定窗口（秒）：只有**几乎同时**发生的两次登录才算重复提交。
     *
     * 为什么需要它：登录判定只能靠 IP + UA。开发机/IP 未经 `security.trusted_proxies`
     * 透传时，所有人的 IP 都是同一个（127.0.0.1 或反代地址），同款浏览器的 UA 又完全
     * 一样 —— 于是「任何人登录都算同一终端」，谁登录都把别人踢下线（表现为「上去一会儿
     * 就掉」）。真正需要作废旧令牌的只有「连点登录 / 回车提交两次」这种秒级重复。
     */
    private const DUPLICATE_LOGIN_WINDOW = 5;

    /** 支持列头筛选的文本字段（会话 Hash 里可直接做包含匹配） */
    private const FILTER_FIELDS = ['username', 'ip'];

    /**
     * 列头可排序列：前端 prop => `decorate()` 之后的字段名。
     *
     * 会话数据在 Redis Hash 里，没有 SQL 可排，只能在内存里排；
     * 因此排序请求会走「全量扫描 + 排序 + 切片」，未指定排序时仍走 Redis 服务端分页。
     */
    private const SORTABLE = [
        // 在线会话只留「登录时间 / 最后活跃」：用户名、IP、设备等排序没有排障价值
        'login_at' => 'login_at',
        'last_at'  => 'last_at',
    ];

    /**
     * 支持列头筛选的时间字段：入参前缀 => 会话 Hash 里的时间戳字段。
     *
     * 入参形如 `login_start` / `login_end`，比较前统一归一成 Unix 时间戳
     * （Hash 里存的是时间戳，展示时才格式化成字符串）。
     */
    private const RANGE_FIELDS = [
        'login'  => 'login_at',
        'active' => 'last_at',
        'expire' => 'exp',
    ];

    private static function indexKey(): string
    {
        return self::INDEX_KEY;
    }

    /**
     * 登录成功后登记会话。
     *
     * 同一账号在**同一终端**（IP + UA 相同）再次登录时，先退掉该终端上的旧会话：
     * 浏览器只保存一个令牌，旧令牌从这一刻起再也取不到，留在索引里就会表现为
     * 「同一设备两条 admin 记录」，管理员踢它也只是踢一个无人持有的令牌。
     */
    public static function register(
        int $userId,
        string $username,
        string $nickname,
        string $jti,
        string $ip = '',
        string $ua = '',
    ): void {
        if ($jti === '' || $userId <= 0) {
            return;
        }

        $now = time();

        self::retireSameDevice($userId, $ip, $ua, $jti);
        self::writeRow($jti, $userId, $username, $nickname, $ip, $ua, $now, $now + TokenService::ttl());
    }

    /**
     * 处理同一用户在同一终端（IP + UA 相同）上的其他会话。
     *
     * 判定口径只能是 IP + UA —— 这**不足以区分终端**：开发机、以及没配
     * `security.trusted_proxies` 的反代部署里，所有人的 IP 都是同一个，同款浏览器的
     * UA 又完全一样。所以这里按两种语义分别处理：
     *
     *   - 秒级重复提交（连点登录 / 回车两次）：旧的令牌肯定已经拿不到了，直接作废；
     *   - 其余情况（另一个窗口、另一个域名各自登录）：**只从在线列表移除，不作废令牌**。
     *     否则「谁登录就把别人踢下线」，表现为「登录上去一会儿就自动退出」。
     *     旧令牌交给 TTL 自然过期；确实要立刻下线的场景用「强制下线」。
     *
     * UA 为空时无法判定终端，直接跳过（宁可不清理，也不要一次清掉该用户的全部会话）。
     */
    private static function retireSameDevice(int $userId, string $ip, string $ua, string $exceptJti): void
    {
        $ua = mb_substr($ua, 0, 255);
        if ($ua === '') {
            return;
        }

        // 先收集再删除：遍历过程中删除成员会让 ZSet 的 offset 偏移，导致漏扫
        $now   = time();
        $stale = [];
        self::scanUser($userId, static function (string $jti, array $row) use ($userId, $ip, $ua, $exceptJti, $now, &$stale): void {
            if ($jti === $exceptJti || (int)($row['user_id'] ?? 0) !== $userId) {
                return;
            }
            if ((string)($row['ip'] ?? '') !== $ip || (string)($row['ua'] ?? '') !== $ua) {
                return;
            }

            $duplicate = $now - (int)($row['login_at'] ?? 0) <= self::DUPLICATE_LOGIN_WINDOW;
            $stale[]   = [$jti, (int)($row['exp'] ?? 0), $duplicate];
        });

        foreach ($stale as [$oldJti, $exp, $duplicate]) {
            // 踢人必须留痕：这类「莫名其妙掉线」最后都要靠这行才能确认是谁动的
            Log::info(sprintf(
                '[auth] same device session: user=%d ip=%s old_jti=%s action=%s',
                $userId,
                $ip,
                $oldJti,
                $duplicate ? 'revoke' : 'detach'
            ));

            if ($duplicate) {
                TokenBlacklist::revoke($oldJti, $exp);
            }
            self::remove($oldJti);
        }
    }

    /**
     * 刷新活跃时间（带 60 秒节流）。
     *
     * 会话只在登录时登记，这里**不补建**：宁可在列表里少一条，也不要让一个没有
     * 登录入口的 jti 变成孤儿会话（同一用户同设备出现两条记录，就是这么来的）。
     */
    public static function touch(string $jti): void
    {
        if ($jti === '') {
            return;
        }

        try {
            $key  = self::SESSION_PREFIX . $jti;
            $last = Redis::hGet($key, 'last_at');
            if ($last === false || $last === null) {
                return;
            }

            $now = time();
            if ($now - (int)$last < self::TOUCH_INTERVAL) {
                return;
            }

            Redis::hSet($key, 'last_at', (string)$now);
            Redis::expire($key, TokenService::ttl());

            Redis::zAdd(self::indexKey(), $now, $jti);
        } catch (Throwable) {
            // 降级：在线列表属于可观测能力，不该因缓存故障影响业务
        }
    }

    /** 注销单条会话（登出时调用） */
    public static function remove(string $jti): void
    {
        if ($jti === '') {
            return;
        }

        try {
            $key = self::SESSION_PREFIX . $jti;
            // 先读 user_id：删掉明细后就查不到该把这条从用户索引里摘了
            $userId = (int)(Redis::hGet($key, 'user_id') ?: 0);

            Redis::del($key);
            Redis::zRem(self::indexKey(), $jti);
            if ($userId > 0) {
                Redis::zRem(self::USER_INDEX_PREFIX . $userId, $jti);
            }
        } catch (Throwable) {
            // 降级
        }
    }

    /**
     * 滑动续期：把一条在线会话迁到新的 jti（保留登录时间与终端信息）。
     *
     * 续期后令牌的 jti 变了，而在线列表与「强制下线」都以 jti 为准 —— 不迁移的话，
     * 管理员在列表里踢掉的是**已经废弃的旧令牌**，用户手里的新令牌依然有效。
     *
     * 返回 false 表示旧会话不存在或迁移失败：调用方**不应下发**这个新令牌。
     * 否则新 jti 没有对应会话，下次请求会靠 `touch()` 自愈出一条孤儿记录，
     * 表现为同一用户在同一设备上出现两条在线记录。
     */
    public static function rotate(string $oldJti, string $newJti, int $exp): bool
    {
        if ($oldJti === '' || $newJti === '' || $oldJti === $newJti) {
            return false;
        }

        try {
            $key = self::SESSION_PREFIX . $oldJti;
            $row = Redis::hGetAll($key);
            if (!is_array($row) || $row === []) {
                return false;
            }

            $now = time();
            $row['jti']     = $newJti;
            $row['last_at'] = (string)$now;
            $row['exp']     = (string)$exp;

            $newKey = self::SESSION_PREFIX . $newJti;
            Redis::hMSet($newKey, $row);
            Redis::expire($newKey, max(1, $exp - $now));
            Redis::zAdd(self::indexKey(), $now, $newJti);

            Redis::del($key);
            Redis::zRem(self::indexKey(), $oldJti);

            // 用户索引同样要跟着搬家，否则「同设备旧会话」会漏掉、续期后的新令牌也查不到
            $userId = (int)($row['user_id'] ?? 0);
            if ($userId > 0) {
                $userKey = self::USER_INDEX_PREFIX . $userId;
                Redis::zRem($userKey, $oldJti);
                Redis::zAdd($userKey, (int)($row['login_at'] ?? $now), $newJti);
            }

            return true;
        } catch (Throwable) {
            // 降级：不迁移。旧会话仍在，最坏是列表里短暂显示旧令牌
            return false;
        }
    }

    /**
     * 续期互斥：同一旧 jti 只允许一个请求做迁移。
     *
     * 并发请求都带着同一个旧令牌，若各自签发并下发新 jti，Redis 里就会留下多条
     * 该用户的在线记录（浏览器最终只保存其中一个）。Redis 不可用时放行，
     * 避免缓存故障把续期整体拖死。
     */
    public static function lockRenew(string $jti): bool
    {
        if ($jti === '') {
            return true;
        }

        try {
            return (bool)Redis::set(self::RENEW_LOCK_PREFIX . $jti, '1', 'EX', 5, 'NX');
        } catch (Throwable) {
            return true;
        }
    }

    public static function unlockRenew(string $jti): void
    {
        if ($jti === '') {
            return;
        }

        try {
            Redis::del(self::RENEW_LOCK_PREFIX . $jti);
        } catch (Throwable) {
            // 锁会自然过期
        }
    }

    /** 单条会话的令牌过期时间；0 = 会话不存在或无法读取 */
    public static function expiryOf(string $jti): int
    {
        if ($jti === '') {
            return 0;
        }

        try {
            $exp = Redis::hGet(self::SESSION_PREFIX . $jti, 'exp');
            return is_numeric($exp) ? (int)$exp : 0;
        } catch (Throwable) {
            return 0;
        }
    }

    /**
     * 某个用户的全部在线会话（按最后活跃时间倒序）。
     *
     * 供「我的登录设备」自助管理使用：只返回该用户的会话，不暴露他人。
     *
     * @return array<int,array<string,mixed>>
     */
    public static function listOfUser(int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }

        $list = [];
        self::scanAll(static function (string $jti, array $row) use ($userId, &$list): void {
            if ((int)($row['user_id'] ?? 0) === $userId) {
                $list[] = self::decorate($jti, $row);
            }
        });

        return $list;
    }

    /** 单条会话归属的用户 ID；0 = 会话不存在或无法读取 */
    public static function ownerOf(string $jti): int
    {
        if ($jti === '') {
            return 0;
        }

        try {
            $userId = Redis::hGet(self::SESSION_PREFIX . $jti, 'user_id');
            return is_numeric($userId) ? (int)$userId : 0;
        } catch (Throwable) {
            return 0;
        }
    }

    /**
     * 某用户全部在线会话的最晚令牌过期时间；0 = 无在线会话。
     *
     * 供「强制下线」精确设置用户级黑名单 TTL：分界线只需保留到最后一个旧令牌过期。
     */
    public static function maxExpiryOfUser(int $userId): int
    {
        if ($userId <= 0) {
            return 0;
        }

        $max = 0;
        self::scanAll(static function (string $jti, array $row) use ($userId, &$max): void {
            if ((int)($row['user_id'] ?? 0) === $userId) {
                $max = max($max, (int)($row['exp'] ?? 0));
            }
        });

        return $max;
    }

    /**
     * 移除某个用户的全部在线会话。
     *
     * 注意：本方法只负责「从在线列表移除」，真正的**令牌作废**由调用方
     * 配合 `TokenBlacklist::revokeUser()` 完成 —— 两者互补，缺一不可。
     *
     * @return int 移除的会话数
     */
    public static function removeUser(int $userId): int
    {
        if ($userId <= 0) {
            return 0;
        }

        // 先收集再删除：遍历过程中删除成员会让 ZSet 的 offset 偏移，导致漏扫
        $toRemove = [];
        self::scanAll(static function (string $jti, array $row) use ($userId, &$toRemove): void {
            if ((int)($row['user_id'] ?? 0) === $userId) {
                $toRemove[] = $jti;
            }
        });

        foreach ($toRemove as $jti) {
            // 走统一入口：它会按会话明细里的 tenant_id 摘对应分片索引与用户索引
            self::remove($jti);
        }

        return count($toRemove);
    }
}
