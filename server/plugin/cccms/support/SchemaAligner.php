<?php

declare(strict_types=1);

namespace plugin\cccms\support;

use think\facade\Db;
use Throwable;

/**
 * 把 `schema.sql` 里的 CHECK 约束补齐到存量库。
 *
 * 为什么需要它：`db-upgrade` 只对**全新库**建表，`db-migrate` 只跑显式写的变更。
 * 结果是「schema.sql 里早就有 ck_xxx，但老库从没执行过对应 ALTER」——库看起来能用，
 * 直到依赖约束的工具出事（`SchemaMeta` 读不到枚举 → OpenAPI 文档缺值域、
 * 角色的 `type` 值域为空、部分校验静默失效）。
 *
 * 只补 CHECK，不动列/索引：新增约束对存量数据有校验，失败会明确报错；
 * 加列/改索引的风险与收益不在同一量级，交回 `db-migrate` 显式处理。
 */
final class SchemaAligner
{
    /**
     * @return array{added: array<int,string>, failed: array<int,string>, skipped: int}
     */
    public static function alignChecks(bool $dryRun = false): array
    {
        $definitions = self::definitions();
        if ($definitions === []) {
            return ['added' => [], 'failed' => [], 'skipped' => 0];
        }

        $existing = self::existingCheckNames();

        $added   = [];
        $failed  = [];
        $skipped = 0;

        foreach ($definitions as $item) {
            [$table, $name, $clause] = $item;

            if (isset($existing[$name])) {
                $skipped++;
                continue;
            }

            $sql = "ALTER TABLE `{$table}` ADD CONSTRAINT `{$name}` CHECK {$clause}";

            if ($dryRun) {
                $added[] = $sql;
                continue;
            }

            try {
                Db::execute($sql);
                $added[] = "{$table}.{$name}";
                $existing[$name] = true;
            } catch (Throwable $e) {
                // 存量数据违反约束时 ALTER 会失败：不中断整批，逐条汇报，由人决定清洗还是放弃
                $failed[] = "{$table}.{$name} — " . $e->getMessage();
            }
        }

        return ['added' => $added, 'failed' => $failed, 'skipped' => $skipped];
    }

    /**
     * 从所有插件的 schema.sql 里提取 `[表名, 约束名, CHECK 子句]`。
     *
     * 只认「单行 CHECK」——当前 schema.sql 全部满足；跨行写法会在这里被跳过，
     * 宁可漏一条也不要拼出半截 SQL 去 ALTER 生产库。
     *
     * @return array<int, array{0:string, 1:string, 2:string}>
     */
    private static function definitions(): array
    {
        $out = [];

        foreach (glob(base_path() . '/plugin/*/db/schema.sql') ?: [] as $file) {
            $table = null;
            foreach (preg_split('/\r\n|\n|\r/', (string)file_get_contents($file)) ?: [] as $line) {
                if (preg_match('/CREATE TABLE\s+(?:IF NOT EXISTS\s+)?`?(\w+)`?/i', $line, $m) === 1) {
                    $table = $m[1];
                    continue;
                }

                if ($table === null) {
                    continue;
                }

                if (preg_match('/^\s*CONSTRAINT\s+`(ck_\w+)`\s+CHECK\s+(\(.*\))\s*,?\s*$/i', $line, $m) === 1) {
                    $out[] = [$table, $m[1], rtrim($m[2], ", \t")];
                }
            }
        }

        return $out;
    }

    /**
     * @return array<string, true>
     */
    private static function existingCheckNames(): array
    {
        $rows = Db::query(
            'SELECT CONSTRAINT_NAME AS n FROM information_schema.TABLE_CONSTRAINTS'
            . ' WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_TYPE = ?',
            ['CHECK']
        );

        $out = [];
        foreach ($rows as $row) {
            // think-orm 在 FETCH_OBJ 下返回 stdClass，部分驱动返回数组，两种都接
            $name = is_object($row) ? (string)$row->n : (string)($row['n'] ?? '');
            if ($name !== '') {
                $out[$name] = true;
            }
        }

        return $out;
    }
}
