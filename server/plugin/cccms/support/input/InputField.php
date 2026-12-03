<?php

declare(strict_types=1);

namespace plugin\cccms\support\input;

use plugin\cccms\support\ApiException;
use plugin\cccms\support\ErrorCode;
use plugin\cccms\support\I18n;
use plugin\cccms\support\Rest;
use Webman\Http\Request;

/**
 * 入参取值与类型转换（供 `support/input` 下的入参值对象使用）。
 *
 * 与 `FilterInput::only()` 的分工：
 *   - `FilterInput::only()` 只做「键的白名单裁剪」，值原样透传（防 Mass Assignment）；
 *   - 这里负责**值的类型契约**：缺必填 / 类型不符 / 枚举越界一律抛 422（`PARAM_INVALID`），
 *     不让脏值一路带到 Logic 深处才炸。
 *
 * 取值统一用 `isset()`：`null` 与「没传」等价（表单不会传 null，JSON 里的 null 语义上
 * 就是「不提供」）。刻意不用 `array_key_exists()`，避免把 null 当成有效值，
 * 也避免「未提供的键」在编辑入口被误判成「清空该字段」。
 */
final class InputField
{
    /**
     * 取字符串（默认去首尾空白）。
     *
     * `$trim = false` 用于密码这类**空白字符有意义**的字段。
     *
     * @param array<string,mixed> $raw
     */
    public static function string(array $raw, string $key, bool $required = false, bool $trim = true): ?string
    {
        if (!isset($raw[$key])) {
            if ($required) {
                self::fail($key, 'required');
            }

            return null;
        }

        $value = $raw[$key];
        if (!is_scalar($value)) {
            self::fail($key, 'invalid_string');
        }

        $text = $trim ? trim((string)$value) : (string)$value;
        if ($required && $text === '') {
            self::fail($key, 'required');
        }

        return $text;
    }

