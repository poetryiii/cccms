<?php

declare(strict_types=1);

/** 数据权限规则模块文案。 */
return [
    'not_found'                    => '规则不存在',
    'field_required'               => '请选择字段',
    'csv_required'                 => '请上传 CSV 文件',
    'csv_missing_name_column'      => 'CSV 缺少 name 列，请先下载导入模板',
    'row_name_required'            => '第 {line} 行：规则名为空',
    'row_failed'                   => '第 {line} 行：{message}',
    'bound_user_not_found'         => '绑定的用户 ID {id} 不存在',
    'bound_post_not_found'         => '绑定的岗位 ID {id} 不存在',
    'bound_role_not_found'         => '绑定的角色 ID {id} 不存在',
    'bound_dept_not_found'         => '绑定的部门 ID {id} 不存在',
    'unknown_action'               => '未知的规则动作：{action}',
    'invalid_table_name'           => '目标表名不合法',
    'target_table_not_controlled'  => '表 {table} 不在受控表内，请先登记',
    'target_table_not_registered'  => '目标表 {table} 不在受控表内',
    'invalid_field_name'           => '字段名只能是字母、数字、下划线，且不能以数字开头',
    'unknown_operator'             => '未知的操作符：{operator}',
    'unknown_value_type'           => '未知的取值类型：{value_type}',
    'unknown_bind_mode'            => '绑定关系未知：{mode}（or / and）',
    'field_not_in_table'           => '{field} 不在 {table} 中',
    'duplicate'                    => '已存在相同规则（对象、表、字段与动作一致）',
];
