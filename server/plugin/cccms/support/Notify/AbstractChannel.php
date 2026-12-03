<?php

declare(strict_types=1);

namespace plugin\cccms\support\Notify;

use support\Log;
use Throwable;

/**
 * 通道基类：默认逐条发送，子类只需要实现 `sendOne()`。
 *
 * 失败处理统一在这里：**单条失败不中断整批**（一个手机号停机不该让同批 200 人收不到），
 * 也不向上抛 —— 通知是业务的附属动作，不能反过来让发布 / 审批失败。
 */
abstract class AbstractChannel implements Channel
{
    public static function sendMany(Notification $message, array $recipients): int
    {
        $sent = 0;
        foreach ($recipients as $to) {
            if (!$to instanceof Recipient || !self::supports($to)) {
                continue;
            }
            try {
                if (static::sendOne($message, $to)) {
                    $sent++;
                }
            } catch (Throwable $e) {
                Log::warning('notify[' . static::key() . '] send failed: ' . $e->getMessage());
            }
        }

        return $sent;
    }

    /** 单条发送；返回是否成功 */
    abstract protected static function sendOne(Notification $message, Recipient $to): bool;
}
