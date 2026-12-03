<?php

declare(strict_types=1);

namespace plugin\cccms\support;

use support\Redis;
use Throwable;

/**
 * 在线会话：单会话行的读写、探活与展示字段加工。
 *
 * `writeRow()` / `rawRow()` 是唯一接触 Redis 结构的两个入口；
 * `decorate()` 负责补齐 UA 解析、浏览器名、创建时间等**只用于展示**的字段，
 * 所以它允许失败（拿不到就留空），不影响会话是否有效。
 *
 * 由 `OnlineSession` 组合。
 */
trait OnlineSessionRowTrait
{
    /**
     * 遍历**该用户**的全部会话（按登录时间倒序），对每条存在的会话回调。
     *
     * 相比扫全局索引，这里的规模是「一个人的会话数」（通常 1~3 条），
     * 登录路径上是 1 次 ZREVRANGE + N 次 HGETALL，而不是 1 + 全站在线数。
     *
     * 已知降级：升级前就已存在的在线会话不在用户索引里，其旧令牌不会被主动摘除，
     * 要等一次重新登录（或令牌过期）才进入索引。代价只是列表里短暂多一条记录，
     * 不会误踢人 —— 所以不做「索引为空就回退扫全局」这种会在高峰期打满 Redis 的兜底。
     *
     * @param callable(string,array<string,mixed>):void $visitor
     */
    private static function scanUser(int $userId, callable $visitor): void
    {
        if ($userId <= 0) {
            return;
        }

        try {
            $members = Redis::zRevRange(self::USER_INDEX_PREFIX . $userId, 0, -1);
        } catch (Throwable) {
            return;
        }

        foreach ((array)$members as $jti) {
            $jti = (string)$jti;
            $row = self::rawRow($jti);

            // null = Redis 异常（不可判断）；[] = 明细已过期（本应被写侧清理掉）
            if ($row === null || $row === []) {
                continue;
            }

            $visitor($jti, $row);
        }
    }

    /**
     * 分段遍历全部索引成员（按活跃倒序），对每条**存在**的会话回调。
     *
     * 读到已过期的会话（Hash 已消失）时只记录、不删除 —— 遍历过程中删除成员
     * 会改变 ZSet 的 offset，导致漏扫；清理由调用方拿返回值统一执行。
     *
     * @param callable(string,array<string,mixed>):void $visitor
     * @return array<int,string> 本次发现的僵尸 jti（明细已过期，索引待摘）
     */
    private static function scanAll(callable $visitor): array
    {
        $start   = 0;
        $orphans = [];

        while (true) {
            try {
                $members = Redis::zRevRange(self::indexKey(), $start, $start + self::SCAN_BATCH - 1);
            } catch (Throwable) {
                return $orphans;
            }

            if (!is_array($members) || $members === []) {
                return $orphans;
            }

            foreach ($members as $jti) {
                $jti = (string)$jti;
                $row = self::rawRow($jti);

                // 读取失败（null）无法判断是否过期：跳过且**不**清理
                if ($row === null) {
                    continue;
                }
                if ($row === []) {
                    $orphans[] = $jti;
                    continue;
                }

                $visitor($jti, $row);
            }

            if (count($members) < self::SCAN_BATCH) {
                return $orphans;
            }
            $start += self::SCAN_BATCH;
        }
    }

    /**
     * 一批 jti → [已格式化列表, 僵尸 jti]。
     *
     * @param array<string, mixed> $jtis
     * @return array{0:array<int,array<string,mixed>>,1:array<int,string>}
     */
    private static function hydrate(array $jtis): array
    {
        $list    = [];
        $orphans = [];

        foreach ($jtis as $jti) {
            $jti = (string)$jti;
            $row = self::rawRow($jti);

            // 读取失败（null）：当页跳过但**不**清理，避免 Redis 抖动时误删活跃成员
            if ($row === null) {
                continue;
            }

            // 明细已过期（空 Hash）：索引里是僵尸成员，交给调用方顺手摘掉
            if ($row === []) {
                $orphans[] = $jti;
                continue;
            }

            $list[] = self::decorate($jti, $row);
        }

        return [$list, $orphans];
    }

