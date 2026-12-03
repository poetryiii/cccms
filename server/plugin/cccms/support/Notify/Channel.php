<?php

declare(strict_types=1);

namespace plugin\cccms\support\Notify;

/**
 * 通知通道接口（序号 50）。
 *
 * 站内、短信、邮件此前是**三套并列实现**：各自的方法名、返回含义、失败处理都不同，
 * 业务代码想「同时发短信和站内」就得写两段，接入 IM 时再改一遍业务代码。
 *
 * 这里只约定三件事：
 *   - `key()`     通道标识（`site` / `sms` / `mail` / 未来的 `im` …）；
 *   - `enabled()` 通道当前是否可用（配置开关 / 依赖缺失时返回 false，不抛异常）；
 *   - `sendMany()` 批量发送，返回**成功条数**；单条失败不影响其它收件人。
 *
 * 新增通道 = 写一个实现 + `Notifier::register()`（插件 bootstrap 里一行），
 * 业务侧仍然只调 `Notifier::send()`。
 */
interface Channel
{
    /** 通道标识（小写，与 `Notifier::send(..., $only)` 的入参一致） */
    public static function key(): string;

    /** 通道当前是否可用（配置齐全、依赖存在） */
    public static function enabled(): bool;

    /** 该通道能否发给这个收件人（例如短信要求手机号） */
    public static function supports(Recipient $to): bool;

    /**
     * 批量发送。
     *
     * @param  array<int,Recipient> $recipients
     * @return int 成功条数
     */
    public static function sendMany(Notification $message, array $recipients): int;
}
