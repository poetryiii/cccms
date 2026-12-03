<?php

declare(strict_types=1);

namespace plugin\cccms\support\approval;

use plugin\cccms\support\ErrorCode;
use plugin\cccms\support\ApiException;
use plugin\cccms\support\I18n;
use plugin\cccms\support\Terminal;
use plugin\cccms\support\UserContext;

/**
 * 终端极高危命令（`risk >= 3`，如改库结构、整表清理）的审批执行器。
 *
 * ## 为什么这一类必须先审批
 *
 * `risk >= 2` 的"手输命令 key"二次确认防的是**手滑**；而 `risk >= 3` 的命令一旦执行
 * 无法靠业务回滚（改结构、清数据），它需要防的是**单点决策**：一个人判断失误就是事故。
 * 所以这一档改成"申请 → 另一个人签字 → 才真正投递"。
 *
 * ## 审批人必须自己有 danger 权限
 *
 * 否则"谁能点通过"就等于"谁能提权"：一个只有 `terminal:run` 的账号提交备份删除，
 * 一个只有 `approval:approve` 的账号点通过，两个人的权限拼起来越过了 `terminal:danger`。
 */
final class TerminalCommandApproval implements ApprovalHandler
{
    public const CODE = 'terminal.run';

    public function code(): string
    {
        return self::CODE;
    }

    /** @param array<string,mixed> $params */
    public function title(array $params): string
    {
        $key = (string)($params['key'] ?? '');

        return '执行终端命令：' . $key;
    }

    /** @param array<string,mixed> $params */
    public function risk(array $params): int
    {
        $command = Terminal::find((string)($params['key'] ?? ''));

        return (int)($command['risk'] ?? Terminal::RISK_CRITICAL);
    }

    /**
     * @param  array<string,mixed> $params
     * @return array<string,mixed>
     */
    public function prepare(array $params, UserContext $applicant): array
    {
        $key      = trim((string)($params['key'] ?? ''));
        $rawParam = $params['params'] ?? [];
        $command  = Terminal::find($key);

        if ($command === null) {
            throw new ApiException(I18n::t('terminal.not_found'), ErrorCode::NOT_FOUND);
        }
        if (!is_array($rawParam)) {
            throw new ApiException(I18n::t('common.param_invalid', ['field' => 'params']), ErrorCode::PARAM_INVALID);
        }

        // 用终端的同一套白名单校验：申请时就把错参数挡住，
        // 而不是等审批人签完字才在执行阶段失败（那种失败没人愿意再走一遍流程）
        return [
            'key'    => (string)$command['key'],
            'params' => Terminal::validate($command, $rawParam),
        ];
    }

    /** @param array<string,mixed> $params */
    public function execute(array $params, UserContext $applicant, UserContext $approver): string
    {
        if (!$approver->hasPermission('cccms:terminal:danger')) {
            throw new ApiException(I18n::t('terminal.danger_forbidden'), ErrorCode::NO_PERMISSION);
        }

        $key  = (string)($params['key'] ?? '');
        $args = is_array($params['params'] ?? null) ? (array)$params['params'] : [];

        $result = \plugin\cccms\app\logic\TerminalLogic::run(
            $key,
            $args,
            $key,           // 已审批：确认串不再校验（审批单本身就是凭据）
            true,           // canDanger：审批人已在上方校验过
            $approver->id,
            true            // approved：跳过二次确认与审批复入
        );

        return '作业已投递：#' . (string)($result['job_id'] ?? '?') . '（' . $key . '）';
    }
}
