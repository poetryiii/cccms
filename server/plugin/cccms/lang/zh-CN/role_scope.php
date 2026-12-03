<?php

declare(strict_types=1);

/** 作用域授权（用户 × 角色 × 部门，可带有效期）文案。 */
return [
    'period_invalid' => '有效期不合法：截止时间必须晚于开始时间',
    'period_expired' => '截止时间已经过去，这样的授权等于没授',
    'time_invalid' => '时间格式需 Y-m-d 或含时分秒',
    'target_missing' => '{table}#{id} 不存在或不属于租户',
    'role_not_held' => '该用户未持有此角色，请先分配',
    'not_found' => '授权记录不存在',
    'revoked_manual' => '手动收回',
    'granted' => '授权成功',
    'revoked' => '已收回',
];
