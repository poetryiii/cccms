<?php

declare(strict_types=1);

namespace Tests\Factory;

/**
 * 角色工厂。
 *
 * 默认 `data_scope=4`（仅本人）：最保守的档位，越权类用例只要断言"看不到别人的数据"
 * 就成立；需要「全部数据」的用例显式 override —— 让"放开权限"成为用例里可见的一行。
 */
final class RoleFactory extends Factory
{
    protected static function table(): string
    {
        return 'role';
    }

    protected static function defaults(): array
    {
        $seq = self::nextSequence();

        return [
            'name'       => '测试角色' . $seq,
            'code'       => 'test_role_' . $seq,
            'data_scope' => 4,
            'parent_id'  => 0,
            'sort'       => 0,
            'status'     => 1,
            'remark'     => 'factory',
        ];
    }
}
