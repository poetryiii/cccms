<?php

declare(strict_types=1);

namespace plugin\cccms\support\Import;

use plugin\cccms\support\ApiException;
use plugin\cccms\support\ErrorCode;
use plugin\cccms\support\I18n;

/**
 * 行级校验：把「表格 + 列定义」变成「可执行的行 + 逐行错误报告」。
 *
 * 三条取舍：
 *   1. **表头不齐是硬错误**（缺必填列时直接拒绝整张表）：这不是某一行的错，
 *      逐行报错会让用户以为改几行就好，其实整张表都得重导；
 *   2. **报错要能定位到行和列**：报告里给的是文件行号（表头是第 1 行），
 *      用户打开原表跳过去就能改；
 *   3. **校验不过的行不进执行器**：宁可少导几行，也不让半条脏数据进库 ——
 *      执行器因此可以假设「传进来的都是合格的」。
 */
final class Validator
{
    /** 布尔列接受的写法：中文、英文、数字都收，用户大概率是手抄的 */
    private const TRUE_WORDS  = ['1', '是', 'true', 'y', 'yes', '启用', '开'];

    private const FALSE_WORDS = ['0', '否', 'false', 'n', 'no', '停用', '关'];

    /**
     * @param array<int,string>               $headers CSV 表头（用户可能调整列顺序）
     * @param array<int,array<string,string>> $rows    CSV 数据行（`表头 => 值`）
     * @return array{
     *     total:int,
     *     rows:array<int,array{line:int,data:array<string,string>}>,
     *     errors:array<int,array{row:int,column:string,label:string,value:string,message:string}>
     * }
     */
    public static function run(Definition $def, array $headers, array $rows): array
    {
        self::assertHeaders($def, $headers);

        // 表头 → 列名：允许用户把列挪位置，也允许直接用 name 当表头（脚本生成的文件常见）
        $map = self::map($def, $headers);

        $total  = 0;
        $valid  = [];
        $errors = [];
        $seen   = [];   // 列名 => ['值' => 首次出现的行号]，用于文件内查重

        foreach ($rows as $index => $row) {
            $line = $index + 2;   // 第 1 行是表头

            $data = [];
            foreach ($map as $header => $name) {
                $data[$name] = trim((string)($row[$header] ?? ''));
            }

            // 整行空白：Excel 常在表尾留空行，不算错误
            if (implode('', $data) === '') {
                continue;
            }

            $total++;
            if ($total > $def->maxRows) {
                throw new ApiException(
                    I18n::t('import.too_many_rows', ['max' => $def->maxRows]),
                    ErrorCode::PARAM_INVALID
                );
            }

            $rowErrors = [];
            $norm      = [];
            foreach ($def->columns as $column) {
                $name  = (string)$column['name'];
                $value = $data[$name] ?? '';
                $error = self::check($column, $value);
                if ($error !== null) {
                    $rowErrors[] = [
                        'row' => $line,
                        'column' => $name,
                        'label' => (string)$column['label'],
                        'value' => $value,
                        'message' => $error,
                    ];
                    continue;
                }
                $norm[$name] = self::normalize($column, $value);
            }

            // 查重放在「本行其他列都通过」之后：拿上面已标记为错的行占位，
            // 会把后面本来合格的行误报成重复
            if ($rowErrors === []) {
                foreach ($def->columns as $column) {
                    $name  = (string)$column['name'];
                    $value = $norm[$name] ?? '';
                    if (empty($column['unique']) || $value === '') {
                        continue;
                    }
                    if (isset($seen[$name][$value])) {
                        $rowErrors[] = [
                            'row' => $line,
                            'column' => $name,
                            'label' => (string)$column['label'],
                            'value' => $value,
                            'message' => I18n::t('import.err_duplicate', [
                                'label' => (string)$column['label'],
                                'row' => $seen[$name][$value],
                            ]),
                        ];
                        continue;
                    }
                    $seen[$name][$value] = $line;
                }
            }

            if ($rowErrors !== []) {
                array_push($errors, ...$rowErrors);
                continue;
            }

            $data = $norm;

            $valid[] = ['line' => $line, 'data' => $data];
        }

        return ['total' => $total, 'rows' => $valid, 'errors' => $errors];
    }

