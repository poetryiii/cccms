<?php

declare(strict_types=1);

/**
 * 高危权限点说明（授权树里悬停 / 点问号时展示）。
 *
 * **有 key 才会有提示**：这份表本身就是「值得提醒的权限点」清单，没登记的节点
 * 不显示任何图标 —— 不按动作名硬造文案（「导出 / 查看」这类动作在各模块语义并不统一，
 * 猜错比不提示更误导）。
 *
 * 文案只回答一句「勾了会怎样」，不写操作步骤：步骤会随界面变化，后果不会。
 */
return [
    // 角色是权限的源头：能改角色，基本等于能改任何人的权限
    'cccms:role:save'           => '新建角色即授出节点与档位，可拼出任意权限',
    'cccms:role:update'         => '改角色节点与档位：可提权，也可降权',
    'cccms:role:delete'         => '删除角色后成员立即失去该权限（可恢复）',
    'cccms:role:resource_save'  => '清空 = 放开全部资源',
    'cccms:role:member_add'     => '加进角色即获得这套权限，可能高于原有权限',
    'cccms:role:member_remove'  => '把人移出角色，对方下一次请求就失去这份权限',
    'cccms:role:grant_log'      => '能看到所有角色的授权变更记录，含其他管理员的调整',

    // 账号
    'cccms:user:reset_password' => '可改该账号密码，之后能以对方身份登录',
    'cccms:user:batch_assign'   => '整体替换用户的角色集合：没勾到的角色会被清掉',
    'cccms:user:delete'         => '删除账号（软删进回收站，可恢复）',
    'cccms:user:force_delete'   => '彻底删除账号，不可恢复',
    'cccms:user:read'           => '用户详情含手机号、邮箱等个人信息',
    'cccms:user:permissions'    => '能看到某个人拥有哪些权限，属于较敏感的信息面',
    'cccms:user:revoke_roles'   => '清空 = 立即停用其后台权限',

    // 菜单即权限节点
    'cccms:menu:save'           => '新增节点：授权树与接口校验以此 slug 为准',
    'cccms:menu:update'         => '改 slug 会让已授权按钮失效',
    'cccms:menu:delete'         => '删掉节点等于同时收回该节点在所有角色上的授权',

    // 数据权限
    'cccms:data_rule:save'      => '规则叠加在档位上，可能放宽可见范围',
    'cccms:data_rule:table_save'=> '决定哪些表能配行级规则，登记后可被规则改写',

    // 平台设施
    'cccms:config:save'         => '改系统参数，可能影响全站行为（含安全开关）',
    'cccms:terminal:run'        => '在服务器上执行命令：同时握有应用与主机两层权限',
    'cccms:upgrade:run'         => '触发升级，会改数据库结构与代码',
    'cccms:backup:download'     => '下载整库备份：包含全部租户的数据',
    'cccms:backup:restore'      => '用备份覆盖当前库，等于回滚线上数据',
    'cccms:log:delete'          => '删审计日志，会在追溯链上留下缺口',
    'cccms:log:export'          => '导出日志：含 IP、UA 与请求参数',
    'cccms:crontab:run'         => '立即执行任务，以任务属主租户的身份跑',
    'cccms:job:replay'          => '死信重放会重跑副作用，确认幂等',

];
