<?php

declare(strict_types=1);

use Cccms\Test\Fixture;
use plugin\cccms\app\logic\ApprovalLogic;
use plugin\cccms\support\ApiException;
use plugin\cccms\support\approval\ApprovalRegistry;
use plugin\cccms\support\approval\TerminalCommandApproval;
use plugin\cccms\support\ErrorCode;
use plugin\cccms\support\Terminal;
use plugin\cccms\support\UserContext;
use think\facade\Db;

/** 断言抛出的异常码：比断言文案稳定（文案会随语言包改） */
$throws = static function (callable $fn, int $code, string $message = ''): void {
    try {
        $fn();
    } catch (ApiException $e) {
        same($code, $e->getCode(), $message !== '' ? $message : '错误码不符');
        return;
    }

    fail('应当抛出 ApiException(' . $code . ')');
};

return static function () use ($throws): void {
    suite('高危操作审批（7.3）');

    test('动作注册表是白名单：未注册的动作码提交时直接拒绝', function () use ($throws): void {
        ok(in_array(TerminalCommandApproval::CODE, ApprovalRegistry::codes(), true), '终端命令必须内置注册');
        same(null, ApprovalRegistry::get('user.nope'), '未注册的动作返回 null');

        $user = new UserContext(id: 1, username: 'tester', superAdmin: true);
        $throws(
            static fn () => ApprovalLogic::submit($user, ['action' => 'user.nope', 'params' => []]),
            ErrorCode::PARAM_INVALID,
            '白名单外的动作不能落审批单（否则审批完没人能执行）'
        );
    });

    test('终端极高危命令：risk >= 3 才有审批档，且参数在申请时就被校验', function (): void {
        same(3, Terminal::RISK_CRITICAL, '极高危档位必须固定为 3（与 config/terminal.php 的 risk 对齐）');

        $handler = new TerminalCommandApproval();
        $user    = new UserContext(id: 1, username: 'tester');

        try {
            $handler->prepare(['key' => 'not_exists', 'params' => []], $user);
            fail('未登记的命令必须拒绝');
        } catch (ApiException $e) {
            same(ErrorCode::NOT_FOUND, $e->getCode());
        }

        $prepared = $handler->prepare(['key' => 'db_upgrade', 'params' => []], $user);
        same('db_upgrade', $prepared['key'], '合法参数应被归一保留');
        same(3, $handler->risk($prepared), '改库结构属于极高危');
        contains('db_upgrade', $handler->title($prepared), '标题要能让人一眼看出是哪条命令');
    });

    test('状态字典覆盖全部状态（前端筛选依赖它）', function (): void {
        $map = ApprovalLogic::statusMap();
        foreach ([0, 1, 2, 3, 4, 5] as $status) {
            ok(isset($map[$status]), '缺少状态 ' . $status . ' 的文案');
        }
        same(6, count($map));
    });

    // ---- 以下用例需要数据库 ----

    test('审批规则：禁止自审 / 驳回必须写理由 / 只有申请人能撤回', function () use ($throws): void {
        $fx   = Fixture::make('approval');
        $mark = $fx->marker();

        $applicantId = $fx->insert('user', $fx->stamp([
            'password'  => '',
            'nickname'  => $mark,
            'status'    => 1,
        ], 'username'));

        $id = $fx->insert('approval', [
            'module'         => 'terminal',
            'action'         => TerminalCommandApproval::CODE,
            'title'          => $mark,
            'target'         => 'db_upgrade',
            'params'         => (string)json_encode(['key' => 'db_upgrade', 'params' => []]),
            'risk'           => 3,
            'status'         => 0,
            'apply_user_id'  => $applicantId,
            'apply_username' => $mark,
        ]);

        $applicant = new UserContext(id: $applicantId, username: $mark, superAdmin: true);
        $approver  = new UserContext(
            id: $applicantId + 100000,
            username: 'approver-' . $mark,
            superAdmin: true,
            permissions: ['cccms:approval:approve', 'cccms:terminal:danger']
        );

        $throws(
            static fn () => ApprovalLogic::reject($id, 'no reason', $applicant),
            ErrorCode::NO_PERMISSION,
            '申请人不能审批（含驳回）自己的单据'
        );
        $throws(
            static fn () => ApprovalLogic::reject($id, '   ', $approver),
            ErrorCode::PARAM_INVALID,
            '驳回必须写理由'
        );
        $throws(
            static fn () => ApprovalLogic::revoke($id, $approver),
            ErrorCode::NO_PERMISSION,
            '非申请人不能撤回'
        );

        ApprovalLogic::revoke($id, $applicant);
        same(ApprovalLogic::STATUS_REVOKED, (int)Db::name('approval')->where('id', $id)->value('status'), '撤回后状态应为 3');

        $throws(
            static fn () => ApprovalLogic::revoke($id, $applicant),
            ErrorCode::CONFLICT,
            '已处理的单据不能再次撤回'
        );

        unset($fx);
    }, true);
};
