<?php

declare(strict_types=1);

namespace plugin\cccms\support;

use support\Log;
use support\Redis;
use Throwable;

/**
 * 告警出口（最小可用版）。
 *
 * 为什么需要：指标与日志只解决"能不能查到"，解决不了"出事有没有人知道"。
 * 审计链降级、持续 5xx、队列积压这类事件必须主动推出去。
 *
 * 配置（后台「配置管理」）：
 *   - `alert.enabled`      总开关
 *   - `alert.webhook_url`  POST 目标（IM 机器人 / 自建网关），空则只写日志
 *   - `alert.min_level`    info / warning / critical，低于该级别不推
 *
 * 语义约束（很重要）：
 *   1. **绝不抛异常、绝不阻塞业务** —— 告警失败只能是"没告警"，不能变成"接口 500"。
 *   2. 同一条告警按 `fingerprint` 做 Redis 冷却（默认 5 分钟），
 *      避免故障期间把通道刷爆（刷爆的后果是运维把告警静音，等于没有告警）。
 *      冷却只在 Redis 里判：进程内再存一份"已推过"会让这条告警在整个 worker 生命周期内
 *      只发一次（故障持续时运维收不到第二次），所以不保留进程内记忆。
 */
final class Alert
{
    public const INFO     = 'info';
    public const WARNING  = 'warning';
    public const CRITICAL = 'critical';

    private const LEVELS = [self::INFO => 1, self::WARNING => 2, self::CRITICAL => 3];

    /** 同一指纹的冷却秒数 */
    private const COOLDOWN = 300;

    /**
     * 发送告警。
     *
     * @param string               $title       一句话说明发生了什么
     * @param array<string, mixed> $context     附加上下文（trace_id / user / path 等）
     * @param string               $fingerprint 去重指纹，默认取 title
     */
    public static function send(
        string $title,
        string $level = self::WARNING,
        array $context = [],
        string $fingerprint = ''
    ): void {
        try {
            if (!SysConfig::getBool('alert.enabled', false)) {
                return;
            }
            if ((self::LEVELS[$level] ?? 2) < (self::LEVELS[SysConfig::getString('alert.min_level', self::WARNING)] ?? 2)) {
                return;
            }

            $fingerprint = $fingerprint !== '' ? $fingerprint : $title;
            if (self::coolingDown($fingerprint)) {
                return;
            }

            $text = '[' . strtoupper($level) . '] ' . $title
                . ($context === [] ? '' : ' ' . (string)json_encode($context, JSON_UNESCAPED_UNICODE));

            Log::channel('alert')->error($text);

            $url = SysConfig::getString('alert.webhook_url');
            if ($url !== '') {
                self::post($url, ['text' => $text, 'level' => $level, 'context' => $context]);
            }
        } catch (Throwable) {
            // 告警失败不影响调用方（见类注释第 1 条）
        }
    }

    /** Redis 冷却：跨进程 / 跨实例只推一次 */
    private static function coolingDown(string $fingerprint): bool
    {
        try {
            $key = 'cccms:alert:' . md5($fingerprint);

            return !Redis::set($key, '1', 'EX', self::COOLDOWN, 'NX');
        } catch (Throwable) {
            // Redis 不可用时退化为"每次都推"：宁可多推，不可静默
            return false;
        }
    }

    /** @param array<string, mixed> $payload */
    private static function post(string $url, array $payload): void
    {
        if (!function_exists('curl_init')) {
            return;
        }

        // Webhook 地址来自后台配置，此前这里**完全没有** SSRF 闸：
        // 能改配置的人可以让服务端 POST 到云元数据 / 内网接口。
        // curlOptions() 同时做校验、钉住 DNS、禁 302、限制协议。
        try {
            $guard = UrlGuard::curlOptions(
                $url,
                '告警 Webhook',
                SysConfig::getBool('security.ssrf_allow_private', false)
            );
        } catch (ApiException) {
            return;
        }

        $ch = curl_init($url);
        if ($ch === false) {
            return;
        }

        curl_setopt_array($ch, $guard + [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => (string)json_encode($payload, JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 3,
            CURLOPT_CONNECTTIMEOUT => 2,
        ]);
        curl_exec($ch);
        curl_close($ch);
    }
}
