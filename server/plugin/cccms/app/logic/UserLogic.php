<?php

declare(strict_types=1);

namespace plugin\cccms\app\logic;

use plugin\cccms\support\ErrorCode;
use plugin\cccms\app\model\Dept;
use plugin\cccms\app\model\Post;
use plugin\cccms\app\model\Role;
use plugin\cccms\app\model\User;
use plugin\cccms\app\model\UserDept;
use plugin\cccms\app\model\UserPost;
use plugin\cccms\app\model\UserRole;
use plugin\cccms\support\ApiException;
use plugin\cccms\support\FilterInput;
use plugin\cccms\support\GrantGuard;
use plugin\cccms\support\I18n;
use plugin\cccms\support\PageQuery;
use plugin\cccms\support\PasswordPolicy;
use plugin\cccms\support\PermissionHint;
use plugin\cccms\support\RelationSync;
use plugin\cccms\support\SoftDelete;
use plugin\cccms\support\SortInput;
use plugin\cccms\support\Tree;
use plugin\cccms\support\UniqueGuard;
use plugin\cccms\support\UserContext;
use think\facade\Db;
use Throwable;

/**
 * 用户管理逻辑。
 *
 * 数据权限分两层：
 *   - **读取范围由模型层承担**：「仅本人」= id、「本部门」走 sys_user_dept →
 *     `BaseModel::scopeDataScope()`；出参字段规则（hidden / mask / encrypt）→ `BaseModel::toArray()`；
 *     入参字段剔除（不可见 / 不可改）→ `ScopedQuery` 在写库前统一处理。
 *   - **写侧的越权判定在此显式完成**：`scopedIds()` / `protectedIds()` / `assertInScope()`
 *     是模型作用域表达不了的语义 —— 「哪些 id 真的落在范围内」「超管与自己不允许被批量禁用 / 删除」。
 *     这类判定必须显式写出来，不能依赖「作用域会兜住」。
 *
 * 需要看到**全量**数据的地方（存在性判断）显式用 `User::withoutGlobalScope()`
 * —— 它保留租户边界、只跳出数据权限；而 `username` 是**全局唯一索引**，
 * 这类唯一性校验必须用 `User::withoutAllScopes()`（见 `UniqueGuard`）连租户一起绕过。
 */
final class UserLogic
{
    use UserGuardTrait;
    use UserAssignmentTrait;

    /** 对外安全字段（不含 password）。 */
    private const SAFE_FIELDS = 'id,username,nickname,avatar,email,phone,status,remark,login_time,login_ip,create_time,update_time';

    /** 列头可排序列：前端 prop => 真实列名（未登记的列回落默认排序） */
    private const SORTABLE = [
        // 只开放「最近登录」：用户名/昵称/手机号这类标识列排序没有实际意义
        'login_time' => 'login_time',
    ];

    /**
     * 可写字段白名单（防 Mass Assignment）。
     *
     * 前三行是 `sys_user` 的可写列；`role_ids` / `dept_ids` / `post_ids` 不是表列，
     * 是前端提交的**关联数组**，由 `pull()` 摘出来交给 `assign()` 系列处理。
     * 刻意不含 `id` / `tenant_id` / `login_time` / `login_ip` / `create_time` / `delete_time`：
     * 它们要么由系统维护，要么会破坏数据归属与审计。
     */
    private const FIELDS = [
        'username', 'password', 'nickname', 'avatar', 'email', 'phone', 'status', 'remark',
        'role_ids', 'dept_ids', 'post_ids',
    ];

