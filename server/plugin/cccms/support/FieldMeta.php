<?php

declare(strict_types=1);

namespace plugin\cccms\support;

/**
 * 字段元数据：把 information_schema 的列定义翻译成「控件 + 校验 + 选项」（序号 63）。
 *
 * 此前 `/generator/columns` 与 `/apidoc/detail` 只下发名称 / 类型 / 必填 / 枚举 / 注释，
 * 前端拿到之后仍要手写 `el-input` 还是 `el-select`、必填提示怎么写、长度上限是多少 ——
 * 于是「同一张表的同一个字段」在列表页、表单页、导入模板里各写一遍，改口径就漏一处。
 *
 * 这里只做「列定义 → 字段描述」这一层纯函数（不查库、不依赖框架），
 * 两处下发（生成器 / 接口文档）与前端表单渲染共用同一份判定。
 *
 * 刻意**不**猜测业务语义（比如把 `type` 列当成某几个选项）：值域只来自库
 * （CHECK 约束 / enum / 列注释），猜错比不猜更糟。
 */
final class FieldMeta
{
    /** 表单不出现的系统列（由后端写入 / 由时间戳自动维护） */
    private const SYSTEM_COLUMNS = [
        'create_by', 'create_time', 'update_time', 'delete_time',
        'created_at', 'updated_at', 'deleted_at',
    ];

    /** 布尔开关的列名约定（与 schema 里 `tinyint` + `1是 0否` 注释一致） */
    private const BOOL_NAMES = ['status', 'enabled', 'disabled', 'is_public', 'is_default', 'is_readonly'];

    /** 上传控件的列名约定 */
    private const UPLOAD_HINTS = ['avatar', 'image', 'img', 'cover', 'thumb', 'file', 'attachment', 'logo'];

    /** 多行文本的列名约定 */
    private const TEXTAREA_NAMES = ['content', 'remark', 'description', 'summary', 'intro', 'params', 'result'];

    /**
     * 单列 → 字段描述。
     *
     * @param  array<string,mixed>              $column `GeneratorLogic::columns()` 的一行
     * @param  array<int,array{value:mixed,label:string}> $enum   `SchemaMeta` 解析出的枚举（可空）
     * @return array{
     *     control:string,
     *     editable:bool,
     *     label:string,
     *     options:array<int,array{value:mixed,label:string}>,
     *     rules:array<string,mixed>
     * }
     */
    public static function describe(array $column, array $enum = []): array
    {
        $name    = strtolower((string)($column['name'] ?? ''));
        $type    = strtolower((string)($column['type'] ?? ''));
        $full    = strtolower((string)($column['full'] ?? $type));
        $extra   = strtolower((string)($column['extra'] ?? ''));
        $comment = trim((string)($column['comment'] ?? ''));
        $primary = (bool)($column['primary'] ?? false);

        $auto     = $primary || str_contains($extra, 'auto_increment') || in_array($name, self::SYSTEM_COLUMNS, true);
        $control  = self::controlOf($name, $type, $full, $comment, $enum);

        return [
            'control'  => $auto ? 'hidden' : $control,
            'editable' => !$auto,
            // 列注释就是最准确的字段名（中文），没有注释退回列名
            'label'    => $comment !== '' ? $comment : $name,
            'options'  => in_array($control, ['select', 'radio'], true) ? $enum : [],
            'rules'    => self::rulesOf($column, $control, $auto),
        ];
    }

