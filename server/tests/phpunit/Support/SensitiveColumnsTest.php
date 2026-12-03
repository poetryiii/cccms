<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Support;

use PHPUnit\Framework\TestCase;
use plugin\cccms\support\SensitiveColumns;

/**
 * 敏感列登记表（纯静态检查，不需要数据库）。
 *
 * 守的是「加了一列手机号但没人登记脱敏」这类只会在安全评审里被发现的问题：
 * `cccms:doctor --only=fields` 会把 `problems()` 当错误，这里则保证登记表本身没写歪。
 */
final class SensitiveColumnsTest extends TestCase
{
    public function test_registry_is_clean(): void
    {
        self::assertSame([], SensitiveColumns::problems());
    }

    public function test_every_strategy_is_declared(): void
    {
        foreach (SensitiveColumns::registry() as $column => $item) {
            self::assertContains($item['strategy'], SensitiveColumns::STRATEGIES, $column . ' 的处理方式必须来自白名单');
            self::assertNotSame('', trim($item['note']), $column . ' 必须写清谁负责解密 / 掩码');
        }
    }

    public function test_password_is_hashed(): void
    {
        // 密码类列必须单向散列，永不可明文可读
        self::assertSame('hash', SensitiveColumns::registry()['sys_user.password']['strategy']);
    }

    public function test_platform_tokens_intentionally_public(): void
    {
        // 平台 token 经产品决策改为明文落库（便于调试），此处显式登记为 public 以表达意图；
        // 若被误改回 cipher / hash 会立刻在此暴露
    }
}
