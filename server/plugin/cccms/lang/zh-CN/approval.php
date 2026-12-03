<?php

declare(strict_types=1);

/** 高危操作审批（后端文案）。 */
return [
    'submitted'  => '已提交审批，等待他人处理',
    'approved'   => '审批通过，动作已执行',
    'rejected'   => '已驳回',
    'revoked'    => '已撤回',

    'not_found'  => '审批单不存在或不在你的可见范围内',
    'not_pending' => '该审批单已处理，不能重复操作',
    'already_handled' => '该审批单刚被他人处理，请刷新后查看',
    'self_approve_denied' => '不能审批自己提交的申请',
    'revoke_denied' => '只有申请人本人可以撤回',
    'comment_required' => '驳回时必须填写理由',
    'applicant_missing' => '申请人已失效（删除或禁用），审批单无法执行',
    'exec_failed' => '动作执行失败：{reason}',
    'exec_internal_error' => '内部错误，提供 trace_id={trace}',
    'action_unknown' => '未注册的高危动作：{action}',

    'status_pending'   => '待审批',
    'status_approving' => '执行中',
    'status_rejected'  => '已驳回',
    'status_revoked'   => '已撤回',
    'status_executed'  => '执行成功',
    'status_failed'    => '执行失败',
];
