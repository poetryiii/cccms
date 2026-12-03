<?php

declare(strict_types=1);

namespace plugin\cccms\app\controller;

use plugin\cccms\app\logic\UserLogic;
use plugin\cccms\basic\BaseController;
use plugin\cccms\support\attribute\Permission;
use plugin\cccms\support\attribute\Restrict;
use plugin\cccms\support\I18n;
use plugin\cccms\support\input\UserSaveInput;
use plugin\cccms\support\Rest;
use plugin\cccms\support\input\UserUpdateInput;
use Webman\Http\Request;
use Webman\Http\Response;

/**
 * 用户管理。
 *
 * 写接口统一用 `Restrict(fields: ...)` 声明可写字段：中间件在进入控制器前就把白名单外的键丢掉，
 * Logic 里的 `FilterInput::only()` 是第二道防线（`cccms:write-guard-check` 静态校验那一层）。
 */
class UserController extends BaseController
{
    /** 用户可写列 + 三个关联数组（新增 / 编辑用；关联数组不是表列，由 Logic 摘出来单独处理） */
    private const WRITABLE_WITH_RELATIONS = [
        'username', 'password', 'nickname', 'avatar', 'email', 'phone', 'status', 'remark',
        'role_ids', 'dept_ids', 'post_ids',
    ];

    /**
     * 编辑用：可写列 + 行标识 `id`。
     *
     * `update()` 的 id 由 `$request->input('id')` 读取，而 `input()` 是「先 get 再 post」——
     * 请求体里的 id 一旦被中间件裁掉，就只能拿到 0（`UserLogic::update(0, ...)` 必然 404）。
     */
    private const WRITABLE_WITH_RELATIONS_UPDATE = [
        'username', 'password', 'nickname', 'avatar', 'email', 'phone', 'status', 'remark',
        'role_ids', 'dept_ids', 'post_ids', 'id',
    ];

    #[Permission(slug: 'cccms:user:index', title: '用户列表')]
    public function index(Request $request): Response
    {
        return $this->ok(UserLogic::paginate($request->get()));
    }

    #[Permission(slug: 'cccms:user:read', title: '用户详情')]
    public function read(Request $request): Response
    {
        // 行标识优先取路径参数（`GET /user/{id}`），旧路径（`?id=`）自动回落
        return $this->ok(UserLogic::read(Rest::id($request)));
    }

    /**
     * 权限来源：这个人的每条权限是哪个角色给的（直接 / 继承）。
     *
     * 走子资源语义（用户的权限），不用 `/actions/{verb}` —— 它描述的是
     * 「这个用户当前有哪些授权」，不是一次性动作。
     */
    #[Permission(slug: 'cccms:user:permissions', title: '查看权限来源')]
    public function permissions(Request $request): Response
    {
        return $this->ok(UserLogic::permissionProfile(Rest::id($request)));
    }

    #[Permission(slug: 'cccms:user:save', title: '新增用户')]
    #[Restrict(methods: ['POST'], fields: self::WRITABLE_WITH_RELATIONS)]
    public function save(Request $request): Response
    {
        $input = UserSaveInput::fromRequest($request);

        return $this->ok(['id' => UserLogic::create($input->toArray(), $request->user)], I18n::t('common.created'));
    }

    #[Permission(slug: 'cccms:user:update', title: '更新用户')]
    #[Restrict(methods: ['POST', 'PUT', 'PATCH'], fields: self::WRITABLE_WITH_RELATIONS_UPDATE)]
    public function update(Request $request): Response
    {
        $input = UserUpdateInput::fromRequest($request);
        UserLogic::update($input->id, $input->toArray(), $request->user);

        return $this->ok(null, I18n::t('common.updated'));
    }

    #[Permission(slug: 'cccms:user:delete', title: '删除用户')]
    #[Restrict(methods: ['POST', 'DELETE'], fields: ['id'])]
    public function delete(Request $request): Response
    {
        UserLogic::delete(Rest::id($request), $request->user);
        return $this->ok(null, I18n::t('common.deleted'));
    }

    #[Permission(slug: 'cccms:user:reset_password', title: '重置密码')]
    #[Restrict(methods: ['POST'], fields: ['id', 'password'])]
    public function resetPassword(Request $request): Response
    {
        UserLogic::resetPassword(
            (int)$request->input('id', 0),
            (string)$request->post('password', ''),
            $request->user
        );
        return $this->ok(null, I18n::t('common.reset'));
    }

    /**
     * 一键回收：清空该用户的全部直接角色（部门 / 岗位保留）。
     *
     * 比逐个解绑可靠：漏一个就留一条后门，而这里是一次性把「直接授权」收干净。
     * 每个被收回的角色都会写进授权变更流水，接口调用另有 `sys_log`。
     */
    #[Permission(slug: 'cccms:user:revoke_roles', title: '清空用户角色')]
    #[Restrict(methods: ['POST'], fields: ['id'])]
    public function revokeRoles(Request $request): Response
    {
        $result = UserLogic::revokeRoles((int)$request->input('id', 0), $request->user);

        return $this->ok(
            $result,
            $result['revoked'] === 0
                ? I18n::t('user.revoke_none')
                : I18n::t('user.revoke_success', ['count' => $result['revoked']])
        );
    }

    // ---- 批量操作（越权行自动跳过并回报，不整批失败） ----

    /** 批量启用 / 禁用 */
    #[Permission(slug: 'cccms:user:batch_status', title: '批量启停用户')]
    #[Restrict(methods: ['POST'], fields: ['ids', 'status'])]
    public function batchStatus(Request $request): Response
    {
        $result = UserLogic::batchStatus(
            (array)$request->post('ids', []),
            (int)$request->post('status', 1),
            $request->user
        );

        return $this->ok($result, I18n::t('common.updated_count', ['count' => $result['affected']]));
    }

    #[Permission(slug: 'cccms:user:batch_delete', title: '批量删除用户')]
    #[Restrict(methods: ['POST'], fields: ['ids'])]
    public function batchDelete(Request $request): Response
    {
        $result = UserLogic::batchDelete((array)$request->post('ids', []), $request->user);

        return $this->ok($result, I18n::t('common.deleted_count', ['count' => $result['affected']]));
    }

    /** 批量分配角色 / 部门 / 岗位 */
    #[Permission(slug: 'cccms:user:batch_assign', title: '批量分配')]
    #[Restrict(methods: ['POST'], fields: ['ids', 'role_ids', 'dept_ids', 'post_ids'])]
    public function batchAssign(Request $request): Response
    {
        $result = UserLogic::batchAssign((array)$request->post('ids', []), $request->post(), $request->user);

        return $this->ok($result, I18n::t('common.assigned_count', ['count' => $result['affected']]));
    }
}
