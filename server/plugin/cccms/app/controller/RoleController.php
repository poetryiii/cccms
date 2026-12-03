<?php

declare(strict_types=1);

namespace plugin\cccms\app\controller;

use plugin\cccms\app\logic\MemberLogic;
use plugin\cccms\app\logic\RoleGrantRecorder;
use plugin\cccms\app\logic\RoleLogic;
use plugin\cccms\app\model\Role;
use plugin\cccms\basic\BaseController;
use plugin\cccms\support\ApiException;
use plugin\cccms\support\attribute\Permission;
use plugin\cccms\support\attribute\Restrict;
use plugin\cccms\support\ErrorCode;
use plugin\cccms\support\GrantGuard;
use plugin\cccms\support\I18n;
use plugin\cccms\support\input\RoleSaveInput;
use plugin\cccms\support\Rest;
use plugin\cccms\support\RoleResourceGrant;
use plugin\cccms\support\RoleResourceRegistry;
use Webman\Http\Request;
use Webman\Http\Response;

class RoleController extends BaseController
{
    /** 可写列（与 RoleLogic::FIELDS 同一份口径；nodes 是授权节点数组） */
    private const WRITABLE = ['name', 'code', 'data_scope', 'data_scope_map', 'is_readonly', 'parent_id', 'sort', 'status', 'remark', 'nodes'];

    /** 更新用：可写列 + 行标识 id（更新入口的 id 也在请求体里） */
    private const WRITABLE_UPDATE = ['name', 'code', 'data_scope', 'data_scope_map', 'is_readonly', 'parent_id', 'sort', 'status', 'remark', 'nodes', 'id'];

    #[Permission(slug: 'cccms:role:index', title: '角色列表')]
    public function index(Request $request): Response
    {
        return $this->ok(RoleLogic::paginate($request->get()));
    }

    #[Permission(slug: 'cccms:role:tree', title: '角色树')]
    public function tree(Request $request): Response
    {
        return $this->ok(RoleLogic::tree());
    }

    #[Permission(slug: 'cccms:role:read', title: '角色详情')]
    public function read(Request $request): Response
    {
        // 行标识优先取路径参数（`GET /role/{id}`），旧写法（`?id=`）由 Rest 兜底
        return $this->ok(RoleLogic::read(Rest::id($request)));
    }

    /**
     * 两个角色的权限差异（只读）。
     *
     * 排查「为什么他能进这个页面，我不能」时，比逐个展开授权树快得多。
     */
    #[Permission(slug: 'cccms:role:compare', title: '角色权限对比')]
    public function compare(Request $request): Response
    {
        $left  = (int)$request->input('left', 0);
        $right = (int)$request->input('right', 0);
        if ($left <= 0 || $right <= 0 || $left === $right) {
            throw new ApiException(I18n::t('role.compare_invalid'), ErrorCode::PARAM_INVALID);
        }

        return $this->ok(RoleLogic::compare($left, $right));
    }

    /** 授权变更流水（分页，新的在前；支持 action 过滤） */
    #[Permission(slug: 'cccms:role:grant_log', title: '授权变更流水')]
    public function grantLogs(Request $request): Response
    {
        return $this->ok(RoleLogic::grantLogs(Rest::id($request), $request->get()));
    }

    #[Permission(slug: 'cccms:role:save', title: '新增角色')]
    #[Restrict(methods: ['POST'], fields: self::WRITABLE)]
    public function save(Request $request): Response
    {
        $input = RoleSaveInput::fromRequest($request);
        $id    = RoleLogic::create($input->toArray(), $request->user);

        // warnings 是「保存成功、但值得再看一眼」的提示（见 RoleLogic::healthOf），空数组表示没问题
        return $this->ok(
            ['id' => $id, 'warnings' => RoleLogic::healthOf($id)],
            I18n::t('common.created')
        );
    }

    #[Permission(slug: 'cccms:role:update', title: '更新角色')]
    #[Restrict(methods: ['PUT', 'PATCH'], fields: self::WRITABLE_UPDATE)]
    public function update(Request $request): Response
    {
        $id = Rest::id($request);
        RoleLogic::update($id, $request->post(), $request->user);

        return $this->ok(['warnings' => RoleLogic::healthOf($id)], I18n::t('common.updated'));
    }

    #[Permission(slug: 'cccms:role:delete', title: '删除角色')]
    #[Restrict(methods: ['DELETE'], fields: ['id'])]
    public function delete(Request $request): Response
    {
        RoleLogic::delete(Rest::id($request), $request->user);
        return $this->ok(null, I18n::t('common.deleted'));
    }

    /** 复制角色（含档位与节点授权；可选「另存为模板」＝ 复制为禁用角色） */
    #[Permission(slug: 'cccms:role:copy', title: '复制角色')]
    #[Restrict(methods: ['POST'], fields: ['id', 'name', 'code', 'parent_id', 'sort', 'status'])]
    public function copy(Request $request): Response
    {
        $post = $request->post();

        return $this->ok(['id' => RoleLogic::copy((int)$request->input('id', 0), $post, $request->user)], I18n::t('common.copied'));
    }

    /*
     * 成员管理的 4 个接口各有独立权限点（同 DeptController：以前复用 index / update）。
     * 「成员列表 / 候选 / 加入 / 移出」是成组使用的：给「加入/移出」时记得同时给「候选」，
     * 否则选人弹窗搜不出人来。
     */

    /** 角色成员（分页，支持关键字） */
    #[Permission(slug: 'cccms:role:member', title: '角色成员')]
    public function users(Request $request): Response
    {
        return $this->ok(MemberLogic::paginate('role', (int)$request->input('id', 0), $request->get()));
    }

