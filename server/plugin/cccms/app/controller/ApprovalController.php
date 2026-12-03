<?php

declare(strict_types=1);

namespace plugin\cccms\app\controller;

use plugin\cccms\app\logic\ApprovalLogic;
use plugin\cccms\basic\BaseController;
use plugin\cccms\support\attribute\Permission;
use plugin\cccms\support\attribute\Restrict;
use plugin\cccms\support\I18n;
use plugin\cccms\support\Rest;
use Webman\Http\Request;
use Webman\Http\Response;

/**
 * 高危操作审批中心。
 *
 * 路由是 REST 形态（本模块从第一版就按规范写，不进 `rest-baseline.json`）：
 *   `GET /approval`               列表（含状态字典与待办角标）
 *   `POST /approval`              提交申请
 *   `GET /approval/{id}`          详情
 *   `POST /approval/actions/approve|reject|revoke`  审批动作
 *
 * 权限与动作分离：`approve` / `reject` 是"签字权"，`terminal:danger` 才是"能碰机器"。
 * 两件事分开授权，才能避免"审批人借签字提权"。
 *
 * 菜单节点是 `cccms:approval`（声明在 `db/menu.php`），本类的按钮节点由 perm-scan
 * 按「最长前缀」自动挂到它下面 —— 所以 slug 严格保持 `cccms:approval:动作` 形态，
 * 不要为了让某个动作和菜单同名而写成两段（那会让按钮找不到父节点）。
 */
class ApprovalController extends BaseController
{
    #[Permission(slug: 'cccms:approval:index', title: '审批列表')]
    public function index(Request $request): Response
    {
        $page = ApprovalLogic::paginate($request->get(), $request->user);

        return $this->ok($page + [
            'status_map' => ApprovalLogic::statusMap(),
            'pending'    => ApprovalLogic::pendingCount($request->user),
        ]);
    }

    #[Permission(slug: 'cccms:approval:read', title: '审批详情')]
    public function read(Request $request): Response
    {
        return $this->ok(ApprovalLogic::read(Rest::id($request), $request->user));
    }

    #[Permission(slug: 'cccms:approval:submit', title: '提交高危操作审批')]
    #[Restrict(methods: ['POST'], fields: ['action', 'params', 'target', 'reason'])]
    public function submit(Request $request): Response
    {
        /** @var array<string,mixed> $input */
        $input = (array)$request->post();

        return $this->ok(ApprovalLogic::submit($request->user, $input), I18n::t('approval.submitted'));
    }

    #[Permission(slug: 'cccms:approval:approve', title: '审批通过')]
    #[Restrict(methods: ['POST'], fields: ['id', 'comment'])]
    public function approve(Request $request): Response
    {
        $result = ApprovalLogic::approve(
            (int)$request->post('id', 0),
            (string)$request->post('comment', ''),
            $request->user
        );

        return $this->ok($result, I18n::t('approval.approved'));
    }

    #[Permission(slug: 'cccms:approval:reject', title: '审批驳回')]
    #[Restrict(methods: ['POST'], fields: ['id', 'comment'])]
    public function reject(Request $request): Response
    {
        ApprovalLogic::reject(
            (int)$request->post('id', 0),
            (string)$request->post('comment', ''),
            $request->user
        );

        return $this->ok(null, I18n::t('approval.rejected'));
    }

    #[Permission(slug: 'cccms:approval:revoke', title: '撤回审批申请')]
    #[Restrict(methods: ['POST'], fields: ['id'])]
    public function revoke(Request $request): Response
    {
        ApprovalLogic::revoke((int)$request->post('id', 0), $request->user);

        return $this->ok(null, I18n::t('approval.revoked'));
    }
}
