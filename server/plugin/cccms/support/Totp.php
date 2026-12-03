<?php

declare(strict_types=1);

namespace plugin\cccms\support;

use support\Redis;
use Throwable;

/**
 * TOTP（RFC 6238）双因子。
 *
 * 为什么自己写而不用第三方库：算法只有 40 行（HMAC-SHA1 + Base32 + 时间片），
 * 而多一个依赖就多一条供应链风险 —— 这个类恰好是「验证第二个因子」的代码，
 * 不值得为了省 40 行引入一个能读到明文的包。
 *
 * 三条工程约束：
 *   1. **±1 个时间片**容忍客户端时钟漂移（默认 30s，容差 30s），再多就等于削弱因子；
 *   2. **同一时间片只能用一次**（`consume()` 用 Redis NX 记录），否则截获一次验证码
 *      就能在 30 秒内重放；
 *   3. 密钥用 `Cipher`（AES-256-GCM）落库，未配置 `DATA_ENCRYPT_KEY` 时**拒绝启用**
 *      而不是明文存 —— 明文存等同于「拿到库就读得到所有人的第二因子」。
 */
final class Totp
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    /** 时间片长度（秒） */
    public const PERIOD = 30;

    /** 验证码位数 */
    public const DIGITS = 6;

    /** 允许的时间片偏移（±1） */
    public const WINDOW = 1;

    /** 生成 160 bit 密钥（RFC 4226 建议） */
    public static function generateSecret(): string
    {
        return self::base32Encode(random_bytes(20));
    }

    /** 指定时间片（或当前时间）的验证码 */
    public static function code(string $secret, ?int $timeSlice = null): string
    {
        $slice = $timeSlice ?? intdiv(time(), self::PERIOD);
        $key   = self::base32Decode($secret);
        $bin   = pack('N*', 0) . pack('N*', $slice);
        $hash  = hash_hmac('sha1', $bin, $key, true);

        $offset = ord($hash[19]) & 0x0F;
        $value  = ((ord($hash[$offset]) & 0x7F) << 24)
            | ((ord($hash[$offset + 1]) & 0xFF) << 16)
            | ((ord($hash[$offset + 2]) & 0xFF) << 8)
            | (ord($hash[$offset + 3]) & 0xFF);

        return str_pad((string)($value % (10 ** self::DIGITS)), self::DIGITS, '0', STR_PAD_LEFT);
    }

    /** 纯校验（不防重放）；生产路径请用 `consume()` */
    public static function verify(string $secret, string $code, int $window = self::WINDOW): bool
    {
        return self::matchSlice($secret, $code, $window) !== null;
    }

    /**
     * 校验并消费一个时间片（防重放）。
     *
     * Redis 不可用时降级为「只校验不防重放」并计数：双因子不能因为缓存故障整体失效，
     * 但重放窗口会变宽，必须可观测。
     */
    public static function consume(int $userId, string $secret, string $code): bool
    {
        $slice = self::matchSlice($secret, $code, self::WINDOW);
        if ($slice === null) {
            return false;
        }

        try {
            // 一个时间片一个键：不同时间片不会互相覆盖，同片重放直接失败
            $ok = (bool)Redis::set(
                'cccms:totp:used:' . $userId . ':' . $slice,
                '1',
                'EX',
                (self::WINDOW * 2 + 1) * self::PERIOD,
                'NX'
            );
            if (!$ok) {
                return false;
            }
        } catch (Throwable $e) {
            Degradation::mark('totp', 'replay guard unavailable: ' . $e->getMessage());
        }

        return true;
    }

    /** otpauth:// 供二维码使用 */
    public static function uri(string $secret, string $account, string $issuer): string
    {
        return sprintf(
            'otpauth://totp/%s:%s?secret=%s&issuer=%s&algorithm=SHA1&digits=%d&period=%d',
            rawurlencode($issuer),
            rawurlencode($account),
            $secret,
            rawurlencode($issuer),
            self::DIGITS,
            self::PERIOD
        );
    }

    /** 命中的时间片；不匹配返回 null */
    private static function matchSlice(string $secret, string $code, int $window): ?int
    {
        $code = preg_replace('/\D/', '', $code) ?? '';
        if (strlen($code) !== self::DIGITS || $secret === '') {
            return null;
        }

        $now = intdiv(time(), self::PERIOD);
        for ($offset = -$window; $offset <= $window; $offset++) {
            $slice = $now + $offset;
            if (hash_equals(self::code($secret, $slice), $code)) {
                return $slice;
            }
        }

        return null;
    }

    public static function base32Encode(string $data): string
    {
        $bits = '';
        foreach (str_split($data) as $char) {
            $bits .= str_pad(decbin(ord($char)), 8, '0', STR_PAD_LEFT);
        }

        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= self::ALPHABET[bindec(str_pad($chunk, 5, '0', STR_PAD_RIGHT))];
        }

        return $out;
    }

    public static function base32Decode(string $encoded): string
    {
        $encoded = strtoupper(preg_replace('/[^A-Z2-7]/i', '', $encoded) ?? '');
        if ($encoded === '') {
            return '';
        }

        $bits = '';
        foreach (str_split($encoded) as $char) {
            $index = strpos(self::ALPHABET, $char);
            if ($index === false) {
                continue;
            }
            $bits .= str_pad(decbin($index), 5, '0', STR_PAD_LEFT);
        }

        $out = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $out .= chr(bindec($byte));
            }
        }

        return $out;
    }
}
