<?php

declare(strict_types=1);

namespace plugin\cccms\support\Notify;

use plugin\cccms\support\SmsSender;
use plugin\cccms\support\SysConfig;

/**
 * 短信通道：包装现有 `SmsSender`（网关参数全部来自配置，不绑厂商）。
 *
 * 注意 `SmsSender::send()` 的第二个参数是**验证码**：短信模板通常固定为
 * 「您的验证码是 {code}」，因此这里优先取 `meta['code']`，没有就取标题。
 * 要发长文本通知，应在网关侧另配模板，而不是把整段正文塞进验证码位。
 */
final class SmsChannel extends AbstractChannel
{
    public static function key(): string
    {
        return 'sms';
    }

    public static function enabled(): bool
    {
        return SmsSender::enabled();
    }

    public static function supports(Recipient $to): bool
    {
        return trim($to->mobile) !== '';
    }

    protected static function sendOne(Notification $message, Recipient $to): bool
    {
        $code = (string)$message->meta('code', $message->title !== '' ? $message->title : $message->content);

        return SmsSender::send($to->mobile, $code, SysConfig::getString('sms.sign_name'));
    }
}
