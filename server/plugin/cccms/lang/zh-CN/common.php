<?php

declare(strict_types=1);

/**
 * 通用文案（后端）。
 *
 * key 约定：`{命名空间}.{键名}`，命名空间对应本目录下的文件名。
 * 缺 key 时 I18n::t() 会回落到 zh-CN；两边都缺才返回 key 原文并记 warning。
 */
return [
    'not_logged_in'          => '未登录',
    'revoke_unavailable'     => '会话服务暂不可用，操作未生效，请稍后重试',
    'platform_only'          => '平台级功能（{node}），只能在平台租户执行',
    'idempotency_key_reuse'  => '幂等键被用于不同请求，请为每次操作生成新键',
    'session_expired'        => '登录状态已失效，请重新登录',
    'csrf_invalid'           => '页面已过期，请刷新后重试',
    'tenant_context_missing' => '未识别到租户上下文，操作已拒绝',
    'invalid_credentials'    => '登录凭证无效或用户已失效',
    'unauthorized'           => '未登录或登录已失效',
    'no_permission'          => '权限不足：{slug}',
    'permission_not_declared' => '接口未声明权限：{target}',
    'readonly_forbidden'      => '当前角色为只读，不允许执行写操作',
    'too_many_requests'      => '操作过于频繁，请 {seconds} 秒后重试',

    // ---- 协议级错误（中间件产生，与具体业务模块无关） ----
    'method_not_allowed'     => '请求方法不允许：{method}',
    'encoding_not_acceptable' => '响应编码不允许：{encoding}',

    // ---- 通用操作结果（控制器响应 message，各模块复用） ----
    'created'          => '创建成功',
    'updated'          => '更新成功',
    'deleted'          => '删除成功',
    'update_no_effect' => '记录不存在或不在数据范围内，请刷新重试',
    'request_processing' => '同一请求正在处理中，请勿重复提交',
    'idempotency_key_invalid' => '幂等键格式非法（8-64 位字母数字等）',
    'saved'            => '保存成功',
    'imported'         => '导入完成',
    'copied'           => '复制成功',
    'generated'        => '生成成功',
    'moved'            => '移动成功',
    'reset'            => '重置成功',
    'logged_out'       => '已退出',
    'exec_success'     => '执行成功',
    'exec_failed'      => '执行失败',
    'marked_read'      => '已标记为已读',
    'marked_all_read'  => '已全部标记为已读',
    'forced_offline'   => '已强制下线',
    'password_changed' => '密码已修改',
    'device_offline'   => '该设备已下线',

    // 带数量的批量结果
    'updated_count'    => '已更新 {count} 条',
    'deleted_count'    => '已删除 {count} 条',
    'assigned_count'   => '已分配 {count} 条',
    'member_added'     => '已加入 {count} 名成员',
    'member_removed'   => '已移出 {count} 名成员',
    'restored_count'   => '已恢复 {count} 条',
    'purged_count'     => '已彻底删除 {count} 条',

    // 通用校验
    'select_required'  => '请选择要操作的数据',
    // 大表深分页：超过偏移上限时引导用时间范围筛选或「加载更多」（游标）
    'deep_page'        => '翻页过深（>{max} 条），请缩小时间范围',
    'batch_limit'      => '单次最多选择 {max} 项，请分批操作',
    'param_invalid'    => '参数「{field}」不合法',
    'path_id_invalid'  => '资源标识必须为正整数',
];
