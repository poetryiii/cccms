<?php

declare(strict_types=1);

use plugin\cccms\support\Migrator;

/**
 * 迁移的「已对齐」容错（`Migrator::errnoOf()` / `isAlreadyApplied()`）+ 迁移文件写法约束。
 *
 * 回归点（线上真踩过）：`20261120180000_drop_tenant` 在 `sys_role` 上报
 * `1091 Can't DROP 'uk_tenant_code'`——存量库里那个唯一键的名字不一样。
 * 当时代码不会分辨「这个索引本来就不存在」，直接把迁移判成中断，而 `ALTER TABLE`
 * 的多动作是**原子**的：DROP INDEX 失败让同语句的 DROP COLUMN 一起没执行，
 * 库就卡在「一半去了租户、一半还留着」的状态上。
 *
 * 两道防线：
 *   ① 执行器按错误码跳过「已对齐」的语句（本测试前半）；
 *   ② 迁移文件里一条 ALTER 只写一个动作，跳过某一条不会连累其他动作（本测试后半）。
 */
return static function (): void {
    suite('迁移「已对齐」容错（Migrator::errnoOf / isAlreadyApplied）');

    test('1091（删索引/删列时对象不存在）判为已对齐', function (): void {
        $e = new RuntimeException(
            "SQLSTATE[42000]: Syntax error or access violation: 1091 Can't DROP 'uk_tenant_code';"
            . ' check that column/key exists'
        );

        same(1091, Migrator::errnoOf($e), 'errno 应从 message 里解析出来');
        ok(Migrator::isAlreadyApplied($e), '缺索引说明这一条已经生效过，必须跳过而不是中断');
    });

    test('建表/加列/加索引/外键/CHECK 的「已存在」都判为已对齐', function (): void {
        $cases = [
            1050 => 'SQLSTATE[42S01]: Base table or view already exists: 1050 Table \'sys_tenant\' already exists',
            1051 => 'SQLSTATE[42S02]: Base table or view not found: 1051 Unknown table \'sys_tenant\'',
            1060 => 'SQLSTATE[42S21]: Column already exists: 1060 Duplicate column name \'tenant_id\'',
            1061 => 'SQLSTATE[42000]: Syntax error or access violation: 1061 Duplicate key name \'uk_code\'',
            1826 => 'SQLSTATE[HY000]: General error: 1826 Duplicate foreign key constraint name \'fk_role\'',
            3822 => 'SQLSTATE[HY000]: General error: 3822 Duplicate check constraint name \'ck_role\'',
        ];

        foreach ($cases as $errno => $message) {
            $e = new RuntimeException($message);
            same($errno, Migrator::errnoOf($e), 'errno 解析');
            ok(Migrator::isAlreadyApplied($e), $errno . ' 应判为已对齐');
        }
    });

    test('真问题不能被吞：1062 唯一键冲突 / 1366 编码错误', function (): void {
        $duplicate = new RuntimeException(
            "SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'admin' for key 'uk_code'"
        );
        ok(!Migrator::isAlreadyApplied($duplicate), '1062 是数据问题，必须中断迁移');

        $encoding = new RuntimeException("SQLSTATE[22007]: Invalid datetime format: 1366 Incorrect string value");
        ok(!Migrator::isAlreadyApplied($encoding), '1366 是编码问题，必须中断迁移');
    });

    test('SQLSTATE 里的 42000 不会被误当成 errno', function (): void {
        same(0, Migrator::errnoOf(new RuntimeException('SQLSTATE[42000]: something went wrong')));
        ok(!Migrator::isAlreadyApplied(new RuntimeException('连接被重置')), '没有错误码一律按失败处理');
    });

    suite('drop_tenant 迁移：一条 ALTER 只做一个动作');

    /** 数「括号深度 0 的逗号」——即一条 ALTER 里的动作个数 - 1 */
    $actionCount = Closure::bind(static function (string $body): int {
        $depth = 0;
        $quote = '';
        $commas = 0;
        $len = strlen($body);

        for ($i = 0; $i < $len; $i++) {
            $ch = $body[$i];
            if ($quote !== '') {
                if ($ch === '\\') {
                    $i++;
                } elseif ($ch === $quote) {
                    $quote = '';
                }
                continue;
            }
            if ($ch === "'" || $ch === '"' || $ch === '`') {
                $quote = $ch;
            } elseif ($ch === '(') {
                $depth++;
            } elseif ($ch === ')') {
                $depth--;
            } elseif ($ch === ',' && $depth === 0) {
                $commas++;
            }
        }

        return $commas + 1;
    }, null, Migrator::class);

    $files = glob(dirname(__DIR__, 2) . '/plugin/cccms/db/migrations/*drop_tenant.sql', GLOB_BRACE) ?: [];
    ok($files !== [], '应能找到 drop_tenant 迁移文件');

    foreach ($files as $file) {
        $rel = str_replace(dirname(__DIR__, 2) . '/', '', str_replace('\\', '/', $file));

        test('每个 ALTER 只有一个动作：' . $rel, function () use ($file, $rel, $actionCount): void {
            $section = Closure::bind(
                static fn (string $sql, string $marker): array => Migrator::section($sql, $marker),
                null,
                Migrator::class
            );

            $sql = (string)file_get_contents($file);
            $bad = [];

            foreach ([Migrator::UP, Migrator::DOWN] as $marker) {
                foreach ($section($sql, $marker) as $statement) {
                    if (preg_match('/^ALTER\s+TABLE\s+(`[^`]+`)\s*(.*)$/is', $statement, $m) !== 1) {
                        continue;
                    }
                    $n = $actionCount($m[2]);
                    if ($n > 1) {
                        $bad[] = $m[1] . '（' . $n . ' 个动作）';
                    }
                }
            }

            ok(
                $bad === [],
                $rel . ' 里仍有多个动作的 ALTER：' . implode('、', $bad)
                . '。多动作是原子的，一条 1091 会连累同语句的其他动作，必须拆开写。'
            );
        });
    }
};
