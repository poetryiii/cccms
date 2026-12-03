<?php

declare(strict_types=1);

/** 统一导入（模板 / 校验 / 执行 / 结果）文案。 */
return [
    // 定义与类型
    'unknown_type' => '未知的导入类型：{type}',
    'definition_invalid' => '导入定义缺少类型标识',
    'handler_missing' => '类型 {type} 的执行器不存在',
    'type_dict_item' => '字典项',

    // 模板列
    'col_dict_type' => '字典类型编码',
    'col_label' => '标签',
    'col_value' => '值',
    'col_sort' => '排序',
    'col_status' => '状态',
    'status_on' => '启用',
    'status_off' => '停用',
    'sample_male' => '男',

    // 文件
    'file_required' => '请选择要导入的文件',
    'file_empty' => '上传文件读取失败或为空',
    'file_too_large' => '文件过大（上限 {mb}MB）',
    'file_type_invalid' => '只支持 CSV 文件（可先用模板另存为 CSV）',

    // 校验
    'too_many_rows' => '行数超上限（{max} 行），请分批导入',
    'missing_columns' => '导入文件缺少必填列：{columns}',
    'header_mismatch' => '表头无法识别，请使用下载的模板',
    'err_required' => '「{label}」不能为空',
    'err_too_long' => '「{label}」超长（最多 {max} 字）',
    'err_not_int' => '「{label}」必须是整数',
    'err_not_bool' => '「{label}」只能是是/否',
    'err_not_enum' => '「{label}」取值非法：{value}',
    'err_duplicate' => '「{label}」重复（同第 {row} 行）',

    // 任务与结果
    'task_not_found' => '导入任务不存在',
    'source_expired' => '上传文件已过期，请重新上传',
    'report_write_failed' => '导入结果写入失败，请稍后重试',
    'report_not_ready' => '导入结果尚未生成，请稍后再试',
    'report_row' => '行号',
    'report_column' => '列',
    'report_value' => '值',
    'report_reason' => '原因',

    // 业务执行
    'dict_type_missing' => '字典类型编码 {code} 不存在',
];
