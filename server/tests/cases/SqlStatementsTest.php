<?php

declare(strict_types=1);

use plugin\cccms\support\SqlStatements;

/**
 * SQL 切分（`SqlStatements::split()`）。
 *
 * 回归点：**不能按裸分号切**。线上 `php webman cccms:db-upgrade` 报过
 * `1064 ... near ''变更前(节点为空'`，出在
 * `COMMENT '变更前(节点为空; 档位为旧值)'` —— 分号在引号里只是普通字符，
 * 裸 `explode(';')` 把一条 CREATE TABLE 拆成两半，报错位置指向注释里的中文，
 * 看起来像字符集问题，实际是切分器不认引号。
 */
return static function (): void {
    suite('SQL 切分（SqlStatements）');

    $serverDir = dirname(__DIR__, 2);

    test('字符串里的分号不切分（CREATE TABLE 的列注释）', function (): void {
        $sql = implode("\n", [
            'CREATE TABLE IF NOT EXISTS `t` (',
            "  `before_value` varchar(64) NOT NULL DEFAULT '' COMMENT '变更前(节点为空; 档位为旧值)',",
            "  `after_value`  varchar(64) NOT NULL DEFAULT '' COMMENT '变更后(节点为1; 档位为新值)'",
            ") ENGINE=InnoDB COMMENT='角色授权变更流水';",
        ]);

        $statements = SqlStatements::split($sql);
        same(1, count($statements), '整条 CREATE TABLE 应是一句');
        ok(str_contains($statements[0], '档位为新值'), '第二处注释里的分号同样不能切');
        ok(str_ends_with($statements[0], "COMMENT='角色授权变更流水'"), '语句不能停在注释处');
    });

    test('INSERT 值里的分号与引号不被误判', function (): void {
        $sql = "INSERT IGNORE INTO `t` (`k`, `v`) VALUES ('a;b', 'it''s'), (\"c;d\", 'x\\'y');\n"
            . "INSERT IGNORE INTO `t` (`k`) VALUES ('z');";

        $statements = SqlStatements::split($sql);
        same(2, count($statements), '两条 INSERT');
        contains("'a;b'", $statements[0]);
        contains("'it''s'", $statements[0]);
        contains("'z'", $statements[1]);
    });

    test('注释整段剔除，且不把前后 token 粘连', function (): void {
        $sql = implode("\n", [
            '-- 头部说明：这里提到 a;b 也不该切',
            '# 井号注释同样剔除',
            'CREATE TABLE IF NOT EXISTS `t` ( /* 行内块注释 */ `id` bigint NOT NULL )',
            '  -- 中间说明',
            ';',
            '-- 行首紧凑写法（老实现按整行剥掉的形式）',
            '--说明：没有空格',
            'ALTER TABLE `t` ADD COLUMN `n` int NOT NULL DEFAULT 0;',
        ]);

        $statements = SqlStatements::split($sql);
        same(2, count($statements), '应只有 CREATE 与 ALTER 两句');
        ok(str_starts_with($statements[0], 'CREATE TABLE'), '注释必须已被剔除');
        ok(!str_contains($statements[0], '/*'), '块注释不能留在语句里');
        ok(!str_contains($statements[1], '说明'), '紧凑写法也要当注释');
        contains('`id` bigint NOT NULL', $statements[0]);
    });

    test('运算符里的 -- 不算注释', function (): void {
        $statements = SqlStatements::split('UPDATE `t` SET `n` = `n`--1 WHERE `id` = 1;');
        same(1, count($statements));
        contains('`n`--1', $statements[0]);
    });

    test('真实文件：每条语句都以 DDL/DML 关键字开头（没有残片）', function () use ($serverDir): void {
        $files = array_merge(
            glob($serverDir . '/plugin/*/db/schema.sql') ?: [],
            glob($serverDir . '/plugin/*/db/seed.sql') ?: [],
            glob($serverDir . '/plugin/*/db/migrations/*.sql') ?: []
        );
        ok($files !== [], '应能找到 SQL 文件');

        foreach ($files as $file) {
            foreach (SqlStatements::split((string)file_get_contents($file)) as $statement) {
                // 迁移文件的 `-- @up` / `-- @down` 之外只有 SQL，不需要单独处理
                ok(
                    preg_match('/^(SET|CREATE|ALTER|INSERT|REPLACE|UPDATE|DELETE|DROP|TRUNCATE|RENAME)\b/i', $statement) === 1,
                    basename($file) . ' 里出现非语句残片：' . mb_substr($statement, 0, 60)
                );
            }
        }
    });

    test('真实文件：sys_role_grant_log 建表语句完整', function () use ($serverDir): void {
        $schema = (string)file_get_contents($serverDir . '/plugin/cccms/db/schema.sql');

        $hit = null;
        foreach (SqlStatements::split($schema) as $statement) {
            if (str_contains($statement, '`sys_role_grant_log`')) {
                $hit = $statement;
                break;
            }
        }

        ok($hit !== null, 'schema.sql 里应有 sys_role_grant_log');
        contains("COMMENT='角色授权变更流水'", (string)$hit);
        contains('`before_value`', (string)$hit);
        contains('`after_value`', (string)$hit);
    });
};
