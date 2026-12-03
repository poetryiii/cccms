<?php

declare(strict_types=1);

namespace plugin\cccms\support\Notify;

/**
 * 一条待发送的通知（与通道无关）。
 *
 * 通道只拿这个对象和收件人，不再自己拼业务字段：这样新增一个通道（IM / 企业微信…）
 * 不需要改任何业务代码，也不需要业务方为每个通道各准备一份参数。
 */
final class Notification
{
    /**
     * @param string                $title   标题（短信通道通常只用它，或 `meta['code']`）
     * @param string                $content 正文（纯文本；邮件通道可另给 `meta['html']`）
     * @param string                $link    站内跳转地址（前端推送据此打开页面）
     * @param string                $event   站内推送事件名（与 `Realtime::publish()` 的 event 对齐）
     * @param array<string,mixed>   $meta    通道专用参数：`id` / `code` / `html` 等
     */
    public function __construct(
        public readonly string $title,
        public readonly string $content = '',
        public readonly string $link = '',
        public readonly string $event = 'notice',
        public readonly array $meta = [],
    ) {
    }

    /** 取通道专用参数 */
    public function meta(string $key, mixed $default = null): mixed
    {
        return $this->meta[$key] ?? $default;
    }

    /** 邮件正文：显式给了 HTML 就用它，否则把纯文本按段落包装（并转义） */
    public function html(): string
    {
        $html = $this->meta('html');
        if (is_string($html) && $html !== '') {
            return $html;
        }

        $body = nl2br(htmlspecialchars($this->content !== '' ? $this->content : $this->title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));

        return '<p>' . $body . '</p>';
    }
}
