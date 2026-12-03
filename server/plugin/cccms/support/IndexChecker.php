<?php

declare(strict_types=1);

namespace plugin\cccms\support;

/**
 * 索引命名与覆盖的静态检查（doctor `index` 分组）。
 *
 * ## 为什么需要它
 *
 * ## 规则
 *
 * 1. 普通索引名以 `idx_` 开头，唯一键以 `uk_` 开头（`PRIMARY` 除外）；
 * 2. 同一张表内索引名不得重复（MySQL 会直接报错，但 schema 是手写的，早发现早改）；
 * 3. 同一张表内不允许两个索引的列完全相同（冗余索引：白占空间、拖慢写入）。
 *
 * 全部读 `db/schema.sql`（声明），不连库 —— 与 doctor 其他静态分组同口径，
 * 线上库是否跟上声明由 `schema` / `migrate` 分组负责。
 */
final class IndexChecker
{
    private const PATTERN_TABLE = '/CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`(\w+)`\s*\((.*?)\)\s*ENGINE=/is';

    private const PATTERN_INDEX = '/(UNIQUE\s+KEY|KEY)\s+`(\w+)`\s*\(([^)]*)\)/i';

    /**
     * @param array<int,string>|null $files 显式指定 schema 文件（测试用；默认扫全部插件）
     *
     * @return array<int,array{level:string,file:string,line:int,msg:string}>
     */
    public static function check(?array $files = null): array
    {
        $findings = [];

        foreach ($files ?? self::schemaFiles() as $file) {
            $sql = (string)file_get_contents($file);
            preg_match_all(self::PATTERN_TABLE, $sql, $tables, PREG_SET_ORDER);

            foreach ($tables as $table) {
                $findings = array_merge(
                    $findings,
                    self::checkTable(self::relative($file), (string)$table[1], (string)$table[2])
                );
            }
        }

        return $findings;
    }

    /**
     * @return array<int,array{level:string,file:string,line:int,msg:string}>
     */
    private static function checkTable(string $file, string $table, string $body): array
    {
        $findings = [];
        $indexes  = [];

        // 主键单独抓：它没有反引号包着的名字，但「首列是 tenant_id」这种覆盖要算数
        preg_match_all('/PRIMARY\s+KEY\s*\(([^)]*)\)/i', $body, $primary, PREG_SET_ORDER);
        foreach ($primary as $one) {
            $indexes[] = [
                'name'    => 'PRIMARY',
                'unique'  => true,
                'primary' => true,
                'cols'    => self::columns((string)$one[1]),
            ];
        }

        preg_match_all(self::PATTERN_INDEX, $body, $matches, PREG_SET_ORDER);
        if ($matches !== []) {
            foreach ($matches as $one) {
                $indexes[] = [
                    'name'    => (string)$one[2],
                    'unique'  => str_starts_with(strtoupper(trim((string)$one[1])), 'UNIQUE'),
                    'primary' => false,
                    'cols'    => self::columns((string)$one[3]),
                ];
            }
        }

        $seenNames = [];
        $seenCols  = [];

        foreach ($indexes as $index) {
            $name = (string)$index['name'];
            if ($index['primary']) {
                // PRIMARY 不参与命名约定，但要进「列组合」表：别的索引重复它就是纯冗余
                $seenCols[implode(',', $index['cols'])] = $name;
                continue;
            }

            // ① 前缀约定
            $prefix = $index['unique'] ? 'uk_' : 'idx_';
            if (!str_starts_with($name, $prefix)) {
                $findings[] = self::error(
                    $file,
                    "{$table}.{$name}：索引名不符合约定（" . ($index['unique'] ? '唯一键' : '普通索引')
                    . "应以 {$prefix} 开头）"
                );
            }

            // ② 同名
            if (isset($seenNames[$name])) {
                $findings[] = self::error($file, "{$table} 有两处同名索引 {$name}（MySQL 建表会直接失败）");
            }
            $seenNames[$name] = true;

            // ③ 列完全相同的冗余索引
            $key = implode(',', $index['cols']);
            if ($key !== '' && isset($seenCols[$key])) {
                $findings[] = [
                    'level' => 'warn',
                    'file'  => $file,
                    'line'  => 0,
                    'msg'   => "{$table}.{$name} 与 {$seenCols[$key]} 覆盖的列完全相同（{$key}）：冗余索引白占空间、拖慢写入",
                ];
            } elseif ($key !== '') {
                $seenCols[$key] = $name;
            }
        }

        return $findings;
    }

    /**
     * 从 `(\`a\`, \`b\`(64))` 里取出列名。
     *
     * 前缀索引的 `(64)` 会被 `[^)]*` 截断，所以只认反引号里的标识符 —— 正好是我们要的。
     *
     * @return array<int,string>
     */
    private static function columns(string $raw): array
    {
        preg_match_all('/`(\w+)`/', $raw, $matches);

        return $matches[1] ?? [];
    }

    /**
     * @return array<int,string>
     */
    private static function schemaFiles(): array
    {
        $files = glob(base_path() . '/plugin/*/db/schema.sql') ?: [];
        sort($files);

        return $files;
    }

    /** 报错里用相对路径：doctor 输出直接贴进 issue，不需要机器前缀 */
    private static function relative(string $file): string
    {
        $base = rtrim(str_replace('\\', '/', base_path()), '/') . '/';

        return str_replace($base, '', str_replace('\\', '/', $file));
    }

    /**
     * @return array{level:string,file:string,line:int,msg:string}
     */
    private static function error(string $file, string $msg): array
    {
        return ['level' => 'error', 'file' => $file, 'line' => 0, 'msg' => $msg];
    }
}