    /** 候选成员（人员选择弹窗的远程搜索，已排除当前角色下的人） */
    #[Permission(slug: 'cccms:role:member_candidate', title: '角色成员候选')]
    public function userCandidates(Request $request): Response
    {
        return $this->ok(MemberLogic::candidates('role', (int)$request->input('id', 0), $request->get()));
    }

    /** 加入成员：**增量**（已存在的跳过），不会清掉这些人原有的其它角色 */
    #[Permission(slug: 'cccms:role:member_add', title: '添加角色成员')]
    #[Restrict(methods: ['POST'], fields: ['id', 'ids'])]
    public function addUsers(Request $request): Response
    {
        $result = MemberLogic::attach('role', (int)$request->input('id', 0), (array)$request->post('ids', []), $request->user);

        return $this->ok($result, I18n::t('common.member_added', ['count' => $result['affected']]));
    }

    /** 移出成员：只删角色关联，用户本身不动 */
    #[Permission(slug: 'cccms:role:member_remove', title: '移除角色成员')]
    #[Restrict(methods: ['POST'], fields: ['id', 'ids'])]
    public function removeUsers(Request $request): Response
    {
        $result = MemberLogic::detach('role', (int)$request->input('id', 0), (array)$request->post('ids', []), $request->user);

        return $this->ok($result, I18n::t('common.member_removed', ['count' => $result['affected']]));
    }

    /*
     * 业务资源授权（角色 → 具体账户 / 链接 / 企业）。
     *
     * 与「节点授权」「数据档位」是三条独立链路，最终取交集：
     * 没勾节点进不了页面，档位限制按人/部门的行范围，这里限制「具体哪几条业务数据」。
     */

    /**
     * 某角色在指定资源类型下的授权清单 + 该类型的候选资源（同时下发类型字典）。
     *
     * - `resource_type` 为空：只下发类型字典。前端打开弹窗先拿字典，再从第一项开始查，
     *   不需要在前端硬编码任何业务类型；
     * - `keyword`：候选的远程搜索词（只影响 `options`，不影响已保存的 `ids`）；
     * - `remote=false`：该类型没登记 provider（插件没提供候选），前端退回手输 ID。
     *
     * 类型、候选都由插件决定（`db/role_resource.php`），这里只做校验与转发。
     */
    #[Permission(slug: 'cccms:role:resource', title: '角色资源授权')]
    public function resourceIndex(Request $request): Response
    {
        $roleId = (int)$request->input('id', 0);
        $type   = trim((string)$request->input('resource_type', ''));
        if ($type !== '') {
            RoleResourceGrant::assertType($type);
        }
        self::assertRoleVisible($roleId);

        $options = $type === '' ? null : RoleResourceRegistry::options(
            $type,
            trim((string)$request->input('keyword', '')),
            min(50, max(1, (int)$request->input('limit', 30)))
        );

        return $this->ok([
            'types'   => RoleResourceGrant::types(),
            'ids'     => $type === ''
                ? []
                : RoleResourceGrant::listForRole($roleId, $type),
            'options' => $options ?? [],
            'remote'  => $options !== null,
        ]);
    }

    /** 整体替换某角色在指定类型下的授权（空数组 = 清空 = 恢复「不收窄」） */
    #[Permission(slug: 'cccms:role:resource_save', title: '保存角色资源授权')]
    #[Restrict(methods: ['POST'], fields: ['id', 'resource_type', 'ids'])]
    public function resourceSave(Request $request): Response
    {
        $roleId = (int)$request->input('id', 0);
        $type   = trim((string)$request->input('resource_type', ''));
        RoleResourceGrant::assertType($type);
        self::assertRoleVisible($roleId);

        // 授权变更等价于一次「改别人能看到什么」，同样要过授权力上限：
        // 有 resource_save 节点的人不能给权限比自己高的角色改写授权范围
        GrantGuard::assertRoleOperable($request->user, $roleId);

        // 变更前的白名单要在替换之前取：流水靠它算「授予了哪几条 / 收回了哪几条」
        $before = RoleResourceGrant::listForRole($roleId, $type);
        $ids    = array_map('strval', (array)$request->post('ids', []));

        RoleResourceGrant::replaceForRole($roleId, $type, $ids);

        // 业务资源授权同样是授权变更，必须进流水：它是「这个人具体能操作哪几个账户」的唯一凭据
        RoleGrantRecorder::resourceReplaced(
            $roleId,
            (string)Role::newScopedQuery()->where('id', $roleId)->value('name'),
            $type,
            self::resourceTypeLabel($type),
            $before,
            $ids,
            $request->user
        );

        return $this->ok(null, I18n::t('common.updated'));
    }

    /** 资源类型标签（流水快照用；找不到就退回 type 本身，不留空白） */
    private static function resourceTypeLabel(string $type): string
    {
        foreach (RoleResourceGrant::types() as $item) {
            if (($item['value'] ?? '') === $type) {
                return (string)($item['label'] ?? $type);
            }
        }

        return $type;
    }

    /**
     * 角色必须存在且属于当前生效租户：否则可以借 `id` 给别的租户的角色写授权行
     * （`sys_role_resource` 的唯一键含 tenant_id，写错租户的行虽然不生效，但会误导管理员）。
     */
    private static function assertRoleVisible(int $roleId): void
    {
        if ($roleId <= 0 || !Role::newScopedQuery()->where('id', $roleId)->value('id')) {
            throw new ApiException(I18n::t('role.role_not_found'), ErrorCode::PARAM_INVALID);
        }
    }
}
