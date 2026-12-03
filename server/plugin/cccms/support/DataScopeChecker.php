<?php

declare(strict_types=1);

namespace plugin\cccms\support;

use plugin\cccms\support\Scan\PluginFs;
use think\facade\Db;
use Throwable;

/**
 * 数据权限接入检查。
 *
 * 解决的问题：数据权限由**模型的全局作用域**提供，一旦「表登记了受控、查询却没走模型」，
 * 界面照常可用、规则照常保存，但实际一个条件都不会加 —— 属于静默失效，只能靠机器查。
 *
 * 三条规则：
 *   R1 控制器不得直连数据库（`Db::name` / `Db::table` / `Db::query`）：
 *      查询下沉到 Logic，控制器直连等于把数据权限关掉；
 *   R2 登记在 `sys_data_scope_table` 的表：必须有对应模型且不能声明 `$dataScope = false`
 *      （登记了受控却不参与 = 规则永远不生效），Logic 层也不得再用 `Db::name('该表')` 查询；
 *   R3 带 `main_id` 列的表必须有 main_id 基线：这类表的归属不在 create_by / dept_id，
 *      必须挂 `AdvertiserAccountScope::MODEL_SCOPE`，或继承 `OwnerScopedModel` 改为按人 / 部门归属。
 *      漏挂 = 档位空转，新增查询点全量泄漏。
 *
 * 主代码里找不到模型的受控表只提示不报错：本仓库是基础系统，其它插件系统在自己部署里
 * 登记的业务表（如 `ks_*`）不归 R2 管。
 */
final class DataScopeChecker
{
    /** 控制器里禁止出现的数据库直连入口 */
    private const FORBIDDEN_IN_CONTROLLER = ['Db::name(', 'Db::table(', 'Db::query('];

    /**
     * @return array<int,array{level:string,file:string,line:int,msg:string}>
     */
    public static function check(): array
    {
        $findings = [];

        foreach (self::pluginDirs() as $dir) {
            self::checkControllers($dir, $findings);
        }

        $models = self::models();
        self::checkGuardedTables($models, $findings);
        self::checkMainIdBaseline($models, $findings);

        return $findings;
    }

    // ------------------------------------------------------------------
    // R1：控制器不得直连数据库
    // ------------------------------------------------------------------

    /** @param array<int,array{level:string,file:string,line:int,msg:string}> $findings */
    private static function checkControllers(string $dir, array &$findings): void
    {
        foreach (self::phpFiles($dir . '/app/controller') as $file) {
            $content = (string)file_get_contents($file);
            foreach (self::FORBIDDEN_IN_CONTROLLER as $needle) {
                foreach (self::matchLines($content, '/' . preg_quote($needle, '/') . '/') as $line) {
                    $findings[] = [
                        'level' => 'error',
                        'file'  => self::rel($file),
                        'line'  => $line,
                        'msg'   => '控制器不得直连数据库（' . rtrim($needle, '(') . '）：查询请下沉到 Logic，否则绕过数据权限',
                    ];
                }
            }
        }
    }

    // ------------------------------------------------------------------
    // R2：受控表必须模型化
    // ------------------------------------------------------------------

    /**
     * @param array<string,array{file:string,participates:bool}>            $models
     * @param array<int,array{level:string,file:string,line:int,msg:string}> $findings
     */
    private static function checkGuardedTables(array $models, array &$findings): void
    {
        try {
            $guarded = DataScope::guardedTables();
        } catch (Throwable $e) {
            $findings[] = [
                'level' => 'error',
                'file'  => '-',
                'line'  => 0,
                'msg'   => '读取受控表失败（数据库不可用？）：' . $e->getMessage(),
            ];

            return;
        }

        foreach ($guarded as $table) {
            if (!isset($models[$table])) {
                $findings[] = [
                    'level' => 'notice',
                    'file'  => '-',
                    'line'  => 0,
                    'msg'   => "受控表 {$table} 在主代码中找不到模型，已跳过（通常属于其它插件系统登记的表）",
                ];
                continue;
            }

            if (!$models[$table]['participates']) {
                $findings[] = [
                    'level' => 'error',
                    'file'  => $models[$table]['file'],
                    'line'  => self::lineOf($models[$table], '$dataScope'),
                    'msg'   => "受控表 {$table} 的模型声明了 \$dataScope = false：登记为受控却不参与数据权限，配好的规则永远不会生效",
                ];
            }
        }

        foreach (self::pluginDirs() as $dir) {
            foreach (self::phpFiles($dir . '/app/logic') as $file) {
                $content = (string)file_get_contents($file);
                foreach ($guarded as $table) {
                    // 没有模型的受控表不属于本系统职责，跳过
                    if (!isset($models[$table])) {
                        continue;
                    }
                    $pattern = '/Db::(?:name|table)\(\s*\'' . preg_quote($table, '/') . '\'\s*\)/';
                    foreach (self::matchLines($content, $pattern) as $line) {
                        $findings[] = [
                            'level' => 'error',
                            'file'  => self::rel($file),
                            'line'  => $line,
                            'msg'   => "受控表 {$table} 仍在 Logic 里用 Db::name 查询：该查询不经过模型作用域，不受数据权限约束",
                        ];
                    }
                }
            }
        }
    }


