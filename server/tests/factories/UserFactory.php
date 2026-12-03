<?php

declare(strict_types=1);

namespace Tests\Factory;

/**
 * 用户工厂。
 *
 * 密码统一用 `password_hash()` 生成真实 bcrypt 值：登录链路的用例要真走
 * `password_verify()`，放假字符串会在「认证通过/拒绝」的断言里产生假绿。
 *
 * 默认 status=1（启用）：这是最小可用账号，需要禁用 / 指定部门的用例自己 override。
 */
final class UserFactory extends Factory
{
    protected static function table(): string
    {
        return 'user';
    }

    protected static function defaults(): array
    {
        $seq = self::nextSequence();

        return [
            'username'   => 'test_user_' . $seq,
            'password'   => password_hash('Test@123456', PASSWORD_DEFAULT),
            'nickname'   => '测试用户' . $seq,
            'email'      => 'test' . $seq . '@example.com',
            'phone'      => '1380000' . str_pad((string)($seq % 10000), 4, '0', STR_PAD_LEFT),
            'status'     => 1,
            'remark'     => 'factory',
            'login_time' => null,
        ];
    }
}