    /**
     * @param array<string, mixed> $params
     * @return array{list: list<array<string, mixed>>, total: int}
     */
    public static function paginate(array $params): array
    {
        // trashed=1 → 回收站视图（只看已删除），与正常列表共用同一套列。
        // 软删除过滤与行级数据范围都由模型层提供，这里只切换数据源。
        $query = !empty($params['trashed']) ? User::onlyTrashed() : User::newScopedQuery();
        if (!empty($params['username'])) {
            $query->where('username', 'like', '%' . $params['username'] . '%');
        }
        if (!empty($params['nickname'])) {
            $query->where('nickname', 'like', '%' . $params['nickname'] . '%');
        }
        // 列头筛选支持多选，值形如 `1,0`
        $statuses = FilterInput::ints($params['status'] ?? null);
        if ($statuses !== []) {
            $query->whereIn('status', $statuses);
        }
        // 最后登录时间范围（列头时间筛选，值已归一化为 Y-m-d H:i:s）
        [$start, $end] = FilterInput::range($params['start'] ?? null, $params['end'] ?? null);
        if ($start !== '') {
            $query->where('login_time', '>=', $start);
        }
        if ($end !== '') {
            $query->where('login_time', '<=', $end);
        }

        SortInput::apply($query, $params, self::SORTABLE);

        // 分页走唯一入口（总数 + 页大小上限都在里面）；字段级规则（hidden / mask / encrypt）
        // 由 User::toArray() 统一处理
        return PageQuery::paginate($query->field(self::SAFE_FIELDS), $params);
    }

    /** @return array<string, mixed> */
    public static function read(int $id): array
    {
        // 数据权限已由模型作用域生效：越权时这里直接查不到
        $user = User::newScopedQuery()->where('id', $id)->field(self::SAFE_FIELDS)->find();
        if (!$user) {
            // 区分「真不存在」（404）与「存在但越权」（403）
            self::assertExists($id);
            throw new ApiException(I18n::t('user.no_permission_view'), ErrorCode::NO_PERMISSION);
        }

        // toArray() 里已统一应用字段级规则（hidden 不下发 / mask 掩码 / encrypt 密文），
        // 掩码值被表单回写的问题由 ScopedQuery 在写入侧剔除兜住
        $row = $user->toArray();

        $row['role_ids'] = array_map('intval', UserRole::where('user_id', $id)->column('role_id'));
        $row['dept_ids'] = array_map('intval', UserDept::where('user_id', $id)->column('dept_id'));
        $row['post_ids'] = array_map('intval', UserPost::where('user_id', $id)->column('post_id'));

        return $row;
    }

