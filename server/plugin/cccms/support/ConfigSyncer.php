<?php

declare(strict_types=1);

namespace plugin\cccms\support;

use think\facade\Db;
use Throwable;

/**
 * 插件配置项声明同步（`plugin/{插件}/db/config.php` → `sys_config`）。
 *
 * ## 为什么用声明式
 *
 * 配置项会随插件增长。如果每一项都要在
 * `seed.sql` 与 `ConfigController::WRITABLE` 两处手写，新增一个参数要改三个文件，
 * 漏一处就是「页面看得见、保存存不进去」。这里让插件自带一份声明，由同步器 upsert：
 *
 *   plugin/<插件>/db/config.php →  php webman cccms:refresh --scope=config
 *
 * 声明文件放在 `db/` 而不是 `config/`：`plugin/{插件}/config/*.php` 会被 webman
 * 自动加载成 `config('plugin.{插件}.{文件}')`，声明混进去会被当成业务配置缓存，
 * 而 `db/` 是纯元数据目录，与 `db/menu.php`、`db/schema.sql` 语义一致。
 *
 * ## 语义（与 MenuSyncer 对齐）
 *
 *   - 按 `name` 找行：命中则更新**元数据**（title/type/options/group/sort/...），
 *     **绝不覆盖 value** —— 后台改过的值不能被一次同步冲回默认值；
 *   - 未命中则插入，`value` 取声明里的 `value`（缺省空串）；
 *   - 声明里消失的键 → `status = 0`（停用而非物理删除：值保留，改回来即恢复）。
 *
 * ## 与「声明默认值」的分工
 *
 * 同步器只回答「有哪些配置项」，不回答「运行时怎么取值」。运行期取值见
 * `PluginConfig`：DB 有值用 DB，没有则由 `declared()` 回落到 `db/config.php`
 * 声明的 `value`。这样 DB 故障、CLI、首次安装（还没同步过）时业务仍能按出厂值跑起来。
 *
 * ## 命名约定
 *
 * 配置键必须是 `plugin.{插件名}.{键}`。“plugin.” 段让 `Restrict(fields: ['plugin.*'])`
 * 能一次性放行写请求（见 ConfigController），插件名段防止两个插件抢同一个键。
 */
final class ConfigSyncer
{
    /** 声明文件（相对插件目录），与 db/menu.php、db/schema.sql 并列 */
    public const FILE = 'db/config.php';

    /** 与 sys_config.type / 前端 ConfigType 保持一致（DB 的 CHECK 约束另行维护） */
    public const TYPES = ['input', 'switch', 'select', 'input-number', 'textarea', 'radio', 'password', 'color'];

    /** 配置键命名空间 */
    public const NS = 'plugin.';

    /**
     * 全部插件的配置声明文件（排序后返回，保证多插件同步顺序稳定）。
     *
     * @return array<int,string>
     */
    public static function declarationFiles(): array
    {
        $files = glob(base_path() . '/plugin/*/db/config.php') ?: [];
        sort($files);

        return $files;
    }

    /** 由声明文件路径推断插件名（.../plugin/{插件}/db/config.php） */
    public static function pluginNameOf(string $file): string
    {
        $normalized = str_replace('\\', '/', $file);
        if (preg_match('#/plugin/([^/]+)/db/config\.php$#', $normalized, $m) === 1) {
            return $m[1];
        }

        return 'unknown';
    }