    /**
     * 列 → 控件。
     *
     * @param array<int,array{value:mixed,label:string}> $enum
     */
    private static function controlOf(string $name, string $type, string $full, string $comment, array $enum): string
    {
        // 接口文档传的是 OpenAPI 类型（integer / number / boolean），生成器传的是 MySQL 类型；
        // 统一折算成 MySQL 口径，两条下发路径的判定才不会分叉。
        $type = match ($type) {
            'integer' => 'int',
            'number'  => 'decimal',
            'boolean' => 'tinyint',
            default   => $type,
        };

        // 枚举优先：能选出固定值域的，就不该让用户自由输入
        if ($enum !== []) {
            // 两个值的布尔语义用开关更直观（`1是 0否` 这类）
            if (count($enum) === 2 && self::isBoolValues($enum)) {
                return 'switch';
            }

            return count($enum) > 5 ? 'select' : 'radio';
        }

        if (str_starts_with($type, 'enum') || str_starts_with($type, 'set')) {
            return 'select';
        }
        if ($type === 'json') {
            return 'textarea';
        }
        if (in_array($type, ['date'], true)) {
            return 'date';
        }
        if (in_array($type, ['datetime', 'timestamp'], true)) {
            return 'datetime';
        }
        if (in_array($type, ['tinyint', 'smallint', 'mediumint', 'int', 'bigint', 'decimal', 'float', 'double'], true)) {
            // `tinyint(1)` 是布尔语义的通用约定；列名命中开关名单同样按开关处理
            if (str_starts_with($full, 'tinyint(1)') || in_array($name, self::BOOL_NAMES, true)
                || str_starts_with($name, 'is_') || str_contains($comment, '1是')) {
                return 'switch';
            }

            return 'number';
        }
        if (str_contains($name, 'password') || str_contains($name, 'secret')) {
            return 'password';
        }
        if (self::looksLikeUpload($name, $comment)) {
            return 'upload';
        }
        if (in_array($type, ['text', 'mediumtext', 'longtext'], true) || in_array($name, self::TEXTAREA_NAMES, true)) {
            return 'textarea';
        }
        // 长 varchar 也按多行文本框处理（单行输入框装不下，体验上也没有人愿意横向滚动）
        $length = self::lengthOf($full);
        if ($length !== null && $length > 255) {
            return 'textarea';
        }

        return 'input';
    }

    /**
     * 校验规则（前端直接映射成 Element Plus 的 `rules`）。
     *
     * @param  array<string,mixed> $column
     * @return array<string,mixed>
     */
    private static function rulesOf(array $column, string $control, bool $auto): array
    {
        $name     = strtolower((string)($column['name'] ?? ''));
        $full     = strtolower((string)($column['full'] ?? $column['type'] ?? ''));
        $nullable = (bool)($column['nullable'] ?? true);
        $default  = $column['default'] ?? null;

        $rules = [
            // 自增列 / 系统列不校验：表单里根本不提交它们
            'required'   => !$auto && !$nullable && $default === null,
            'max_length' => null,
            'min'        => null,
            'max'        => null,
            'precision'  => null,
            'pattern'    => null,
        ];

        if ($control === 'hidden') {
            return $rules;
        }

        $length = self::lengthOf($full);
        if ($length !== null && in_array($control, ['input', 'textarea', 'password', 'upload'], true)) {
            $rules['max_length'] = $length;
        }

        if (in_array($control, ['number', 'switch'], true)) {
            // unsigned 的整数不允许负数：前端 el-input-number 的 min 直接给 0
            if (str_contains($full, 'unsigned')) {
                $rules['min'] = 0;
            }
            if (preg_match('/decimal\((\d+),(\d+)\)/', $full, $m) === 1) {
                $rules['precision'] = (int)$m[2];
            }
        }

        if (str_contains($name, 'email') || str_contains((string)($column['comment'] ?? ''), '邮箱')) {
            $rules['pattern'] = 'email';
        } elseif (str_contains($name, 'url') || str_contains($name, 'link') || str_contains($name, 'website')) {
            $rules['pattern'] = 'url';
        }

        return $rules;
    }

    /** `varchar(64)` / `char(2)` → 64 / 2；其它类型返回 null */
    private static function lengthOf(string $full): ?int
    {
        if (preg_match('/^(?:var)?char\((\d+)\)/', $full, $m) === 1) {
            return (int)$m[1];
        }

        return null;
    }

    /**
     * 两个枚举值是否构成布尔（`0/1`）。
     *
     * @param array<int,array{value:mixed,label:string}> $enum
     */
    private static function isBoolValues(array $enum): bool
    {
        $values = array_map(static fn (array $item): string => (string)$item['value'], $enum);
        sort($values);

        return $values === ['0', '1'];
    }

    private static function looksLikeUpload(string $name, string $comment): bool
    {
        foreach (self::UPLOAD_HINTS as $hint) {
            if (str_contains($name, $hint)) {
                return true;
            }
        }

        return str_contains($comment, '图片') || str_contains($comment, '附件') || str_contains($comment, '头像');
    }
}
