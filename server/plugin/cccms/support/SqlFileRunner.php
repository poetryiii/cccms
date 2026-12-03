<?php

declare(strict_types=1);

namespace plugin\cccms\support;

use think\facade\Db;
use Throwable;

/**
 * SQL 文件执行器（幂等）。
 *
 * 供「建表 / 种子」使用：`plugin/{插件}/db/schema.sql` 与 `db/seed.sql` 都用
 * `CREATE TABLE IF NOT EXISTS` / `INSERT IGNORE` / `WHERE NOT EXISTS` 书写，
 * 可重复执行。约定：
 *   - 注释（`--` / `#` / 块注释）剔除后，按**引号外**的分号切分（见 `SqlStatements`）；
 *   - 只执行 DDL/DML 关键字开头的语句（跳过残余空白/注释片段）。
 *
 * 目标版本是 MySQL 8.0（schema 里显式写 `COLLATE=utf8mb4_0900_ai_ci`），
 * 这里不做任何「往低版本降级」的改写：跑在 5.7 及以下会直接报错，这是期望行为 ——
 * 静默降级只会让排序规则在同一套库里有两种，跨插件 JOIN 变成 #1267。
 */
final class SqlFileRunner
{
    /** 语句首关键字白名单 */
    private const ALLOWED = '/^(SET|CREATE|ALTER|INSERT|REPLACE|UPDATE|DELETE|DROP|TRUNCATE)\b/i';

    /**
     * 执行一个 SQL 文件，返回实际执行的语句数。
     *
     * @throws ApiException 文件不存在或某条语句执行失败
     */
    public static function run(string $file): int
    {
        if (!is_file($file)) {
            throw new ApiException('SQL 文件不存在：' . $file, ErrorCode::INTERNAL_ERROR);
        }

        $count = 0;
        foreach (SqlStatements::split((string)file_get_contents($file)) as $statement) {
            if (!preg_match(self::ALLOWED, $statement)) {
                continue;
            }
            try {
                Db::execute($statement);
            } catch (Throwable $e) {
                /*
                 * 报错必须带上「哪个文件、什么时候改的、第几条语句」。
                 * 线上踩过：代码改了但服务器上还是旧文件，报错只给一段 SQL，
                 * 完全看不出执行的是哪份 schema，白排查半天（数据导入 ≠ 代码部署）。
                 */
                throw new ApiException('SQL 执行失败：' . $e->getMessage()
                    . '（语句：' . mb_substr($statement, 0, 120) . '）'
                    . '（文件：' . $file . '；修改时间：' . date('Y-m-d H:i:s', (int)@filemtime($file))
                    . '；第 ' . ($count + 1) . ' 条语句）', ErrorCode::INTERNAL_ERROR);
            }
            $count++;
        }

        return $count;
    }

    /**
     * 业务插件的 schema 文件（排除 cccms 自身：它的 db/schema.sql 由 db-upgrade 直接执行）。
     *
     * @return array<int,string>
     */
    public static function pluginSchemaFiles(): array
    {
        $files = [];
        foreach (glob(base_path() . '/plugin/*/db/schema.sql') ?: [] as $file) {
            if (str_contains(str_replace('\\', '/', $file), '/plugin/cccms/')) {
                continue;
            }
            $files[] = $file;
        }

        return $files;
    }

    /**
     * 业务插件的 seed 文件（排除 cccms 自身：它的种子数据由安装流程负责）。
     *
     * 与 schema.sql 走同一执行器（幂等约定一致：INSERT IGNORE /
     * INSERT ... SELECT ... WHERE NOT EXISTS），由 db-upgrade 在 schema 之后执行，
     * 供插件登记定时任务、配置项、数据权限受控表等种子数据。
     *
     * @return array<int,string>
     */
    public static function pluginSeedFiles(): array
    {
        $files = [];
        foreach (glob(base_path() . '/plugin/*/db/seed.sql') ?: [] as $file) {
            if (str_contains(str_replace('\\', '/', $file), '/plugin/cccms/')) {
                continue;
            }
            $files[] = $file;
        }

        return $files;
    }

    /** 由 schema / seed 文件路径推断插件名 */
    public static function pluginNameOf(string $file): string
    {
        $normalized = str_replace('\\', '/', $file);
        if (preg_match('#/plugin/([^/]+)/db/(schema|seed)\.sql$#', $normalized, $m) === 1) {
            return $m[1];
        }

        return 'unknown';
    }
}