    /**
     * 同步全部插件声明。
     *
     * 先全量校验、再统一写库：任何一处声明写错都不落库，避免「只同步了一半」这种
     * 最难排查的中间态（与 `MaintenanceLogic::syncPermissionNodes()` 同口径）。
     *
     * @return array{created:int,updated:int,disabled:int,perPlugin:array<string,array{created:int,updated:int,disabled:int}>}
     */
    public static function syncAll(): array
    {
        self::assertSchemaReady();

        $errors = [];
        $parsed = [];
        foreach (self::declarationFiles() as $file) {
            $parsed[] = self::parse($file, $errors);
        }

        if ($errors !== []) {
            throw new ApiException(
                '插件配置声明有误：' . implode('；', array_slice($errors, 0, 5)),
                ErrorCode::PARAM_INVALID
            );
        }

        $total = ['created' => 0, 'updated' => 0, 'disabled' => 0, 'perPlugin' => []];
        foreach ($parsed as $item) {
            $result = self::write($item['plugin'], $item['rows']);
            $total['created']  += $result['created'];
            $total['updated']  += $result['updated'];
            $total['disabled'] += $result['disabled'];
            $total['perPlugin'][$item['plugin']] = $result;
        }

        if ($total['created'] + $total['updated'] + $total['disabled'] > 0) {
            SysConfig::flush();
        }

        return $total;
    }

    /**
     * 解析并校验单个声明文件（不写库，便于测试与预检）。
     *
     * @param list<string> $errors 追加式错误收集（跨文件汇总后统一抛出）
     * @return array{plugin:string,rows:list<array<string,mixed>>}
     */
    private static function parse(string $file, array &$errors): array
    {
        $plugin = self::pluginNameOf($file);
        if ($plugin === 'unknown') {
            $errors[] = $file . '：无法从路径推断插件名';

            return ['plugin' => $plugin, 'rows' => []];
        }

        if (!is_file($file)) {
            return ['plugin' => $plugin, 'rows' => []];
        }

        $declared = require $file;
        if (!is_array($declared)) {
            $errors[] = $file . '：声明文件必须 return 数组';

            return ['plugin' => $plugin, 'rows' => []];
        }

        $rows = [];
        $seen = [];
        foreach ($declared as $index => $item) {
            $row = self::normalize((array)$item, $plugin, (string)$index, $file, $errors);
            if ($row === null) {
                continue;
            }
            if (isset($seen[$row['name']])) {
                $errors[] = "{$file}：配置键重复 {$row['name']}";
                continue;
            }
            $seen[$row['name']] = true;
            $rows[] = $row;
        }

        return ['plugin' => $plugin, 'rows' => $rows];
    }

    /**
     * 单条声明 → sys_config 行（含取值与长度校验）。
     *
     * 长度上限与 `sys_config` 的列宽一致；超长直接报错而不是截断 ——
     * 静默截断会让「后台看到的标题」和「声明里写的标题」对不上，排查成本更高。
     *
     * @param array<string,mixed> $item
     * @param list<string>        $errors
     * @return array<string,mixed>|null
     */
    private static function normalize(array $item, string $plugin, string $index, string $file, array &$errors): ?array
    {
        $label  = "{$file}[{$index}]";
        $name   = trim((string)($item['name'] ?? ''));
        $expect = self::NS . $plugin . '.';

        if ($name === '' || !str_starts_with($name, $expect) || strlen($name) === strlen($expect)) {
            $errors[] = "{$label} 的 name 必须以「{$expect}」开头，当前为「{$name}」";

            return null;
        }
        if (strlen($name) > 64) {
            $errors[] = "{$label} 的 name 超过 64 字节（sys_config.name 上限）：{$name}";

            return null;
        }

        $type = (string)($item['type'] ?? 'input');
        if (!in_array($type, self::TYPES, true)) {
            $errors[] = "{$name} 的 type「{$type}」不合法，可选：" . implode('/', self::TYPES);

            return null;
        }

        $title = trim((string)($item['title'] ?? ''));
        if ($title === '' || mb_strlen($title) > 64) {
            $errors[] = "{$name} 的 title 必填且不超过 64 字";

            return null;
        }

        $group = trim((string)($item['group'] ?? ''));
        if (mb_strlen($group) > 32) {
            $errors[] = "{$name} 的 group 超过 32 字（sys_config.group 上限）";

            return null;
        }

        $options = $item['options'] ?? null;
        if ($options !== null && !is_array($options)) {
            $errors[] = "{$name} 的 options 必须是数组或 null";

            return null;
        }

        return [
            'name'       => $name,
            'plugin'     => $plugin,
            'title'      => $title,
            'type'       => $type,
            'value'      => self::encodeValue($item['value'] ?? ''),
            'options'    => $options === null ? null : (json_encode($options, JSON_UNESCAPED_UNICODE) ?: null),
            'group'      => $group,
            'sort'       => (int)($item['sort'] ?? 0),
            'admin_only' => !empty($item['admin_only']) ? 1 : 0,
            'status'     => 1,
            'remark'     => mb_substr(trim((string)($item['remark'] ?? '')), 0, 255),
        ];
    }

