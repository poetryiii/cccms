<?php

declare(strict_types=1);

namespace plugin\cccms\support\Import;

use plugin\cccms\support\ApiException;
use plugin\cccms\support\ErrorCode;
use plugin\cccms\support\I18n;

/**
 * 导入定义注册表：类型标识 → `Definition`。
 *
 * ## 为什么用「类型标识 + 配置合并」而不是自动扫描
 *
 * 导入模板是**契约**：列名、必填、枚举一旦发布，用户的表格就按它填了。自动扫描控制器
 * 或许能猜出「有导入功能」，但猜不出「这一列叫什么、哪些值合法」。所以这里要求显式声明：
 *   - 内置模块写在 `builtin()` 里；
 *   - 业务插件放 `plugin/{plugin}/config/import.php`，返回 `[['type'=>…,'title'=>…], …]`，
 *     与本目录的 `Definition` 同构（数组形式，避免插件依赖基座类名）。
 */
final class Registry
{
    /** @var array<string,Definition>|null */
    private static ?array $definitions = null;

    /**
     * @return array<string,Definition>
     */
    public static function all(): array
    {
        return self::$definitions ??= self::build();
    }

    /**
     * 按类型取定义；未注册的类型直接拒绝（不回落到「通用导入」——
     * 没有列定义的导入无法校验，只会把脏数据写进库）。
     */
    public static function get(string $type): Definition
    {
        $definitions = self::all();
        if (!isset($definitions[$type])) {
            throw new ApiException(
                I18n::t('import.unknown_type', ['type' => $type]),
                ErrorCode::PARAM_INVALID
            );
        }

        return $definitions[$type];
    }

    public static function flush(): void
    {
        self::$definitions = null;
    }

    /** @return array<string,Definition> */
    private static function build(): array
    {
        $specs = self::builtin();

        // 业务插件：`config/import.php` 与本文件同构，插件不必 require 基座类
        foreach (glob(base_path() . '/plugin/*', GLOB_ONLYDIR) ?: [] as $dir) {
            $file = $dir . '/config/import.php';
            if (!is_file($file)) {
                continue;
            }
            $extra = require $file;
            if (is_array($extra)) {
                $specs = array_merge($specs, array_values($extra));
            }
        }

        $definitions = [];
        foreach ($specs as $spec) {
            $definition = self::make($spec);
            $definitions[$definition->type] = $definition;
        }

        return $definitions;
    }

    /**
     * @param array<string,mixed> $spec
     * @return array<string,mixed>
     */
    private static function builtin(): array
    {
        return [
            [
                'type' => 'cccms:dict_item',
                'title' => I18n::t('import.type_dict_item'),
                'handler' => \plugin\cccms\app\logic\DictItemImportHandler::class,
                'columns' => [
                    ['name' => 'type_code', 'label' => I18n::t('import.col_dict_type'), 'required' => true, 'max' => 64],
                    ['name' => 'label', 'label' => I18n::t('import.col_label'), 'required' => true, 'max' => 64],
                    ['name' => 'value', 'label' => I18n::t('import.col_value'), 'required' => true, 'max' => 64, 'unique' => true],
                    ['name' => 'sort', 'label' => I18n::t('import.col_sort'), 'type' => 'int'],
                    ['name' => 'status', 'label' => I18n::t('import.col_status'), 'type' => 'enum', 'enum' => ['1' => I18n::t('import.status_on'), '0' => I18n::t('import.status_off')]],
                ],
                'sample' => [
                    ['sys_user_sex', I18n::t('import.sample_male'), '1', '1', I18n::t('import.status_on')],
                ],
            ],
        ];
    }

    /**
     * @param array<string,mixed> $spec
     */
    private static function make(array $spec): Definition
    {
        $type    = (string)($spec['type'] ?? '');
        $handler = (string)($spec['handler'] ?? '');
        if ($type === '') {
            throw new ApiException(I18n::t('import.definition_invalid'), ErrorCode::SERVICE_UNAVAILABLE);
        }
        if ($handler === '' || !class_exists($handler) || !is_subclass_of($handler, Handler::class)) {
            throw new ApiException(
                I18n::t('import.handler_missing', ['type' => $type]),
                ErrorCode::SERVICE_UNAVAILABLE
            );
        }

        return new Definition(
            type: $type,
            title: (string)($spec['title'] ?? $type),
            columns: is_array($spec['columns'] ?? null) ? array_values($spec['columns']) : [],
            handler: $handler,
            sample: is_array($spec['sample'] ?? null) ? array_values($spec['sample']) : [],
            maxRows: (int)($spec['max_rows'] ?? \plugin\cccms\support\Csv::MAX_ROWS),
        );
    }
}
