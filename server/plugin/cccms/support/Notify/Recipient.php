<?php

declare(strict_types=1);

namespace plugin\cccms\support\Notify;

use InvalidArgumentException;

/**
 * 通知收件人：同一个人的三种可达方式（站内用户 ID / 手机号 / 邮箱）。
 *
 * 各通道按自己需要的字段判断 `supports()`：站内要 `userId`，短信要 `mobile`，
 * 邮件要 `email`。缺哪个就跳过哪个通道，而不是整条通知失败 ——
 * 「这个用户没填手机号」不该让站内消息也发不出去。
 */
final class Recipient
{
    public function __construct(
        public readonly int $userId = 0,
        public readonly string $name = '',
        public readonly string $mobile = '',
        public readonly string $email = '',
    ) {
    }

    /**
     * 宽松构造：接受 `Recipient` / 用户 id / 用户数组（`id, nickname, mobile, email`）。
     */
    public static function of(mixed $value): self
    {
        if ($value instanceof self) {
            return $value;
        }
        if (is_int($value) || (is_string($value) && ctype_digit($value))) {
            return new self((int)$value);
        }
        if (is_array($value)) {
            return new self(
                (int)($value['id'] ?? $value['user_id'] ?? 0),
                (string)($value['nickname'] ?? $value['username'] ?? $value['name'] ?? ''),
                (string)($value['mobile'] ?? $value['phone'] ?? ''),
                (string)($value['email'] ?? '')
            );
        }

        throw new InvalidArgumentException('收件人必须是 Recipient / 用户 ID / 用户数组');
    }

    /** 是否至少有一种可达方式（三种都没有的收件人直接跳过） */
    public function reachable(): bool
    {
        return $this->userId > 0 || $this->mobile !== '' || $this->email !== '';
    }
}