    /**
     * 写入一条会话明细，并把 jti 挂到活跃索引上。
     *
     * 登录登记（`register`）与自愈回填（`touch`）共用：两者只是 `login_at` / `exp` 的来源不同
     * —— 前者取「此刻」，后者取令牌声明里的 `iat` / `exp`。
     *
     * @param int $loginAt   会话签发时间
     * @param int $expiresAt 令牌过期时间
     */
    private static function writeRow(
        string $jti,
        int $userId,
        string $username,
        string $nickname,
        string $ip,
        string $ua,
        int $loginAt,
        int $expiresAt,
    ): void {
        if ($jti === '' || $userId <= 0) {
            return;
        }

        $now = time();
        // 令牌已过期就没有登记的意义：写进去也会立刻被 TTL 清掉
        if ($expiresAt <= $now) {
            return;
        }

        try {
            $key = self::SESSION_PREFIX . $jti;
            Redis::hMSet($key, [
                'user_id'  => (string)$userId,
                'username' => $username,
                'nickname' => $nickname,
                'jti'      => $jti,
                'ip'       => $ip,
                'ua'       => mb_substr($ua, 0, 255),
                'login_at' => (string)$loginAt,
                'last_at'  => (string)$now,
                // 令牌过期时间：强下线黑名单据此精确计算 TTL，不再按整个有效期兜底
                'exp'      => (string)$expiresAt,
            ]);
            // Hash 存活期跟着令牌剩余有效期走，不让会话明细比令牌活得久
            Redis::expire($key, $expiresAt - $now);
            Redis::zAdd(self::indexKey(), $now, $jti);

            // 用户维度索引（score = 登录时间）：登录时只查这几条，不必扫全站。
            // 先按「必然过期」的阈值清一次，避免索引只增不减；整体再挂个宽松 TTL 兜底。
            $userKey = self::USER_INDEX_PREFIX . $userId;
            Redis::zRemRangeByScore($userKey, '-inf', (string)max(0, $now - TokenService::ttl() - 60));
            Redis::zAdd($userKey, $loginAt, $jti);
            Redis::expire($userKey, TokenService::ttl() * 2);
        } catch (Throwable) {
            // 降级：不登记
        }
    }

    /**
     * 读取单条会话明细。
     *
     * 区分两种「读不到」，调用方据此决定能否清理索引：
     *   - `null` —— Redis 异常，无法判断，**不可**当作过期；
     *   - `[]`   —— 明细键已消失（TTL 到期），索引里是僵尸成员。
     *
     * @return array<string,mixed>|null
     */
    private static function rawRow(string $jti): ?array
    {
        try {
            $row = Redis::hGetAll(self::SESSION_PREFIX . $jti);
        } catch (Throwable) {
            return null;
        }

        return is_array($row) ? $row : [];
    }

    /**
     * 从活跃索引里摘掉僵尸成员。
     *
     * @param array<int,string> $jtis
     * @return int 实际摘掉的条数
     */
    private static function dropOrphans(array $jtis): int
    {
        $removed = 0;
        $key     = self::indexKey();

        foreach ($jtis as $jti) {
            try {
                $removed += (int)Redis::zRem($key, $jti);
            } catch (Throwable) {
                // 忽略单条失败
            }
        }

        return $removed;
    }