    /**
     * 权限来源剖析：回答「这个人为什么有这条权限」。
     *
     * 有效权限是**并集**：直接角色 + 沿父角色上溯的继承链（限深 5 层，与
     * `AuthService::effectiveRoleIds()` 同口径），再取这些角色在授权表里的节点。
     *
     * 刻意不复用 `AuthService::permissions()`：它只吐合并后的 slug 集合，
     * 而「这条 slug 是哪个角色给的」正是本方法要回答的，丢了来源就没意义了。
     *
     * @return array<string, mixed>
     */
    public static function permissionProfile(int $id): array
    {
        // 与 read() 同一道门槛：数据权限由模型作用域生效，越权直接查不到
        $user = User::newScopedQuery()->where('id', $id)->field('id,username,nickname')->find();
        if (!$user) {
            self::assertExists($id);
            throw new ApiException(I18n::t('user.no_permission_view'), ErrorCode::NO_PERMISSION);
        }

        // 角色表一次取全：父链解析、名称、只读标记都用它，避免 N+1
        $roles = [];
        $roleQuery = SoftDelete::apply(Db::name('role'))->field('id,name,code,parent_id,is_readonly,data_scope');
        foreach ($roleQuery->select()->toArray() as $row) {
            $roles[(int)$row['id']] = $row;
        }

        // 直接角色 + 祖先。与登录链路同口径：限深 5 层，同时防环
        $effective = [];
        $directIds = array_values(array_unique(array_map('intval', UserRole::where('user_id', $id)->column('role_id'))));
        foreach ($directIds as $roleId) {
            if (!isset($roles[$roleId])) {
                continue;
            }

            $effective[$roleId] ??= ['source' => 'direct', 'via' => 0, 'depth' => 0];

            $current = $roleId;
            $depth   = 0;
            while ($depth++ < 5) {
                $parent = (int)($roles[$current]['parent_id'] ?? 0);
                if ($parent <= 0 || !isset($roles[$parent])) {
                    break;
                }

                // 同一祖先被多个直接角色共享时，只记第一次到达它的路径（最近的那条）
                $effective[$parent] ??= ['source' => 'inherited', 'via' => $roleId, 'depth' => $depth];
                $current = $parent;
            }
        }

        // 每个角色的**自身**节点（不含它继承来的）—— 来源的原子单位
        $own = [];
        if ($effective !== []) {
            $rows = Db::name('role_node')
                ->whereIn('role_id', array_keys($effective))
                ->field('role_id,node')
                ->select()
                ->toArray();
            foreach ($rows as $row) {
                $own[(int)$row['role_id']][] = (string)$row['node'];
            }
        }

        // 标题字典同时充当「这个节点还算不算数」的判据：已进回收站的节点不在里面
        $titles  = MenuLogic::titleMap();
        $nodeMap = [];
        foreach ($effective as $roleId => $meta) {
            foreach (array_unique($own[$roleId] ?? []) as $node) {
                if (!isset($titles[$node])) {
                    continue;
                }

                $nodeMap[$node][] = [
                    'role_id'   => $roleId,
                    'role_name' => (string)($roles[$roleId]['name'] ?? ''),
                    'source'    => $meta['source'],
                    'via'       => $meta['via'] > 0 ? (string)($roles[$meta['via']]['name'] ?? '') : '',
                ];
            }
        }

        $nodes = [];
        foreach ($nodeMap as $node => $providers) {
            $pos       = strrpos($node, ':');
            $menu      = $pos === false ? '' : substr($node, 0, $pos);
            $menuTitle = $pos === false ? '' : ($titles[$menu] ?? $menu);

            $nodes[] = [
                'node'       => $node,
                'title'      => $titles[$node],
                'menu'       => $menu,
                'menu_title' => $menuTitle,
                'providers'  => $providers,
                // 高危节点的「勾了会怎样」，与授权树同源；无登记为空串
                'hint'       => PermissionHint::of($node),
            ];
        }
        usort($nodes, static fn (array $a, array $b): int => strcmp((string)$a['node'], (string)$b['node']));

        $roleList = [];
        foreach ($effective as $roleId => $meta) {
            $roleList[] = [
                'id'          => $roleId,
                'name'        => (string)($roles[$roleId]['name'] ?? ''),
                'code'        => (string)($roles[$roleId]['code'] ?? ''),
                'source'      => $meta['source'],
                'depth'       => $meta['depth'],
                'via'         => $meta['via'] > 0 ? (string)($roles[$meta['via']]['name'] ?? '') : '',
                'is_readonly' => (int)($roles[$roleId]['is_readonly'] ?? 0),
                'data_scope'  => (int)($roles[$roleId]['data_scope'] ?? 0),
                'node_count'  => count(array_unique($own[$roleId] ?? [])),
            ];
        }
        usort($roleList, static function (array $a, array $b): int {
            if ($a['source'] !== $b['source']) {
                return $a['source'] === 'direct' ? -1 : 1;
            }

            return (int)$a['depth'] <=> (int)$b['depth'];
        });

        return [
            'user' => [
                'id'       => (int)$user->id,
                'username' => (string)($user->username ?? ''),
                'nickname' => (string)($user->nickname ?? ''),
            ],
            'roles' => $roleList,
            'total' => count($nodes),
            'nodes' => $nodes,
        ];
    }