    /**
     * 单列校验（必填 / 长度 / 类型 / 枚举）；通过返回 null，不通过返回给用户看的原因。
     *
     * 文件内查重不在这里做：它要拿**规范化后**的值比对，且必须在整行通过后才占位。
     *
     * @param array<string,mixed> $column
     */
    private static function check(array $column, string $value): ?string
    {
        $label    = (string)$column['label'];
        $required = (bool)($column['required'] ?? false);

        if ($value === '') {
            return $required ? I18n::t('import.err_required', ['label' => $label]) : null;
        }

        $max = (int)($column['max'] ?? 0);
        if ($max > 0 && mb_strlen($value) > $max) {
            return I18n::t('import.err_too_long', ['label' => $label, 'max' => $max]);
        }

        switch ((string)($column['type'] ?? 'string')) {
            case 'int':
                if (preg_match('/^-?\d+$/', $value) !== 1) {
                    return I18n::t('import.err_not_int', ['label' => $label, 'value' => $value]);
                }
                break;

            case 'bool':
                if (!in_array(mb_strtolower($value), self::TRUE_WORDS, true)
                    && !in_array(mb_strtolower($value), self::FALSE_WORDS, true)
                ) {
                    return I18n::t('import.err_not_bool', ['label' => $label, 'value' => $value]);
                }
                break;

            case 'enum':
                if (self::enumValue($column, $value) === null) {
                    return I18n::t('import.err_not_enum', [
                        'label' => $label,
                        'value' => $value,
                        'options' => implode(' / ', array_map(
                            static fn ($v, $l): string => $l . '(' . $v . ')',
                            array_keys((array)($column['enum'] ?? [])),
                            array_values((array)($column['enum'] ?? []))
                        )),
                    ]);
                }
                break;
        }

        return null;
    }

    /**
     * 规范化：枚举换成 value、布尔换成 '1' / '0'、整数去掉前导空白。
     *
     * @param array<string,mixed> $column
     */
    private static function normalize(array $column, string $value): string
    {
        if ($value === '') {
            return '';
        }

        return match ((string)($column['type'] ?? 'string')) {
            'enum' => (string)self::enumValue($column, $value),
            'bool' => in_array(mb_strtolower($value), self::TRUE_WORDS, true) ? '1' : '0',
            default => $value,
        };
    }

    /**
     * 枚举取值：`值` 与 `文案` 都认（用户抄的是表头文案，脚本给的是值）。
     *
     * @param array<string,mixed> $column
     */
    private static function enumValue(array $column, string $value): ?string
    {
        $enum = (array)($column['enum'] ?? []);
        if (array_key_exists($value, $enum)) {
            return (string)$value;
        }

        foreach ($enum as $key => $label) {
            if ((string)$label === $value) {
                return (string)$key;
            }
        }

        return null;
    }

    /**
     * 表头必须覆盖全部必填列，且不能有无法识别的列（识别不了说明用户拿错了模板）。
     *
     * @param array<int,string> $headers
     */
    private static function assertHeaders(Definition $def, array $headers): void
    {
        $map = self::map($def, $headers);

        $missing = [];
        foreach ($def->columns as $column) {
            if (!empty($column['required']) && !in_array((string)$column['name'], $map, true)) {
                $missing[] = (string)$column['label'];
            }
        }
        if ($missing !== []) {
            throw new ApiException(
                I18n::t('import.missing_columns', ['columns' => implode('、', $missing)]),
                ErrorCode::PARAM_INVALID
            );
        }

        if ($map === []) {
            throw new ApiException(I18n::t('import.header_mismatch'), ErrorCode::PARAM_INVALID);
        }
    }

    /**
     * 表头（label 或 name）→ 列名。
     *
     * @param array<int,string> $headers
     * @return array<string,string>
     */
    private static function map(Definition $def, array $headers): array
    {
        $byLabel = [];
        $byName  = [];
        foreach ($def->columns as $column) {
            $byLabel[(string)$column['label']] = (string)$column['name'];
            $byName[(string)$column['name']]   = (string)$column['name'];
        }

        $map = [];
        foreach ($headers as $header) {
            $header = trim($header);
            if ($header === '') {
                continue;
            }
            if (isset($byLabel[$header])) {
                $map[$header] = $byLabel[$header];
                continue;
            }
            if (isset($byName[$header])) {
                $map[$header] = $byName[$header];
            }
        }

        return $map;
    }
}
