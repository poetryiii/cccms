<?php

declare(strict_types=1);

namespace plugin\cccms\app\logic;

use plugin\cccms\support\ErrorCode;
use plugin\cccms\app\model\Menu;
use plugin\cccms\support\ApiException;
use plugin\cccms\support\Environment;
use plugin\cccms\support\FieldMeta;
use plugin\cccms\support\I18n;
use plugin\cccms\support\SchemaMeta;
use think\facade\Db;

/**
 * 代码生成器。
 *
 * 按库表结构生成 Model / Logic / Controller / 前端页面，
 * 并在 sys_menu 中登记菜单（按钮节点仍由 cccms:refresh --scope=perm 依据注解生成）。
 */
final class GeneratorLogic
{
    use GeneratorTemplateTrait;
    use GeneratorContextTrait;

    /** 不参与表单/表格的字段 */
    private const IGNORE_FIELDS = ['id', 'create_time', 'update_time', 'delete_time'];

    /**
     * 环境守卫：生成器会直接写项目文件（php / ts / vue），与在线升级同级风险。
     *
     * 两道闸（目录自检 + `plugin.cccms.generator.enable`）统一由 `Environment::blockedBy()`
     * 判定，任一不过返回 403。与在线升级共用同一入口，不会出现「升级拦住了、生成器没拦住」。
     *
     * 这里不依赖权限节点：即使角色授权配错，生产环境也写不进文件。
     */
    private static function ensureAvailable(): void
    {
        $blockedBy = Environment::blockedBy('generator');

        if ($blockedBy === 'environment') {
            throw new ApiException(I18n::t('generator.disabled_production'), ErrorCode::NO_PERMISSION);
        }

        if ($blockedBy === 'switch') {
            throw new ApiException(I18n::t('generator.disabled_switch'), ErrorCode::NO_PERMISSION);
        }
    }

    /**
     * 生成器可用性（页面据此决定渲染表单还是「未启用」提示）。
     *
     * 与 `Upgrader::environment()` 同一口径：页面拿到 `allowed = false` 时直接显示
     * 拦截原因，而不是让用户点进表单、再在调用接口时吃一个 403 弹窗。
     *
     * @return array{key:string,allowed:bool,blocked_by:string,reason:string,marker:string}
     */
    public static function environment(): array
    {
        $blockedBy = Environment::blockedBy('generator');

        if ($blockedBy === 'environment') {
            return [
                'key'        => 'production',
                'allowed'    => false,
                'blocked_by' => 'environment',
                'reason'     => I18n::t('generator.disabled_production'),
                'marker'     => Environment::DEV_MARKER,
            ];
        }

        if ($blockedBy === 'switch') {
            return [
                'key'        => 'dev',
                'allowed'    => false,
                'blocked_by' => 'switch',
                'reason'     => I18n::t('generator.disabled_switch'),
                'marker'     => Environment::DEV_MARKER,
            ];
        }

        return [
            'key'        => 'dev',
            'allowed'    => true,
            'blocked_by' => '',
            'reason'     => '',
            'marker'     => Environment::DEV_MARKER,
        ];
    }

    /** @return list<array<string, mixed>> */
    public static function tables(): array
    {
        self::ensureAvailable();

        $rows = Db::query(
            'SELECT TABLE_NAME AS name, TABLE_COMMENT AS comment
             FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = \'BASE TABLE\'
             ORDER BY TABLE_NAME'
        );
        return array_map(static fn ($r) => [
            'name'    => (string)$r['name'],
            'comment' => (string)($r['comment'] ?? ''),
        ], $rows);
    }

    /** @return list<array<string, mixed>> */
    public static function columns(string $table): array
    {
        self::ensureAvailable();

        $rows = Db::query(
            'SELECT COLUMN_NAME AS name, DATA_TYPE AS type, COLUMN_TYPE AS column_type,
                    IS_NULLABLE AS nullable, COLUMN_COMMENT AS comment, COLUMN_KEY AS `key`,
                    COLUMN_DEFAULT AS `default`, EXTRA AS extra
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?
             ORDER BY ORDINAL_POSITION',
            [$table]
        );
        // 枚举 / 值域沿用 SchemaMeta（CHECK 约束 + 列注释），与接口文档同一份来源
        $meta = SchemaMeta::table($table);

        return array_map(static function ($r) use ($meta): array {
            $column = [
                'name'     => (string)$r['name'],
                'type'     => (string)$r['type'],
                'full'     => (string)($r['column_type'] ?? $r['type'] ?? ''),
                'nullable' => strtoupper((string)($r['nullable'] ?? 'NO')) === 'YES',
                'default'  => $r['default'] ?? null,
                'extra'    => strtolower((string)($r['extra'] ?? '')),
                'comment'  => (string)($r['comment'] ?? ''),
                'primary'  => ($r['key'] ?? '') === 'PRI',
            ];

            // 控件 + 校验 + 选项：前端表单据此渲染，不再逐页手写（序号 63 → 序号 55 的输入）
            $enum   = (array)($meta[$column['name']]['enum'] ?? []);
            $field  = FieldMeta::describe($column, $enum);

            return $column + [
                'control' => $field['control'],
                'editable' => $field['editable'],
                'label'    => $field['label'],
                'options'  => $field['options'],
                'rules'    => $field['rules'],
            ];
        }, $rows);
    }