    /** @param array<string, mixed> $data */
    public static function create(array $data, UserContext $operator): int
    {
        $data = FilterInput::only($data, self::FIELDS);

        self::assertUniqueUsername((string)($data['username'] ?? ''), 0);
        if (empty($data['password'])) {
            throw new ApiException(I18n::t('user.password_required'), ErrorCode::PARAM_INVALID);
        }
        self::assertPassword((string)$data['password'], ['username' => (string)($data['username'] ?? '')]);
        $data['password'] = password_hash((string)$data['password'], PASSWORD_BCRYPT);

        // 字段级规则的入参剔除由 ScopedQuery 在写库前统一完成（见 app/model/ScopedQuery.php）

        $roleIds = self::pull($data, 'role_ids') ?? [];
        $deptIds = self::pull($data, 'dept_ids') ?? [];
        $postIds = self::pull($data, 'post_ids') ?? [];

        // 主表与三张关系表必须同成败，否则会留下「用户存在但没有任何角色」的半截数据
        $id = Db::transaction(static function () use ($data, $roleIds, $deptIds, $postIds, $operator): int {
            // 新增还没有「归属」，插入语句不需要数据权限条件
            $id = (int)User::withoutGlobalScope()->insertGetId($data);
            self::assign($id, $roleIds, $deptIds, $postIds, $operator);

            return $id;
        });

        // 权限缓存由模型/查询层自动失效（User 与 UserRole 都声明了 invalidatesRbac）
        return $id;
    }

    /** @param array<string, mixed> $data */
    public static function update(int $id, array $data, UserContext $operator): void
    {
        $data = FilterInput::only($data, self::FIELDS);

        self::assertExists($id);
        self::assertInScope($id);
        // 超管账号的角色 / 密码 / 状态只能由超管改：否则数据范围内的管理员把超管的
        // 角色改成普通角色、或改密码后登录，等价于提权（delete 早就挡住了，这里原先漏了）
        self::assertSuperTargetAllowed($id, $operator);
        if (!empty($data['username'])) {
            self::assertUniqueUsername((string)$data['username'], $id);
        }
        if (!empty($data['password'])) {
            // 编辑用户同样会改密码，必须过同一套策略，否则这里就是绕过策略的缺口
            self::assertPassword((string)$data['password'], self::identityOf($id, $data));
            $data['password'] = password_hash((string)$data['password'], PASSWORD_BCRYPT);
            // 由他人代为设置的密码必须首登改掉：管理员知道这个口令，
            // 不改就等于"账号有两个主人"
            $data['must_change_password'] = 1;
        } else {
            unset($data['password']);
        }

        $roleIds = self::pull($data, 'role_ids');
        $deptIds = self::pull($data, 'dept_ids');
        $postIds = self::pull($data, 'post_ids');

        Db::transaction(static function () use ($data, $id, $roleIds, $deptIds, $postIds, $operator): void {
            // 0 行会被 ScopedQuery 判为"没写中"并抛 409（值未变化时不抛），见 ScopedQuery::update()
            if ($data !== []) {
                User::newScopedQuery()->where('id', $id)->update($data);
            }

            // 只有显式提供了关联数组时才重设（未提供 = 保持原样，导入「留空不改动」依赖此语义）；
            // 提供了空数组 = 清空对应关联（表单编辑的默认行为）。
            if ($roleIds !== null) {
                self::assignRoles($id, $roleIds, $operator);
            }
            if ($deptIds !== null) {
                self::assignDepts($id, $deptIds);
            }
            if ($postIds !== null) {
                self::assignPosts($id, $postIds);
            }
        });
    }

    public static function delete(int $id, UserContext $operator): void
    {
        if ($id === $operator->id) {
            throw new ApiException(I18n::t('user.cannot_delete_self'), ErrorCode::PARAM_INVALID);
        }
        self::assertExists($id);
        self::assertInScope($id);

        if (self::isSuperUser($id)) {
            throw new ApiException(I18n::t('user.cannot_delete_super'), ErrorCode::PARAM_INVALID);
        }

        // 软删除：进回收站；关联表刻意保留，恢复后角色/部门/岗位原样回来。
        // destroy() 由 SoftDelete trait 提供，作用域仍然生效（越权 id 匹配不到行）
        User::destroy($id);
    }

