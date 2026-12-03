<?php

declare(strict_types=1);

namespace plugin\cccms\support;

use support\Redis;
use Throwable;

/**
 * 令牌失效名单。
 *
 * JWT 是无状态的：签名有效即通过，服务端没有「会话」可以销毁。所以「登出」与
 * 「强制下线」必须自己记一份失效依据，本类提供两种粒度：
 *
 *   1. **单令牌**（`revoke()`）：按 `jti` 精确作废 —— 登出时使用；
 *   2. **用户级分界线**（`revokeUser()`）：比该时间早签发的**该用户**令牌全部作废 ——
 *      「强制下线」使用。与全局的 `SessionGuard` 是同一套思路，只是作用域收窄到单个用户。
 *
 * 都存 Redis（跨进程共享）。Redis 不可用时**静默降级为不拦截**：
 * 与 `SessionGuard` / `LoginThrottle` 的取舍一致 —— 失效名单属于加固层，
 * 不应因为缓存故障把所有人挡在门外（JWT 自身的签名与过期校验始终生效）。
 */
final class TokenBlacklist
{
    private const JTI_PREFIX  = 'cccms:token:bl:';
    private const USER_PREFIX = 'cccms:token:cut:';

    /**
     * 作废单个令牌；TTL 取「剩余有效期」，令牌自然过期后键自动消失，不留垃圾。
     *
     * 返回 false 表示**没有写成**（Redis 不可用）。调用方分两类：
     *   - 登出 / 强制下线这类「用户以为已经生效」的动作，用 `revokeOrFail()` 直接报错；
     *   - 同设备旧会话清理这类尽力而为的场景，忽略返回值即可。
     */
    public static function revoke(string $jti, int $expiresAt = 0): bool
    {
        if ($jti === '') {
            return true;
        }

        $ttl = $expiresAt > 0 ? $expiresAt - time() : TokenService::ttl();
        if ($ttl <= 0) {
            return true;   // 已过期，无需记录
        }

        try {
            Redis::setex(self::JTI_PREFIX . $jti, $ttl, '1');

            return true;
        } catch (Throwable $e) {
            Degradation::mark('token_blacklist', 'revoke: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * 作废单个令牌，写失败即抛错（503）。
     *
     * 用在高危动作上：登出 / 强制下线如果「返回成功但令牌仍然有效」，
     * 用户会以为什么都没发生，攻击者反而多了一次机会。
     */
    public static function revokeOrFail(string $jti, int $expiresAt = 0): void
    {
        if (!self::revoke($jti, $expiresAt)) {
            throw new ApiException(I18n::t('common.revoke_unavailable'), ErrorCode::SERVICE_UNAVAILABLE);
        }
    }

    /** 该 jti 是否已被作废 */
    public static function isRevoked(string $jti): bool
    {
        if ($jti === '') {
            return false;
        }

        try {
            return (bool)Redis::exists(self::JTI_PREFIX . $jti);
        } catch (Throwable $e) {
            // 读侧保留「按未撤销处理」：把所有人挡在门外比偶尔漏一次更糟。
            // 但必须计数 —— 否则「登出没生效」会被当成玄学。
            Degradation::mark('token_blacklist', 'isRevoked: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * 记录用户级分界线：该用户在此时间之前签发的令牌全部作废。
     *
     * @param int      $at  0 = 当前时间
     * @param int|null $ttl 分界线键的存活秒数；null = 按令牌最大有效期兜底。
     *                      传入「该用户最晚过期令牌的剩余时长」可让键**精确**到期，
     *                      不留多余垃圾（见 `OnlineSession::maxExpiryOfUser`）。
     * @return int 实际写入的时间戳
     */
    public static function revokeUser(int $userId, int $at = 0, ?int $ttl = null): int
    {
        $at = $at > 0 ? $at : time();

        self::writeCutoff($userId, $at, $ttl);

        return $at;
    }

    /**
     * 写入分界线键；返回是否真的写成功。
     *
     * `$ttl <= 0` 视为「已无有效令牌」→ 无需写，按成功处理。
     */
    private static function writeCutoff(int $userId, int $at, ?int $ttl): bool
    {
        $ttl = $ttl !== null ? max(0, $ttl) : TokenService::ttl();
        if ($ttl <= 0) {
            return true;
        }

        try {
            Redis::setex(self::USER_PREFIX . $userId, $ttl, (string)$at);

            return true;
        } catch (Throwable $e) {
            Degradation::mark('token_blacklist', 'revokeUser: ' . $e->getMessage());

            return false;
        }
    }

    /** 用户级分界线；0 = 不限制 */
    public static function userCutoff(int $userId): int
    {
        try {
            $value = Redis::get(self::USER_PREFIX . $userId);
        } catch (Throwable $e) {
            Degradation::mark('token_blacklist', 'userCutoff: ' . $e->getMessage());

            return 0;
        }

        return is_numeric($value) ? (int)$value : 0;
    }

    /**
     * 该签发时间对应用户的令牌是否已被分界线作废。
     *
     * 用 `<=` 而不是 `<`：包含「与分界线同一秒签发」的情况，
     * 否则刚好在同一秒签发的令牌会成为漏网之鱼（与 `SessionGuard` 同一约定）。
     */
    public static function isUserStale(int $userId, int $iat): bool
    {
        $cutoff = self::userCutoff($userId);

        return $cutoff > 0 && $iat <= $cutoff;
    }

    /**
     * 综合判断：单令牌黑名单 + 用户级分界线
     *
     * @param array<string, mixed> $claims
     */
    public static function claimsRevoked(array $claims): bool
    {
        if (self::isRevoked((string)($claims['jti'] ?? ''))) {
            return true;
        }

        $userId = (int)($claims['sub'] ?? 0);

        return $userId > 0 && self::isUserStale($userId, (int)($claims['iat'] ?? 0));
    }

    /**
     * 批量综合判断（单令牌 + 用户级分界线）：给长连接的周期性复检用。
     *
     * 长连接上可能有几百上千个客户端，逐个 `isRevoked()` 就是上千次往返；
     * 这里把 jti 一次 MGET 取回，再对每个**不同的用户**查一次分界线
     * （`revokeUser()` 是「强制下线 / 重置口令」用的，单靠 jti 查不出来）。
     *
     * @param  array<int|string,array{jti?:string,userId?:int,iat?:int}> $subjects 键由调用方自定义
     * @return array<int|string,bool>                                        入参键 => 是否已失效；Redis 不可用时全 false
     */
    public static function claimsRevokedMany(array $subjects): array
    {
        $result = array_fill_keys(array_keys($subjects), false);
        if ($subjects === []) {
            return $result;
        }

        // 1) 单令牌：一次 MGET 取回所有键
        $keys = [];
        foreach ($subjects as $key => $subject) {
            $jti = (string)($subject['jti'] ?? '');
            if ($jti !== '') {
                $keys[$key] = self::JTI_PREFIX . $jti;
            }
        }

        if ($keys !== []) {
            try {
                $values = Redis::mGet(array_values($keys));
                $index  = 0;
                foreach ($keys as $key => $_) {
                    $value          = $values[$index] ?? null;
                    $result[$key]   = $value !== null && $value !== false;
                    $index++;
                }
            } catch (Throwable $e) {
                // 降级：按「未作废」继续（与单条 isRevoked 的取舍一致），但要留痕
                Degradation::mark('token_blacklist', 'claimsRevokedMany: ' . $e->getMessage());
            }
        }

        // 2) 用户级分界线：每个用户只查一次（同一用户的多设备共用）
        $cutoffs = [];
        foreach ($subjects as $key => $subject) {
            if ($result[$key] === true) {
                continue;
            }

            $userId = (int)($subject['userId'] ?? 0);
            if ($userId <= 0) {
                continue;
            }

            if (!array_key_exists($userId, $cutoffs)) {
                $cutoffs[$userId] = self::userCutoff($userId);
            }

            $iat = (int)($subject['iat'] ?? 0);
            if ($cutoffs[$userId] > 0 && $iat <= $cutoffs[$userId]) {
                $result[$key] = true;
            }
        }

        return $result;
    }

    /** 清除用户级分界线（用户重新登录后不再拦截） */
    public static function clearUser(int $userId): void
    {
        try {
            Redis::del(self::USER_PREFIX . $userId);
        } catch (Throwable $e) {
            // 清不掉会让「刚登录就失效」，用户表现为登录后又跳回登录页 —— 必须可观测
            Degradation::mark('token_blacklist', 'clearUser: ' . $e->getMessage());
        }
    }

    /**
     * 记录用户级分界线；写失败即抛错。
     *
     * 重置口令 / 强制下线必须用这个版本：写不进去等于「旧令牌还能用」。
     */
    public static function revokeUserOrFail(int $userId, int $at = 0, ?int $ttl = null): void
    {
        $at = $at > 0 ? $at : time();

        if (!self::writeCutoff($userId, $at, $ttl)) {
            throw new ApiException(I18n::t('common.revoke_unavailable'), ErrorCode::SERVICE_UNAVAILABLE);
        }
    }
}
