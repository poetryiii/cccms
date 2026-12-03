<?php

declare(strict_types=1);

namespace plugin\cccms\support\Notify;

use plugin\cccms\support\Mailer;

/**
 * 邮件通道：包装现有 `Mailer`（SMTP 配置全部来自 `sys_config`）。
 *
 * 正文优先用 `Notification::html()`：业务已经排好版的走 `meta['html']`，
 * 没排版就按纯文本转义 + 换行包装，避免把用户输入当 HTML 渲染。
 */
final class MailChannel extends AbstractChannel
{
    public static function key(): string
    {
        return 'mail';
    }

    public static function enabled(): bool
    {
        return Mailer::enabled();
    }

    public static function supports(Recipient $to): bool
    {
        return filter_var(trim($to->email), FILTER_VALIDATE_EMAIL) !== false;
    }

    protected static function sendOne(Notification $message, Recipient $to): bool
    {
        return Mailer::send($to->email, $message->title, $message->html());
    }
}