    public static function resetPassword(int $id, string $password, UserContext $operator): void
    {
        // 越权判定要在密码策略之前：否则拿别人的 id 试探时，先返回 422 密码提示，
        // 等于把「这个 id 存在」暴露给了无权限的调用方
        self::assertExists($id);
        self::assertInScope($id);
        self::assertSuperTargetAllowed($id, $operator);

        self::assertPassword($password, self::identityOf($id));

        // 与 update() 同一口径：没写中会抛 409，不会假装成功。
        // 重置后置 `must_change_password = 1`：这个新口令是管理员设的（他知道内容），
        // 只有对方自己改过，才回到"只有本人知道"的状态。
        User::newScopedQuery()
            ->where('id', $id)
            ->update([
                'password'             => password_hash($password, PASSWORD_BCRYPT),
                'must_change_password' => 1,
            ]);
    }

    /**
     * 一键回收：清空某个人的**全部直接角色**（部门 / 岗位保留）。
     *
     * 离职、调岗时以前只能逐个解绑，漏一个就留一条后门。这里一次收干净，
     * 并把每个被收回的角色写进授权流水，事后答得出「这个人是什么时候、被谁移出的」。
     *
     * 保护线与删除同口径：
     *   - 不能对自己操作（会把自己锁在门外，而且没人能再改回来）
     *   - 超管账号不给路径（`isSuperUser`）
     *   - 仍然过数据范围（`assertInScope`）
     *
     * 权限缓存由 `UserRole::$invalidatesRbac` 在删除时失效，对方下一次请求即失去权限，
     * 不需要额外踢会话。
     *
     * @return array{revoked:int, roles:list<string>}
     */
    public static function revokeRoles(int $id, UserContext $operator): array
    {
        if ($id === $operator->id) {
            throw new ApiException(I18n::t('user.cannot_revoke_self'), ErrorCode::PARAM_INVALID);
        }
        self::assertExists($id);
        self::assertInScope($id);
        if (self::isSuperUser($id)) {
            throw new ApiException(I18n::t('user.cannot_revoke_super'), ErrorCode::PARAM_INVALID);
        }

        $roleIds = array_map('intval', UserRole::where('user_id', $id)->column('role_id'));
        if ($roleIds === []) {
            return ['revoked' => 0, 'roles' => []];
        }

        // 只取有效角色的名字写流水：回收站里的角色本来就不授予任何权限，
        // 给它记一条「成员被移出」只会让流水更难读
        $roles = Role::withoutGlobalScope()
            ->whereIn('id', $roleIds)
            ->field('id,name')
            ->select()
            ->toArray();

        $userName = (string)(User::withoutGlobalScope()->where('id', $id)->value('username') ?? '');

        Db::transaction(static function () use ($id, $roles, $userName, $operator): void {
            self::syncRoles($id, []);
            foreach ($roles as $role) {
                RoleGrantRecorder::memberRevoked(
                    (int)$role['id'],
                    (string)$role['name'],
                    $id,
                    $userName,
                    $operator
                );
            }
        });

        return [
            'revoked' => count($roleIds),
            'roles'   => array_map(static fn (array $role): string => (string)$role['name'], $roles),
        ];
    }

    // ---- 批量操作 ----
    // 统一语义：**只作用于当前数据范围内的行**，范围外的 id 被跳过并回报，
    // 不抛异常整批失败 —— 管理员选了 10 条，其中 1 条越权，另 9 条仍应生效。