    /**
     * 取整数（接受 int 与纯数字字符串，拒绝 "1abc" / 浮点 / 布尔）。
     *
     * 表单提交的值一律是字符串，所以这里必须显式转换，不能依赖 PHP 的隐式转换 ——
     * `(int)'abc'` 是 0，会把「拼错的值」静默写成 0。
     *
     * @param array<string,mixed> $raw
     */
    public static function int(array $raw, string $key, bool $required = false): ?int
    {
        if (!isset($raw[$key])) {
            if ($required) {
                self::fail($key, 'required');
            }

            return null;
        }

        $value = $raw[$key];
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value)) {
            $text = trim($value);
            if (preg_match('/^-?\d+$/', $text) === 1) {
                return (int)$text;
            }
        }

        self::fail($key, 'invalid_int');
    }

    /**
     * 取枚举位（如 status ∈ {0,1}、data_scope ∈ {1..5}），越界直接 422。
     *
     * 提前挡在入口，是为了避免把违反库表 `CHECK (col IN (...))` 的值带到写库，
     * 那样报出来的是 500 + SQL 错误，调用方看不出是哪个入参不对。
     *
     * @param array<string,mixed> $raw
     * @param list<int>           $allowed
     */
    public static function enumInt(array $raw, string $key, array $allowed, bool $required = false): ?int
    {
        $value = self::int($raw, $key, $required);
        if ($value === null) {
            return null;
        }
        if (!in_array($value, $allowed, true)) {
            self::fail($key, 'invalid_enum', [
                'allowed' => implode('/', array_map('strval', $allowed)),
            ]);
        }

        return $value;
    }

    /**
     * 取字符串枚举（如 `overlap` ∈ {'skip','allow'}），越界直接 422。
     *
     * 与 `enumInt()` 同构：值域来自库表 `CHECK (col IN (...))`，提前挡在入口，
     * 避免违反约束的值走到写库才报 500。
     *
     * @param array<string,mixed> $raw
     * @param list<string>        $allowed
     */
    public static function stringEnum(array $raw, string $key, array $allowed, bool $required = false): ?string
    {
        $value = self::string($raw, $key, $required);
        if ($value === null || $value === '') {
            return null;
        }
        if (!in_array($value, $allowed, true)) {
            self::fail($key, 'invalid_enum', [
                'allowed' => implode('/', $allowed),
            ]);
        }

        return $value;
    }

    /**
     * 取布尔值（接受 bool / 0|1 / '0'|'1' / 'true'|'false'，其余一律 422）。
     *
     * 表单与 JSON 的「假值」写法太多（0、'0'、false、'false'），靠 `filter_var`
     * 的宽口径会把 'abc' 静默当成 false —— 这里收窄成可枚举的写法，拼错就报错。
     *
     * @param array<string,mixed> $raw
     */
    public static function bool(array $raw, string $key, bool $required = false): ?bool
    {
        if (!isset($raw[$key])) {
            if ($required) {
                self::fail($key, 'required');
            }

            return null;
        }

        $value = $raw[$key];
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) && ($value === 0 || $value === 1)) {
            return $value === 1;
        }
        if (is_string($value)) {
            $text = strtolower(trim($value));
            if (in_array($text, ['1', 'true'], true)) {
                return true;
            }
            if (in_array($text, ['0', 'false', ''], true)) {
                return false;
            }
        }

        self::fail($key, 'invalid_bool');
    }

    /**
     * 取 JSON 对象（json 列的入参：接受数组或 JSON 串，其余 422）。
     *
     * `params` 这类 json 列在写库时才校验 JSON 合法性，报出来是 500 + 驱动错误；
     * 这里在入口就解一次，非法 JSON 换成可读的 422。
     *
     * @param array<string,mixed> $raw
     * @return array<array-key,mixed>|null null = 未提供
     */
    public static function json(array $raw, string $key): ?array
    {
        if (!isset($raw[$key])) {
            return null;
        }

        $value = $raw[$key];
        if (is_array($value)) {
            return $value;
        }
        if (is_string($value) && trim($value) !== '') {
            $decoded = json_decode(trim($value), true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        self::fail($key, 'invalid_json');
    }

    /**
     * 取 int id 数组（关联表字段：role_ids / dept_ids / post_ids）。
     *
     * @param array<string,mixed> $raw
     * @return list<int>|null null = 未提供
     */
    public static function intList(array $raw, string $key, bool $required = false): ?array
    {
        $items = self::listValue($raw, $key);
        if ($items === null) {
            if ($required) {
                self::fail($key, 'required');
            }

            return null;
        }

        $out = [];
        foreach ($items as $item) {
            if (is_int($item)) {
                $out[] = $item;
                continue;
            }
            if (is_string($item) && preg_match('/^-?\d+$/', trim($item)) === 1) {
                $out[] = (int)trim($item);
                continue;
            }
            self::fail($key, 'invalid_item');
        }

        return $out;
    }

    /**
     * 取字符串数组（如角色的 `nodes`：权限节点 slug 列表）。
     *
     * @param array<string,mixed> $raw
     * @return list<string>|null null = 未提供
     */
    public static function stringList(array $raw, string $key): ?array
    {
        $items = self::listValue($raw, $key);
        if ($items === null) {
            return null;
        }

        $out = [];
        foreach ($items as $item) {
            if (!is_scalar($item)) {
                self::fail($key, 'invalid_item');
            }
            $text = trim((string)$item);
            if ($text !== '') {
                $out[] = $text;
            }
        }

        return $out;
    }

    /**
     * 更新入口的行标识：**路径参数优先**，其次请求体，最后查询串。
     *
     * REST 化后行标识在路径里（`PUT /user/{id}`），而旧路径把 id 放在
     * 请求体 / 查询串里；两者共用同一个 Input 类，取参口径统一收敛到
     * {@see Rest::id()}，避免每个 `XxxUpdateInput` 各写一遍 `?? 0`。
     *
     * 顺带修掉一个静默错误：旧实现的 `(int)` 强转会把 `id=abc` 变成 0，
     * 最终表现为 404「记录不存在」，而不是 422「参数非法」。
     */
    public static function idFromRequest(Request $request): int
    {
        return Rest::id($request);
    }

    /**
     * 列表值的统一归一：数组原样、空串 = 空列表、JSON 串按 JSON 解、单值视作单元素。
     *
     * 「空串 = 空列表」是为了兼容前端「清空关联」时下发 `role_ids=` 的写法；
     * 「JSON 串按 JSON 解」是因为编辑页回显会把数组序列化后原样带回。
     *
     * @param array<string,mixed> $raw
     * @return list<mixed>|null null = 未提供
     */
    private static function listValue(array $raw, string $key): ?array
    {
        if (!isset($raw[$key])) {
            return null;
        }

        $value = $raw[$key];

        if (is_string($value)) {
            $text = trim($value);
            if ($text === '') {
                return [];
            }
            $decoded = json_decode($text, true);

            return is_array($decoded) ? array_values($decoded) : [$text];
        }

        if (!is_array($value)) {
            self::fail($key, 'invalid_array');
        }

        return array_values($value);
    }

    /**
     * 抛参数错误（统一 422 + 业务码 `PARAM_INVALID`，文案走语言包）。
     *
     * @param array<string,mixed> $extra
     */
    private static function fail(string $key, string $reason, array $extra = []): never
    {
        throw new ApiException(
            I18n::t('input.' . $reason, ['field' => $key] + $extra),
            ErrorCode::PARAM_INVALID
        );
    }
}
