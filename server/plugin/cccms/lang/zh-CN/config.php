<?php

declare(strict_types=1);

/** 系统配置相关文案。 */
return [
    'admin_only' => '{group} 涉及系统安全，仅超管可改',
    'admin_only_item' => '涉及平台凭证或站点安全，仅超管可改',

    // 变更留痕的理由（写进 sys_change_log.reason，事后看流水能分清是谁出于什么目的改的）
    'reason_save' => '保存配置',
    'reason_rollback' => '回滚上一版',

    'no_prev_version' => '没有可回滚的上一版，首次修改后才有',
    'item_not_found' => '配置项 {name} 不存在或已停用',
];