    /**
     * 批量启用 / 禁用。
     *
     * 禁用会让对方**下一次请求**即 401（`AuthService::buildContext()` 每请求实时查状态），
     * 无需额外拉黑令牌。
     *
     * @param array<int, int> $ids
     * @return array{affected:int,skipped:int[]}
     */
    public static function batchStatus(array $ids, int $status, UserContext $operator): array
    {
        $ids = Tree::batchIds($ids);
        $inScope = self::scopedIds($ids);

        // 自己与超管账号不参与批量禁用：与单条删除同一套保护，避免误操作把自己锁在门外
        if ($status !== 1) {
            $inScope = array_values(array_diff($inScope, self::protectedIds($inScope, $operator)));
        }

        $affected = $inScope === [] ? 0 : User::newScopedQuery()->whereIn('id', $inScope)->update(['status' => $status]);

        return ['affected' => $affected, 'skipped' => array_values(array_diff($ids, $inScope))];
    }

    /**
     * 批量删除（软删）。
     *
     * @param array<int, int> $ids
     * @return array{affected:int,skipped:int[]}
     */
    public static function batchDelete(array $ids, UserContext $operator): array
    {
        $ids = Tree::batchIds($ids);
        $inScope = array_values(array_diff(self::scopedIds($ids), self::protectedIds($ids, $operator)));
        $skipped = array_values(array_diff($ids, $inScope));

        if ($inScope === []) {
            return ['affected' => 0, 'skipped' => $skipped];
        }

        // 作用域仍然生效（越权 id 匹配不到行）；关联表刻意保留，恢复后角色/部门/岗位原样回来。
        // destroy() 只返回「是否执行成功」，`affected` 按实际提交的 id 数计（返回值声明为 int）
        $affected = User::destroy($inScope) ? count($inScope) : 0;

        return ['affected' => $affected, 'skipped' => $skipped];
    }

    /**
     * 批量分配角色 / 部门 / 岗位。
     *
     * 语义是**整体替换**（与单条编辑表单一致）：传了哪个键就重设哪个关联，未传的保持原样。
     * 传空数组 = 清空该关联。
     *
     * @param array<string, mixed> $data
     * @param array<int, int> $ids
     * @return array{affected:int,skipped:int[]}
     */
    public static function batchAssign(array $ids, array $data, UserContext $operator): array
    {
        $ids = Tree::batchIds($ids);
        $inScope = self::scopedIds($ids);
        $skipped = array_values(array_diff($ids, $inScope));

        if ($inScope === []) {
            return ['affected' => 0, 'skipped' => $skipped];
        }

        $roleIds = self::pull($data, 'role_ids');
        $deptIds = self::pull($data, 'dept_ids');
        $postIds = self::pull($data, 'post_ids');
        if ($roleIds === null && $deptIds === null && $postIds === null) {
            throw new ApiException(I18n::t('user.assign_target_required'), ErrorCode::PARAM_INVALID);
        }

        // 归属校验只做一次：三个维度的输入对整批用户完全相同，循环内重复校验是 N+1
        if ($roleIds !== null) {
            self::assertOwnedInTenant(Role::class, $roleIds, 'user.label_role');
            // 授权力上限：批量分配是「一次把所有角色加给一批人」，比单条编辑更该拦
            GrantGuard::assertRoleAssignable($operator, $roleIds);
        }
        if ($deptIds !== null) {
            self::assertOwnedInTenant(Dept::class, $deptIds, 'user.label_dept');
        }
        if ($postIds !== null) {
            self::assertOwnedInTenant(Post::class, $postIds, 'user.label_post');
        }

        // 整批一个事务 + 每个维度一次 DELETE + 一次 insertAll：
        // 逐个用户循环会产生「每人 3 条 DELETE + N 条 INSERT」的量级，且中途失败留下部分生效的中间态
        Db::transaction(static function () use ($inScope, $roleIds, $deptIds, $postIds): void {
            if ($roleIds !== null) {
                self::bulkSyncRoles($inScope, $roleIds);
            }
            if ($deptIds !== null) {
                self::bulkSyncDepts($inScope, $deptIds);
            }
            if ($postIds !== null) {
                self::bulkSyncPosts($inScope, $postIds);
            }
        });

        return ['affected' => count($inScope), 'skipped' => $skipped];
    }

}