    /**
     * 各业务插件 `db/schema.sql` 里声明过的表名（完整表名，含前缀）。
     *
     * @return array<int,string>
     */
    private static function declaredTables(): array
    {
        $tables = [];
        foreach (self::pluginDirs() as $dir) {
            $file = $dir . '/db/schema.sql';
            if (!is_file($file)) {
                continue;
            }
            $sql = (string)file_get_contents($file);
            if (preg_match_all('/CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?([A-Za-z0-9_]+)`?/i', $sql, $m)) {
                foreach ($m[1] as $table) {
                    $tables[$table] = true;
                }
            }
        }

        return array_keys($tables);
    }


    // ------------------------------------------------------------------
    // R6：带 main_id 的表必须有 main_id 基线
    // ------------------------------------------------------------------

    /**
     * 显式豁免的表 => 理由。
     *
     * 只允许「有 main_id 列、但归属确实不按账号走」的表；理由必须写清为什么不可能跨账号泄漏，
     * 评审时逐条看。新增豁免要连同用例一起提交，不能只改这个数组。
     *
     * @var array<string,string>
     */
    private const MAIN_ID_EXEMPT = [];

    /**
     * 为什么单列一条规则：`main_id` 表的归属不在 create_by / dept_id 上，
     * 一旦模型退回 `no_baseline`（或新增模型忘了声明），档位 2/3/4 **不产生任何 where**，
     * 隔离就只剩业务代码里手写的 `whereIn('main_id', ...)` —— 新增一个查询点忘了写
     * 就是全量泄漏，而 R1–R5 都发现不了（表有 tenant_id 列，R3 不报；模型参与数据权限，
     * R2 也不报）。这正是 docs/审查结果汇总_2026-11-12.md §2.2 说的「约定而非机制」。
     *
     * 通过路径：
     *   1. 模型源码引用 `AdvertiserAccountScope::MODEL_SCOPE`（机制化基线）；
     *   2. 模型继承 `OwnerScopedModel`（显式改为按 create_by / 部门归属，如智投创建记录）；
     *   3. 在 {@see self::MAIN_ID_EXEMPT} 里带理由豁免（降级为 warn，评审可见）。
     *
     * @param array<string,array{file:string,participates:bool,tenant:bool,mainScope:bool,ownerScoped:bool}> $models
     * @param array<int,array{level:string,file:string,line:int,msg:string}> $findings
     */
    private static function checkMainIdBaseline(array $models, array &$findings): void
    {
        foreach (self::declaredMainIdTables() as $table) {
            $model = $models[$table] ?? null;
            if ($model === null) {
                // 建表却没模型的表由 R3 负责，这里不重复报
                continue;
            }

            if ($model['mainScope'] || $model['ownerScoped']) {
                continue;
            }

            if (isset(self::MAIN_ID_EXEMPT[$table])) {
                $findings[] = [
                    'level' => 'warn',
                    'file'  => $model['file'],
                    'line'  => self::lineOf($model, '$dataScope'),
                    'msg'   => "带 main_id 的表 {$table} 豁免了 main_id 基线：" . self::MAIN_ID_EXEMPT[$table],
                ];
                continue;
            }

            $findings[] = [
                'level' => 'error',
                'file'  => $model['file'],
                'line'  => self::lineOf($model, '$dataScope'),
                'msg'   => "表 {$table} 带 main_id 列，但模型没有 main_id 基线："
                    . '档位 2/3/4 不会产生任何条件，隔离全靠业务代码手写 whereIn(main_id) —— '
                    . '新增查询点漏写一处就是全量泄漏。请挂 AdvertiserAccountScope::MODEL_SCOPE，'
                    . '或继承 OwnerScopedModel 显式改为按人 / 部门归属；'
                    . '确属平台级数据时在 DataScopeChecker::MAIN_ID_EXEMPT 写清理由',
            ];
        }
    }