    /**
     * 写库：一条 upsert 完成「新增 + 更新元数据」，再停用已消失的键。
     *
     * `duplicate()` 里刻意**不含 value**：ON DUPLICATE KEY UPDATE 只覆盖元数据，
     * 后台改过的值必须原样保留 —— 这是「同步不冲值」的关键一行。
     *
     * @param list<array<string,mixed>> $rows
     * @return array{created:int,updated:int,disabled:int}
     */
    private static function write(string $plugin, array $rows): array
    {
        $existing = array_map('strval', array_values((array)Db::name('config')->where('plugin', $plugin)->column('name', 'name')));
        $names    = array_column($rows, 'name');

        $created = count(array_diff($names, $existing));
        $updated = count($names) - $created;

        if ($rows !== []) {
            Db::name('config')
                ->duplicate(['title', 'type', 'options', 'group', 'sort', 'admin_only', 'status', 'plugin'])
                ->insertAll($rows);
        }

        // 声明里消失的键：停用而不是删除，值保留，改回来即恢复（与 MenuSyncer 的回收站语义一致）。
        //
        // 只停用**本插件命名空间**（plugin.{插件}.）的键：sys_config 里还混着框架级配置
        // （log.capture_client_profile / upload.* 等，plugin 列也记为 cccms，但由
        // ConfigController 的白名单管理、不归插件声明管）。不加前缀过滤会把它们
        // 当成「声明里消失」一并停用 —— 表现为后台配置页里这几项突然变灰/失效。
        $query = Db::name('config')
            ->where('plugin', $plugin)
            ->where('name', 'like', self::NS . $plugin . '.%')
            ->where('status', 1);
        if ($names !== []) {
            $query->whereNotIn('name', $names);
        }
        $disabled = (int)$query->update(['status' => 0]);

        return ['created' => $created, 'updated' => $updated, 'disabled' => $disabled];
    }

    /**
     * 结构前置检查：老库还没跑迁移时，给出「先跑 db-migrate」的明确指引。
     *
     * 不检查的话报错是 `Unknown column 'plugin' in 'where clause'` ——
     * 看到这句的人第一反应通常是「代码有问题」，而不是「库没升级」。
     */
    private static function assertSchemaReady(): void
    {
        // 用一次最小查询探测列：列不存在时 SQL 解析阶段就会报错，空表也不会误判
        try {
            Db::name('config')->field('plugin')->limit(1)->select();
        } catch (Throwable $e) {
            throw new ApiException(
                'sys_config 缺少 plugin 列（或表不存在），插件配置无法同步。'
                . '请先执行：php webman db-migrate。原始错误：' . $e->getMessage(),
                ErrorCode::INTERNAL_ERROR
            );
        }
    }

    /** 配置值统一按字符串入库，非标量（数组等）转 JSON */
    private static function encodeValue(mixed $value): string
    {
        // 声明里的 switch 出厂值用 bool：false 直接 (string) 会变空串，
        // 被 SysConfig 当成「未配置」而回落声明默认值，配置页也会误标「未设置」。
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if ($value === null || is_scalar($value)) {
            return (string)$value;
        }

        return json_encode($value, JSON_UNESCAPED_UNICODE) ?: '';
    }
}
