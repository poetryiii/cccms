<?php

declare(strict_types=1);

/** 角色模块相关文案。 */
return [
    'not_found'              => '角色不存在',
    'no_permission'          => '无权操作该角色',
    'super_member_locked'    => '超管角色成员不能移出，请到用户页调整',
    'code_required'          => '角色标识不能为空',
    // 同 user.username_exists：不给「是否存在」的明确答复
    'code_exists'            => '该角色标识不可用，请更换',
    'code_in_trash'          => '标识已被删除占用，请到回收站处理',
    'code_generate_failed'   => '无法自动生成角色标识，请手动指定',
    'parent_not_found'       => '父角色不存在',
    'inherit_depth_exceeded' => '角色继承深度不能超过 5 层',
    'cannot_delete_super'    => '不能删除超管角色',
    'has_children'           => '存在子角色，无法删除',
    'copy_suffix'            => ' 副本',
    'super_only'             => '超管角色只有超管可以修改',
    'scope_invalid'          => '数据范围档位只能是 1~5',
    'scope_map_invalid'      => '模块档位非法：键为表名或「前缀*」，值1~5',
    // 授权力上限（GrantGuard）：不写具体拥有什么，避免泄露他人权限集合
    'grant_nodes_exceeded'   => '不能授予自己未拥有的权限节点：{nodes}',
    'grant_scope_exceeded'   => '不能授予比自身更宽的数据范围',
    'grant_role_exceeded'    => '不能分配权限高于自身的角色：{nodes}',
    'grant_super_forbidden'  => '不能分配超管角色',
    'resource_forbidden'     => '无权访问该{label}',
    'resource_type_invalid'  => '未知的资源授权类型：{type}',
    'role_not_found'         => '角色不存在或已删除',
    'readonly_super_forbidden' => '不能把超管角色设为只读',
    'readonly_self_lockout'  => '不能把自己持有的角色设为只读',
    // 授权体检（只提示，不拦截保存）
    'health_missing_menu'    => '勾了按钮但没勾菜单，页面进不去',
    'health_no_action'       => '能进菜单但没勾按钮，只能看',
    // 角色权限对比（只读）
    'compare_invalid'        => '请选择两个不同的角色',
    // 授权变更流水（RoleGrantRecorder 写入的 target 快照文案）
    'grant_target_scope'     => '数据范围',
    'grant_target_scope_map' => '按模块数据范围',
    // 流水动作
    'grant_action_create'    => '新建角色',
    'grant_action_delete'    => '删除角色',
    'grant_action_grant'     => '授予',
    'grant_action_revoke'    => '收回',
    'grant_action_change'    => '调整范围',
];
