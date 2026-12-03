<?php

declare(strict_types=1);

use plugin\cccms\support\DataScopeChecker;

/**
 * 数据权限接入检查器自身的回归。
 *
 * 检查器是 CI 门禁（`cccms:doctor` 的 data_scope 分组、`cccms:data-scope-check`），
 * 一旦它自己抛错或静默失效，所有规则等于没有 —— 这里只锁「零 error」。
 *
 * warn 不视为失败：`@data-scope-ignore` 豁免、明确不进数据范围的插件表
 * 都是有意的现状，逐条打在 doctor 输出里由评审确认，不能让用例长期飘红。
 *
 * 需要数据库：受控表名单、`create_by` 列都要查库；库不可用时自动跳过。
 */
return static function (): void {
    suite('数据权限接入检查');

    test('检查器零 error：新增表 / 模型不能靠 warn 掩盖', static function (): void {
        $errors = [];
        foreach (DataScopeChecker::check() as $finding) {
            if (($finding['level'] ?? '') !== 'error') {
                continue;
            }
            $where    = (string)$finding['file'] . ((int)$finding['line'] > 0 ? ':' . $finding['line'] : '');
            $errors[] = $where . ' ' . $finding['msg'];
        }

        same([], $errors, "数据权限接入检查有 error：\n  - " . implode("\n  - ", $errors));
    }, true);
};
