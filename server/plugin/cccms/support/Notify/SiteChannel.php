<?php

declare(strict_types=1);

namespace plugin\cccms\support\Notify;

use plugin\cccms\support\Realtime;

/**
 * 站内通道：走 `Realtime` 的 Redis List 推送给在线用户。
 *
 * 只推在线的人：给全库用户逐个写队列等于用推送制造垃圾，未在线的人下次打开页面
 * 靠未读数拉取 —— 消息本身已经落库（公告 / 待办），推送只负责让角标立刻变。
 */
final class SiteChannel extends AbstractChannel
{
    public static function key(): string
    {
        return 'site';
    }

    public static function enabled(): bool
    {
        return Realtime::enabled();
    }

    public static function supports(Recipient $to): bool
    {
        return $to->userId > 0;
    }

    /**
     * 批量推送：`Realtime::publishMany()` 一次写完所有在线用户的队列，
     * 比逐条 `publish()` 少一半 Redis 往返。
     */
    public static function sendMany(Notification $message, array $recipients): int
    {
        $userIds = [];
        foreach ($recipients as $to) {
            if ($to instanceof Recipient && self::supports($to)) {
                $userIds[] = $to->userId;
            }
        }
        $userIds = array_values(array_unique($userIds));
        if ($userIds === [] || !self::enabled()) {
            return 0;
        }

        Realtime::publishMany($userIds, $message->event, array_merge([
            // 默认负载与历史公告推送保持一致：前端凭 id 判断「哪条消息」、title 直接展示
            'id'      => (int)$message->meta('id', 0),
            'title'   => $message->title,
            'content' => $message->content,
            'link'    => $message->link,
        ], $message->meta));

        return count($userIds);
    }

    /** 站内通道默认走批量发送，不会走到这里（接口要求实现） */
    protected static function sendOne(Notification $message, Recipient $to): bool
    {
        return self::sendMany($message, [$to]) > 0;
    }
}
