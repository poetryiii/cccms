<?php

declare(strict_types=1);

/**
 * 入参校验文案（`support/input` 下的值对象使用）。
 *
 * `{field}` 是请求体里的字段名（列名口径），便于调用方直接定位是哪个参数不对。
 */
return [
    'required'       => '{field} 不能为空',
    'invalid_string' => '{field} 必须是字符串',
    'invalid_int'    => '{field} 必须是整数',
    'invalid_enum'   => '{field} 只能是 {allowed} 之一',
    'invalid_array'  => '{field} 必须是数组',
    'invalid_item'   => '{field} 的每一项格式非法',
    'invalid_bool'   => '{field} 必须是布尔值',
    'invalid_json'   => '{field} 必须是 JSON 对象',
];
