<?php

declare(strict_types=1);

namespace plugin\cccms\app\controller;

use plugin\cccms\basic\BaseController;
use plugin\cccms\support\attribute\Permission;
use plugin\cccms\support\attribute\Restrict;
use plugin\cccms\support\DataScope;
use plugin\cccms\support\GrantGuard;
use plugin\cccms\support\I18n;
use plugin\cccms\support\RoleScope;
use Webman\Http\Request;
use Webman\Http\Response;

/**
 * 作用域授权：把「某人在哪些部门以什么角色管事」作为独立事实管理（序号 18）。
 *
 * 与「用户管理 → 分配角色」的分工：
 *   - 那边决定**拥有哪些角色**（人事归属）；
 *   - 这边决定**这些角色在哪些部门生效**（授权事实，可带期限，到期自动回收）。
 *
 * 授予动作走 `GrantGuard::assertRoleAssignable()`：能授什么角色受自己档位上限约束，
 * 否则「部门主管」可以给自己授「超管」——这是提权，不是分权。
 */
class RoleScopeController extends BaseController
{
    /** 某人的作用域授权（默认只列生效中的） */
    #[Permission(slug: 'cccms:role:scope', title: '查看作用域授权', sort: 7)]
    public function index(Request $request): Response
    {
        // 不传 user_id 时看自己：少了这个回落，直接调接口拿到的是「空列表」，
        // 与「此人没有任何授权」无法区分，排查时最容易被误读
        $userId = (int)$request->get('user_id', 0);
        if ($userId <= 0) {
            $userId = (int)(DataScope::currentUser()?->id ?? 0);
        }

        return $this->ok(RoleScope::listByUser(
            $userId,
            (bool)$request->get('include_inactive', false)
        ));
    }

    /** 授予 / 改期：同一 (用户, 角色, 部门) 只有一行 */
    #[Permission(slug: 'cccms:role:scope_grant', title: '作用域授权', sort: 8)]
    #[Restrict(methods: ['POST'], fields: ['user_id', 'role_id', 'dept_id', 'valid_from', 'valid_to', 'reason'])]
    public function grant(Request $request): Response
    {
        $roleId = (int)$request->post('role_id', 0);
        GrantGuard::assertRoleAssignable($request->user, [$roleId]);

        return $this->ok(RoleScope::grant(
            (int)$request->post('user_id', 0),
            $roleId,
            (int)$request->post('dept_id', 0),
            (string)$request->post('valid_from', ''),
            (string)$request->post('valid_to', ''),
            (string)$request->post('reason', '')
        ), I18n::t('role_scope.granted'));
    }

    /** 手动收回（到期回收由定时任务负责，不需要人点） */
    #[Permission(slug: 'cccms:role:scope_revoke', title: '收回作用域授权', sort: 9)]
    #[Restrict(methods: ['POST'], fields: ['id', 'reason'])]
    public function revoke(Request $request): Response
    {
        RoleScope::revoke((int)$request->post('id', 0), (string)$request->post('reason', ''));

        return $this->ok(null, I18n::t('role_scope.revoked'));
    }
}