    /**
     * 生成预览：返回待写入的文件列表。
     *
     * @param array<string,mixed> $config plugin / module / table / title
     * @return array<int,array{path:string,content:string}>
     */
    public static function preview(array $config): array
    {
        self::ensureAvailable();

        return self::files(self::context($config));
    }

    /**
     * 六件套 + 迁移文件。
     *
     * 迁移文件不是可选项：表结构若只存在于开发机（生成器的输入就是它），
     * 下游环境拿到的是「有代码、没表」—— 部署即 500。生成器既然读得到表结构，
     * 就应该顺手把它固化成 `-- @up / -- @down`，纳入 `cccms:db-migrate` 体系。
     *
     * @param  array<string,mixed> $ctx
     * @return array<int,array{path:string,content:string}>
     */
    private static function files(array $ctx): array
    {
        return [
            ['path' => "server/plugin/{$ctx['plugin']}/app/model/{$ctx['Module']}.php", 'content' => self::tplModel($ctx)],
            ['path' => "server/plugin/{$ctx['plugin']}/app/logic/{$ctx['Module']}Logic.php", 'content' => self::tplLogic($ctx)],
            ['path' => "server/plugin/{$ctx['plugin']}/app/controller/{$ctx['Module']}Controller.php", 'content' => self::tplController($ctx)],
            ['path' => "server/plugin/{$ctx['plugin']}/config/route/{$ctx['module']}.php", 'content' => self::tplRoute($ctx)],
            ['path' => "server/plugin/{$ctx['plugin']}/db/migrations/{$ctx['migration']}", 'content' => self::tplMigration($ctx)],
            ['path' => $ctx['apiPath'], 'content' => self::tplApi($ctx)],
            ['path' => "frontend/src/pages/{$ctx['plugin']}/{$ctx['module']}/index.vue", 'content' => self::tplVue($ctx)],
        ];
    }

    /**
     * 生成并写盘。
     *
     * @param array<string,mixed> $config
     * @return array{files:array<int,string>,menu:array{slug:string,title:string,path:string,component:string},menu_snippet:string}
     */
    public static function generate(array $config): array
    {
        self::ensureAvailable();

        $ctx = self::context($config);
        $written = [];

        // 项目根目录（server 的上一级）
        $root = dirname(rtrim(base_path(), '/\\'));

        foreach (self::files($ctx) as $file) {
            $full = $root . '/' . $file['path'];
            $dir = dirname($full);
            if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
                throw new ApiException(I18n::t('generator.dir_create_failed', ['dir' => $dir]), ErrorCode::INTERNAL_ERROR);
            }
            if (is_file($full) && empty($config['overwrite'])) {
                throw new ApiException(I18n::t('generator.file_exists', ['path' => $file['path']]), ErrorCode::PARAM_INVALID);
            }
            if (file_put_contents($full, $file['content']) === false) {
                throw new ApiException(I18n::t('generator.file_write_failed', ['path' => $file['path']]), ErrorCode::INTERNAL_ERROR);
            }
            $written[] = $file['path'];
        }

        $menu = self::registerMenu($ctx);

        return [
            'files'        => $written,
            'menu'         => $menu,
            'menu_snippet' => sprintf(
                "['slug' => '%s', 'title' => '%s', 'type' => 2, 'path' => '%s', 'component' => '%s', 'icon' => 'icon-apps', 'sort' => 99],",
                $ctx['menuSlug'],
                $ctx['title'],
                $ctx['path'],
                $ctx['component']
            ),
        ];
    }

    /**
     * 生成「可写字段白名单」时要排除的系统维护列。
     *
     * 这些列要么由框架写入（`tenant_id` / `create_*`），要么由调度进程维护
     * （`running*`），经接口改写会造成数据归属错乱或锁不释放。
     */
    private const SYSTEM_COLUMNS = [
        'create_time', 'update_time', 'delete_time', 'create_by',
        'login_time', 'login_ip', 'last_run_time', 'next_run_time',
        'running', 'running_at', 'read_count',
    ];
}
