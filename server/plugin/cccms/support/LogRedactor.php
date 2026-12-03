<?php

declare(strict_types=1);

namespace plugin\cccms\support;

/**
 * 日志敏感字段递归脱敏（写入与归档共用）。
 *
 * 为什么抽出来：写日志时脱敏一次，归档冷数据前必须**再**脱敏一次——
 * 历史记录可能早于脱敏规则的补充，直接归档等于把密码 / token 固化进对象存储。
 * 两条路径共用同一份规则，避免各自维护后漂移。
 *
 * ## 匹配口径：按分隔符切段，不是整串精确比对
 *
 * 配置键都带命名空间（`upload.cos_secret_key`、
 * `mail.password`），整串精确比对一个词完全拦不住 —— 这正是存量
 * `mail.password` / `cos_secret_key` 一直被明文写进 sys_log 的原因。
 * 现在按 `.` `_` `-` 切段后逐段比对，并补一条「结尾是敏感词」的兜底，
 * 覆盖 `accesskeysecret` 这类无分隔写法。
 */
final class LogRedactor
{
    /**
     * 敏感词（小写；切段后逐段比对）。
     *
     * `key` 放进来是刻意偏安全的：`panel_ticket_key`（HMAC 票据密钥）、
     * `access_key`（云厂商 AK）都是凭证，而它们与 `sort_key` 这类普通字段
     * 无法只靠命名区分。误脱敏只会让日志少一点可读性，漏脱敏则是直接泄露。
     */
    private const SENSITIVE = [
        'password', 'passwd', 'pwd', 'secret', 'token', 'key',
        'authorization', 'cookie', 'credential', 'signature',
    ];

    /**
     * 名字里带敏感词、但值是开关 / 算法名 / 状态码的键。
     *
     * 这些脱敏后不会更安全，只会让排查时看不出「到底开没开」——
     * 例如 `token_encrypt_required` 变成 `******`，运维分不清是配错了还是没配。
     */
    private const EXEMPT = [
        'token_encrypt_required', 'token_self_heal', 'token_self_heal_limit',
        'token_self_heal_fail_ttl', 'token_probe_timeout',
        'token_invalid_codes', 'token_check_success_code', 'token_type',
        'access_token_expires_at', 'refresh_token_expires_at',
    ];

    /**
     * 递归脱敏：密码 / token 这类字段可能藏在嵌套结构里。
     *
     * @param  array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function redact(array $data, int $depth = 0): array
    {
        if ($depth > 3) {
            return $data;
        }

        foreach ($data as $key => $value) {
            if (self::isSensitive((string)$key)) {
                $data[$key] = '******';
            } elseif (is_array($value)) {
                $data[$key] = self::redact($value, $depth + 1);
            }
        }

        return $data;
    }

    /**
     * 对 JSON 字符串字段（sys_log.params / result）脱敏。
     *
     * 只有能解析成数组才处理；纯文本 / 非 JSON 原样返回——文本里的密码无法靠 key
     * 识别，强行正则替换会误伤正常内容。
     */
    public static function redactJson(?string $json): ?string
    {
        if ($json === null || $json === '') {
            return $json;
        }

        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return $json;
        }

        return (string)json_encode(
            self::redact($decoded),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
    }

    /**
     * 对任意文本脱敏（`sys_log.result` 用）。
     *
     * 响应体可能是 JSON（信封结构，凭证藏在 `data.token` 里），也可能是纯文本。
     * 两种都要处理，而且**不能只依赖 key 匹配**：认证接口会把 JWT 直接放在
     * `data.token.token` / 顶层 `token` 字段，一旦将来有人改了字段名，
     * 按 key 脱敏就会漏。因此这里再加一道「长得像凭证就抹掉」的正则兜底。
     */
    public static function redactText(?string $raw): string
    {
        if ($raw === null || $raw === '') {
            return '';
        }

        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            $raw = (string)json_encode(
                self::redact($decoded),
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );
        }

        return self::scrub($raw);
    }

    /**
     * 从文本里抹掉形似凭证的片段。
     *
     * 覆盖三类：JWT（`eyJxxx.yyy.zzz`）、`Authorization: Bearer xxx`、
     * 以及 `token=` / `api_key=` 这类 query 形式（SSE/WS 握手票据会进 URL）。
     */
    public static function scrub(string $text): string
    {
        if ($text === '') {
            return $text;
        }

        $patterns = [
            '/eyJ[A-Za-z0-9_\-]{8,}\.[A-Za-z0-9_\-]{8,}\.[A-Za-z0-9_\-]{8,}/' => '[REDACTED_JWT]',
            '/(?i)\b(bearer\s+)[A-Za-z0-9._\-]{8,}/'                          => '$1[REDACTED]',
            '/(?i)\b(token|ticket|api_key|apikey|access_key)=([^&\s"\']{8,})/' => '$1=[REDACTED]',
        ];

        foreach ($patterns as $pattern => $replacement) {
            $text = (string)preg_replace($pattern, $replacement, $text);
        }

        return $text;
    }

    /** 键名是否属于敏感字段（纯函数，便于单测） */
    public static function isSensitive(string $key): bool
    {
        $key = strtolower(trim($key));
        if ($key === '') {
            return false;
        }

        // 豁免项按「整串」或「后缀」比对：配置键带命名空间
        foreach (self::EXEMPT as $exempt) {
            if ($key === $exempt || str_ends_with($key, '.' . $exempt) || str_ends_with($key, '_' . $exempt)) {
                return false;
            }
        }

        if (in_array($key, self::SENSITIVE, true)) {
            return true;
        }

        // 按 . _ - 空白切成词元：upload.cos_secret_key → [upload, cos, secret_key]
        foreach (preg_split('/[._\-\s]+/', $key) ?: [] as $segment) {
            if ($segment !== '' && in_array($segment, self::SENSITIVE, true)) {
                return true;
            }
        }

        // 无分隔写法（accesskeysecret / apppassword / callbacktoken）
        foreach (['password', 'passwd', 'secret', 'token', 'apikey'] as $word) {
            if (str_ends_with($key, $word)) {
                return true;
            }
        }

        return false;
    }
}
