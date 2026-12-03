<?php

declare(strict_types=1);

use plugin\cccms\support\Migrator;

/**
 * 迁移文件分段（`Migrator::section()`，私有方法按类作用域绑定后调用）。
 *
 * 回归点：切行**不能**用 PCRE 的 `\R`。它在非 UTF-8 模式下把字节 `0x85`（NEL）当换行，
 * 而 `0x85` 是常用汉字的尾字节（「包」= E5 8C 85）。切在字符中间后拼回来的 SQL 里会多出
 * 一个换行，MySQL 报的是 1366 Incorrect string value（指向 remark 列），
 * 真实原因却是「迁移文件的注释或文案里出现了某个汉字」—— 排查成本极高。
 */
return static function (): void {
    suite('迁移文件分段（Migrator::section）');

    $section = Closure::bind(
        static fn (string $sql, string $marker): array => Migrator::section($sql, $marker),
        null,
        Migrator::class
    );

    test('中文里的 0x85 尾字节不会被当成换行', function () use ($section): void {
        $sql = implode("\n", [
            '-- @up',
            '-- 内置黑名单与「不得包含用户名等身份信息」始终生效',
            "UPDATE `t` SET `v` = '需包含大写字母';",
            '-- @down',
            "UPDATE `t` SET `v` = '';",
        ]);

        $up = $section($sql, '@up');
        same(1, count($up), '@up 段应只切出一条语句');
        ok(str_contains($up[0], '需包含大写字母'), '汉字「包」必须完整保留');
        ok(!str_contains($up[0], "\n"), '语句里不应出现被误切出来的换行');
    });
};
