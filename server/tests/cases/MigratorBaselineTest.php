<?php

declare(strict_types=1);

use plugin\cccms\support\Migrator;

/**
 * 迁移基线声明（纯静态，不连库）。
 *
 * 回归点：全新库按 schema.sql 建出来的表已经带了一部分迁移后的列，
 * 若 `@schema-baseline` 漏写或写错（尤其是写成未来版本），db-upgrade 要么重放
 * ADD COLUMN 报 1060，要么把「并没写进 schema.sql」的新迁移也跳过。
 */
return static function (): void {
    suite('迁移基线（schema-baseline）');

    test('声明能被解析，且早于基线的迁移文件不得残留', function (): void {
        $baseline = Migrator::schemaBaseline();
        ok($baseline !== null, 'db/schema.sql 顶部必须声明 -- @schema-baseline YYYYMMDDHHMMSS');
        if ($baseline === null) {
            return;
        }
        ok(preg_match('/^\d{14}$/', $baseline) === 1, "基线版本必须是 14 位时间戳：{$baseline}");

        /*
         * 历史迁移的效果已全部合入各插件 schema.sql / seed.sql，文件本身已删除，
         * 所以 `db/migrations/` 为空是正常状态（目录与能力保留，见 .gitkeep）。
         *
         * 有文件时只要求「不早于基线」：基线覆盖过的迁移如果还留在目录里，
         * 说明合入 schema.sql 后忘了删文件 —— 这些文件永远 pending，之后任何人
         * 想把基线抬到更新版本时都会被它们挡住。
         */
        $versions = [];
        foreach (glob(dirname(__DIR__, 2) . '/plugin/*/db/migrations/*.sql') ?: [] as $file) {
            $versions[] = substr(basename($file, '.sql'), 0, 14);
        }
        if ($versions === []) {
            return;
        }
        ok(
            strcmp((string)min($versions), $baseline) >= 0,
            '早于基线 ' . $baseline . ' 的迁移文件应已合入 schema.sql 并删除，实际残留：'
            . implode('、', array_filter($versions, static fn (string $v): bool => strcmp($v, $baseline) < 0))
        );
    });

    test('标记行解析：CRLF、缩进、缺失与非法版本', function (): void {
        same(
            '20261107210000',
            Migrator::schemaBaseline("-- 说明\r\n  --   @schema-baseline 20261107210000\r\n"),
            'CRLF / 缩进 / 多空格也要能识别'
        );
        same(null, Migrator::schemaBaseline('-- 没有声明'), '缺少声明返回 null');
        same(null, Migrator::schemaBaseline('-- @schema-baseline 20261107'), '版本不是 14 位时不能被当成基线');
    });

    test('withinBaseline：等于/早于算覆盖，晚于与非时间戳文件名不算', function (): void {
        ok(Migrator::withinBaseline('20261107210000_device_profile', '20261107210000'), '等于基线 → 覆盖');
        ok(Migrator::withinBaseline('20261105120000_user_list_index', '20261107210000'), '早于基线 → 覆盖');
        ok(!Migrator::withinBaseline('20261108000000_future_change', '20261107210000'), '晚于基线 → 必须重放');
        ok(!Migrator::withinBaseline('not_a_migration', '20261107210000'), '非时间戳文件名 → 必须重放');
    });
};