    /**
     * 各插件 `db/schema.sql` 里带 `main_id` 列的表。
     *
     * 按 `CREATE TABLE` 切段再逐段看列定义行：只看行首的 `` `main_id` ``，
     * 避免把注释文本或索引名里的 main_id 当成列。
     *
     * @return array<int,string>
     */
    private static function declaredMainIdTables(): array
    {
        $tables = [];
        foreach (self::pluginDirs() as $dir) {
            $file = $dir . '/db/schema.sql';
            if (!is_file($file)) {
                continue;
            }
            $parts = preg_split(
                '/CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?/i',
                (string)file_get_contents($file)
            ) ?: [];

            foreach ($parts as $part) {
                if (!preg_match('/^`?([A-Za-z0-9_]+)`?\s*\(/', $part, $m)) {
                    continue;
                }
                if (preg_match('/^\s*`?main_id`?\s+[A-Za-z]/im', $part)) {
                    $tables[$m[1]] = true;
                }
            }
        }

        return array_keys($tables);
    }

    /**
     * 扫描所有模型的表名与数据权限声明。
     *
     * @return array<string,array{file:string,participates:bool,tenant:bool,mainScope:bool,ownerScoped:bool}>
     */
    private static function models(): array
    {
        $out = [];
        foreach (self::pluginDirs() as $dir) {
            foreach (self::phpFiles($dir . '/app/model') as $file) {
                $content = (string)file_get_contents($file);
                if (str_contains($content, 'abstract class')) {
                    continue; // BaseModel 这类基类
                }
                // `$name` 会拼连接前缀；插件表（cms_* / member_*）必须用 `$table` 写完整表名，
                // 两种声明都要认得，否则插件模型在 R2 / R4 里等于隐形
                if (!preg_match('/protected\s+\$(?:name|table)\s*=\s*\'([^\']+)\'/', $content, $m)) {
                    continue;
                }
                $out[$m[1]] = [
                    'file'         => self::rel($file),
                    'participates' => !preg_match('/protected\s+\$dataScope\s*=\s*false\s*;/', $content),
                    // main_id 表的两条合法归属：统一基线（机制化）或按人 / 部门（显式）
                    'mainScope'    => str_contains($content, 'AdvertiserAccountScope::MODEL_SCOPE'),
                    'ownerScoped'  => (bool)preg_match('/extends\s+OwnerScopedModel\b/', $content),
                ];
            }
        }

        return $out;
    }

    // ------------------------------------------------------------------
    // 工具
    // ------------------------------------------------------------------

    /**
     * CCCMS 插件目录：与 PermScanner 口径一致 —— 声明了 `db/menu.php` 的才算业务插件。
     *
     * @return array<int,string>
     */
    private static function pluginDirs(): array
    {
        return PluginFs::pluginDirs();
    }

    /** @return array<int,string> */
    private static function phpFiles(string $dir): array
    {
        return PluginFs::phpFiles($dir);
    }

    /**
     * 正则命中的行号列表。
     *
     * @return array<int,int>
     */
    private static function matchLines(string $content, string $pattern): array
    {
        if (!preg_match_all($pattern, $content, $matches, PREG_OFFSET_CAPTURE)) {
            return [];
        }
        $lines = [];
        foreach ($matches[0] as $match) {
            $lines[] = substr_count($content, "\n", 0, (int)$match[1]) + 1;
        }

        return $lines;
    }

    /** @param array{file:string,participates:bool} $model */
    private static function lineOf(array $model, string $needle): int
    {
        $full = base_path() . '/../' . $model['file'];
        if (!is_file($full)) {
            return 0;
        }
        $lines = self::matchLines((string)file_get_contents($full), '/' . preg_quote($needle, '/') . '/');

        return $lines[0] ?? 0;
    }

    /** 转成相对项目根的路径，输出更短 */
    private static function rel(string $path): string
    {
        return PluginFs::rel($path);
    }
}