    /**
     * @param array<string,mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function decorate(string $jti, array $row): array
    {
        $ua     = (string)($row['ua'] ?? '');
        $client = self::parseUa($ua);

        return [
            'jti'       => $jti,
            'user_id'   => (int)($row['user_id'] ?? 0),
            'username'  => (string)($row['username'] ?? ''),
            'nickname'  => (string)($row['nickname'] ?? ''),
            'ip'        => (string)($row['ip'] ?? ''),
            'ua'        => $ua,
            'device'    => $client['device'],
            'os'        => $client['os'],
            'browser'   => $client['browser'],
            'login_at'  => self::date((int)($row['login_at'] ?? 0)),
            'last_at'   => self::date((int)($row['last_at'] ?? 0)),
            // 令牌过期时间（签发时固定，`touch()` 不延长）
            'expire_at' => self::date((int)($row['exp'] ?? 0)),
        ];
    }

    /**
     * 列头筛选匹配：文本字段包含匹配、时间字段落在区间内，字段之间是 AND。
     *
     * 时间比较用的是 Hash 里的原始时间戳字段（`login_at` / `last_at` / `exp`），
     * 不是 `decorate()` 格式化后的字符串。
     *
     * @param array<string,mixed> $row
     * @param array{text:array<string,string>,ranges:array<string,array{0:int,1:int}>} $filters
     */
    private static function match(array $row, array $filters): bool
    {
        foreach ($filters['text'] as $field => $keyword) {
            if (!str_contains((string)($row[$field] ?? ''), $keyword)) {
                return false;
            }
        }

        foreach ($filters['ranges'] as $field => [$from, $to]) {
            $value = (int)($row[$field] ?? 0);
            // 该会话没有这个时间点（如未设置过期时间）：不满足范围条件
            if ($value <= 0) {
                return false;
            }
            if ($from > 0 && $value < $from) {
                return false;
            }
            if ($to > 0 && $value > $to) {
                return false;
            }
        }

        return true;
    }

    /**
     * 从 UA 派生终端信息（设备类型 / 操作系统 / 浏览器）。
     *
     * 只存 UA、展示时再派生：UA 解析规则调整后已有记录同样生效。
     *
     * @return array{device:string,os:string,browser:string}
     */
    private static function parseUa(string $ua): array
    {
        $s = strtolower($ua);

        $device = '电脑';
        if ($s === '') {
            $device = '未知';
        } elseif (self::containsAny($s, ['bot', 'spider', 'crawler', 'curl/', 'wget/', 'python-requests', 'headless'])) {
            $device = '爬虫';
        } elseif (str_contains($s, 'ipad') || (str_contains($s, 'android') && !str_contains($s, 'mobile'))) {
            $device = '平板';
        } elseif (self::containsAny($s, ['mobile', 'iphone', 'ipod', 'android', 'windows phone'])) {
            $device = '移动端';
        }

        $os = '';
        if (self::containsAny($s, ['iphone', 'ipad', 'ipod'])) {
            $os = 'iOS';
        } elseif (str_contains($s, 'harmony')) {
            $os = 'HarmonyOS';
        } elseif (str_contains($s, 'android')) {
            $os = 'Android';
        } elseif (str_contains($s, 'windows')) {
            $os = 'Windows';
        } elseif (str_contains($s, 'mac os x') || str_contains($s, 'macintosh')) {
            $os = 'macOS';
        } elseif (str_contains($s, 'linux')) {
            $os = 'Linux';
        }

        return ['device' => $device, 'os' => $os, 'browser' => self::detectBrowser($s)];
    }

    /** @param string $s 已转小写的 UA；顺序敏感：微信/Edge 等的 UA 里同时含有 Chrome/Safari */
    private static function detectBrowser(string $s): string
    {
        if (str_contains($s, 'micromessenger')) {
            return '微信';
        }
        if (self::containsAny($s, ['edg/', 'edga', 'edgios'])) {
            return 'Edge';
        }
        if (str_contains($s, 'opr/') || str_contains($s, 'opera')) {
            return 'Opera';
        }
        if (str_contains($s, 'firefox/') || str_contains($s, 'fxios')) {
            return 'Firefox';
        }
        if (str_contains($s, 'chrome/') || str_contains($s, 'crios')) {
            return 'Chrome';
        }
        if (str_contains($s, 'safari/')) {
            return 'Safari';
        }
        if (str_contains($s, 'msie') || str_contains($s, 'trident/')) {
            return 'IE';
        }

        return '其他';
    }

    /** @param string[] $needles */
    private static function containsAny(string $haystack, array $needles): bool
    {
        foreach ($needles as $needle) {
            if (str_contains($haystack, $needle)) {
                return true;
            }
        }

        return false;
    }

    private static function date(int $timestamp): string
    {
        return $timestamp > 0 ? date('Y-m-d H:i:s', $timestamp) : '';
    }
}
