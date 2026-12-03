<?php

declare(strict_types=1);

/**
 * Schema 的 MySQL 8.0 口径（静态约束，不连库）。
 *
 * 项目只面向 MySQL 8.0.16+（CHECK 约束从 8.0.16 起真正生效），已经定下三条硬约束：
 *   - 排序规则统一 utf8mb4_0900_ai_ci：四个插件的表同排序规则，跨插件按字符串
 *     JOIN（关联 account_id）不会 #1267；
 *   - JSON 载荷用原生 json 类型（非法值 #3140 拒绝），不再用 longtext 兜底；
 *   - 索引键 ≤ 3072 字节（8.0 默认 DYNAMIC 行格式，utf8mb4 下 varchar(768)），
 *     因此不写前缀长度。
 *
 * 另外钉住「全新项目不维护结构迁移脚本」：结构只有 db/schema.sql 一份事实来源。
 *
 * 这里把「必须怎么写」固化下来：新增表时抄错一段 5.6 时代的 DDL（缺 COLLATE、
 * json 退回 longtext、写 767 字节口径的前缀索引），测试直接失败，而不是等
 * `cccms:db-upgrade` 才炸。
 */
return static function (): void {
    $base = dirname(__DIR__, 2);
    $schemas = glob($base . '/plugin/*/db/schema.sql') ?: [];

    /** utf8mb4 每字符 4 字节；8.0 索引键上限 3072 字节 */
    $maxKeyBytes = 3072;

    suite('MySQL 8.0 口径 · schema 静态约束');

    test('每个建表语句都显式声明 utf8mb4_0900_ai_ci，并用 8.0 的 SET NAMES', function () use ($schemas): void {
        ok(count($schemas) > 0, '没有找到任何 schema 文件');

        $bad   = [];
        $noSet = [];
        foreach ($schemas as $file) {
            $sql   = (string)file_get_contents($file);
            $label = basename(dirname($file)) . '/' . basename($file);

            preg_match_all('/ENGINE=InnoDB[^\n]*/i', $sql, $hits);
            foreach ($hits[0] as $clause) {
                if (!str_contains($clause, 'COLLATE=utf8mb4_0900_ai_ci')) {
                    $bad[] = $label . ' → ' . trim($clause);
                }
            }

            if (!str_contains($sql, 'SET NAMES utf8mb4 COLLATE utf8mb4_0900_ai_ci;')) {
                $noSet[] = $label;
            }
        }

        same([], $bad, '建表必须写 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci：' . implode('；', $bad));
        same([], $noSet, 'schema 开头必须 SET NAMES utf8mb4 COLLATE utf8mb4_0900_ai_ci：' . implode('，', $noSet));
    });

    test('JSON 载荷列用原生 json，不再用 longtext 兜底', function () use ($schemas): void {
        $bad = [];
        foreach ($schemas as $file) {
            $sql = (string)file_get_contents($file);
            if (preg_match_all('/^\s*`(\w+)`\s+longtext\b/im', $sql, $hits) > 0) {
                $bad[] = basename(dirname($file)) . '/' . basename($file) . ' → ' . implode(', ', $hits[1]);
            }
        }

        same([], $bad, 'JSON 载荷列改用 json 类型（非 JSON 的长文本留档才用 text）：' . implode('；', $bad));

        // 至少要有真用了 json 的列，否则说明改造被回退了
        $jsonCols = 0;
        foreach ($schemas as $file) {
            $jsonCols += (int)preg_match_all('/^\s*`\w+`\s+json\b/im', (string)file_get_contents($file));
        }
        ok($jsonCols >= 10, "全库只有 {$jsonCols} 个 json 列，JSON 载荷改造可能被回退");
    });

    test('json / text / blob 列只允许 NULL 或表达式默认值', function () use ($schemas): void {
        $bad = [];
        foreach ($schemas as $file) {
            $sql = (string)file_get_contents($file);
            // 只看语句，不看注释
            $code = preg_replace('/^[ \t]*(--|#).*$/m', '', $sql) ?? $sql;
            // 允许 NULL；允许表达式默认（8.0.13+ 的 DEFAULT (JSON_OBJECT())）；字面量一律不允许
            if (preg_match_all('/^\s*`(\w+)`\s+(?:long|medium|tiny)?(?:text|blob|json)\b[^\n]*DEFAULT\s+(?!NULL\b|\()\S+/im', $code, $hits) > 0) {
                $bad[] = basename(dirname($file)) . '/' . basename($file) . ' → ' . implode(', ', $hits[1]);
            }
        }

        same([], $bad, 'text / blob / json 列只能 DEFAULT NULL 或表达式默认（字面量会 #1101 / #3140）：' . implode('；', $bad));
    });

    test('utf8mb4 索引键长不超过 3072 字节，且不写前缀长度', function () use ($schemas, $maxKeyBytes): void {
        $tooLong = [];
        $prefix  = [];

        foreach ($schemas as $file) {
            $label = basename(dirname($file)) . '/' . basename($file);
            $sql   = (string)file_get_contents($file);

            preg_match_all('/CREATE TABLE(?: IF NOT EXISTS)?\s+`?(\w+)`?\s*\((.*?)\)\s*ENGINE/ims', $sql, $tables, PREG_SET_ORDER);

            foreach ($tables as $table) {
                $name  = $table[1];
                $body  = $table[2];
                $sizes = [];

                preg_match_all('/^\s*`(\w+)`\s+varchar\((\d+)\)/im', $body, $cols, PREG_SET_ORDER);
                foreach ($cols as $col) {
                    $sizes[$col[1]] = (int)$col[2];
                }

                // 索引行单独成行：`KEY idx_x (`a`, `b`)`
                preg_match_all('/^\s*(?:UNIQUE\s+)?KEY\s+`?\w+`?\s*\((.+)\),?\s*$/im', $body, $keys, PREG_SET_ORDER);
                foreach ($keys as $key) {
                    $bytes = 0;
                    preg_match_all('/`(\w+)`(?:\((\d+)\))?/', $key[1], $parts, PREG_SET_ORDER);
                    foreach ($parts as $part) {
                        if (isset($part[2]) && $part[2] !== '') {
                            $prefix[] = "{$label} {$name}: {$key[1]}";
                        }
                        $chars  = isset($part[2]) && $part[2] !== '' ? (int)$part[2] : ($sizes[$part[1]] ?? 0);
                        $bytes += $chars * 4;
                    }
                    if ($bytes > $maxKeyBytes) {
                        $tooLong[] = "{$label} {$name}: {$key[1]} ≈ {$bytes} 字节";
                    }
                }
            }
        }

        same([], $tooLong, '索引键过长（8.0 上限 3072 字节）：' . implode('；', $tooLong));
        same([], $prefix, '8.0 不需要前缀索引，直接索引整列：' . implode('；', $prefix));
    });

    test('结构变更走版本化迁移：每个迁移都有 -- @up 与 -- @down', function () use ($base): void {
        // 基线之前的历史迁移已全部合入建表脚本并删除，目录为空时本用例无事可查（不是失败）
        $files = glob($base . '/plugin/*/db/migrations/*.sql') ?: [];

        foreach ($files as $file) {
            $name = basename($file);
            ok(
                preg_match('/^\d{14}_[a-z0-9_]+\.sql$/', $name) === 1,
                "迁移文件名必须是 YYYYMMDDHHMMSS_描述.sql：{$name}"
            );

            $sql = (string)file_get_contents($file);
            ok(str_contains($sql, '-- @up'), "{$name} 缺少 -- @up 段");
            ok(str_contains($sql, '-- @down'), "{$name} 缺少 -- @down 段（没有它就无法回滚）");
        }
    });
};
