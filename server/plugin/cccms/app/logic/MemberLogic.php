<?php

declare(strict_types=1);

namespace plugin\cccms\app\logic;

use plugin\cccms\support\ErrorCode;
use plugin\cccms\app\model\Dept;
use plugin\cccms\app\model\Role;
use plugin\cccms\app\model\User;
use plugin\cccms\app\model\UserDept;
use plugin\cccms\app\model\UserRole;
use plugin\cccms\support\ApiException;
use plugin\cccms\support\FilterInput;
use plugin\cccms\support\GrantGuard;
use plugin\cccms\support\I18n;
use plugin\cccms\support\PageQuery;
use plugin\cccms\support\Tree;
use plugin\cccms\support\UserContext;

/**
 * 角色 / 部门「成员」关系维护。
 *
 * 为什么单独一个类：两者的行为完全对称（同一张用户表，只差关联表与目标列），
 * 复制两份等于以后每次改校验都要改两处。
 *
 * 为什么不复用 `UserLogic::batchAssign`：那个是**整体替换**（先把该用户的全部角色
 * `DELETE` 掉再写入传入的角色），从角色页「加一个人」调用它，会静默干掉这个人原有的
 * 其它角色。成员管理要的是增量语义，所以这里只做「加一条 / 删一条」。
 *
 * 数据范围：成员列表与增删都走 `User::newScopedQuery()`，越权的用户直接跳过并在
 * 响应里回传 `skipped`，与用户页的批量操作口径一致。
 */
final class MemberLogic
{
    /**
     * 关系定义表：`kind` 是前端/路由用的短名。
     *
     * `column` 是关联表里指向目标（角色 / 部门）的列名，`pivot` 是关联表模型。
     */
    private const KINDS = [
        'role' => ['model' => Role::class, 'pivot' => UserRole::class, 'column' => 'role_id'],
        'dept' => ['model' => Dept::class, 'pivot' => UserDept::class, 'column' => 'dept_id'],
    ];

    /** 成员列表对外字段：不含密码，也不带登录 IP 这类审计列 */
    private const SAFE_FIELDS = 'id,username,nickname,avatar,email,phone,status,create_time';

    /**
     * 目标下的成员（分页）。
     *
     * 关联表不参与数据权限（它本身就是范围计算的输入），所以先取全量 `user_id`，
     * 再用 `User` 的全局作用域过滤 —— 反过来先分页再过滤会算错总数。
     *
     * @param array<string, mixed> $params
     * @return array{list: list<array<string, mixed>>, total: int}
     */
    public static function paginate(string $kind, int $targetId, array $params): array
    {
        $conf = self::conf($kind);
        self::assertTarget($kind, $targetId);

        $userIds = array_map('intval', $conf['pivot']::where($conf['column'], $targetId)->column('user_id'));
        if ($userIds === []) {
            return ['total' => 0, 'list' => []];
        }

        $query = User::newScopedQuery()->whereIn('id', $userIds);
        $keyword = trim((string)($params['keyword'] ?? ''));
        if ($keyword !== '') {
            $like = '%' . $keyword . '%';
            $query->where(static function ($q) use ($like): void {
                $q->where('username', 'like', $like)->whereOr('nickname', 'like', $like);
            });
        }
        // 新加入的排在前面：管理员加完人立刻能看到结果，而不是翻到最后一页
        $query->order('id', 'desc');

        return PageQuery::paginate($query->field(self::SAFE_FIELDS), $params);
    }

    /**
     * 候选成员（人员选择弹窗的远程搜索）：**排除**已在目标下的人。
     *
     * 不复用 `/user` 列表：那条路由挂的是用户菜单权限，只给角色 / 部门管理权限的账号
     * 会在搜索阶段就被 403，等于成员功能对他不可用。这里用成员接口自己的权限位。
     *
     * 传 `ids` 时按 id 精确回显（弹窗标签用），此时忽略关键字。
     *
     * @param array<string, mixed> $params
     * @return array<int,array<string,mixed>>
     */
    public static function candidates(string $kind, int $targetId, array $params): array
    {
        $conf = self::conf($kind);
        self::assertTarget($kind, $targetId);

        $query = User::newScopedQuery();

        // 逗号串与数组都接受；空值返回 []（不像 batchIds 那样抛错）
        $ids = array_values(array_filter(FilterInput::ints($params['ids'] ?? null), static fn (int $id): bool => $id > 0));
        if ($ids !== []) {
            return $query->whereIn('id', $ids)->field(self::SAFE_FIELDS)->select()->toArray();
        }

        $memberIds = array_map('intval', $conf['pivot']::where($conf['column'], $targetId)->column('user_id'));
        if ($memberIds !== []) {
            $query->whereNotIn('id', $memberIds);
        }

        $keyword = trim((string)($params['keyword'] ?? ''));
        if ($keyword !== '') {
            $like = '%' . $keyword . '%';
            $query->where(static function ($q) use ($like): void {
                $q->where('username', 'like', $like)->whereOr('nickname', 'like', $like);
            });
        }

        return $query->field(self::SAFE_FIELDS)->order('id', 'desc')->limit(20)->select()->toArray();
    }

    /**
     * 批量加入成员（增量，已存在的跳过）。
     *
     * 当 `kind = role` 时这是**另一条分配角色的路径**：从角色页「加一个人」等价于
     * 给用户分配该角色，因此必须和 `UserLogic::batchAssign` 走同一套授权力上限
     * （`GrantGuard::assertRoleAssignable`），否则 `cccms:role:member_add` 就成了
     * 「把自己加进超管角色」的后门。
     *
     * @param  int[] $ids
     * @return array{affected:int,skipped:int[]}
     */
    public static function attach(string $kind, int $targetId, array $ids, UserContext $operator): array
    {
        $conf = self::conf($kind);
        self::assertTarget($kind, $targetId);
        if ($kind === 'role') {
            GrantGuard::assertRoleAssignable($operator, [$targetId]);
        }

        // 空选择由 batchIds 直接抛 422，这里不需要再兜底
        $ids = Tree::batchIds($ids);

        $visible = self::scopedUserIds($ids);
        $skipped = array_values(array_diff($ids, $visible));
        if ($visible === []) {
            return ['affected' => 0, 'skipped' => $skipped];
        }

        // 关联表没有唯一键兜底（历史数据里可能有重复行），插入前自己算差集
        $exists = array_map(
            'intval',
            $conf['pivot']::where($conf['column'], $targetId)->whereIn('user_id', $visible)->column('user_id'),
        );
        $add = array_values(array_diff($visible, $exists));
        if ($add === []) {
            return ['affected' => 0, 'skipped' => $skipped];
        }

        $rows = [];
        foreach ($add as $userId) {
            $rows[] = ['user_id' => $userId, $conf['column'] => $targetId];
        }
        $conf['pivot']::insertAll($rows);

        return ['affected' => count($rows), 'skipped' => $skipped];
    }

    /**
     * 批量移出成员（只删关联，不动用户本身）。
     *
     * @param  int[] $ids
     * @return array{affected:int,skipped:int[]}
     */
    public static function detach(string $kind, int $targetId, array $ids, UserContext $operator): array
    {
        $conf = self::conf($kind);
        self::assertTarget($kind, $targetId);
        self::assertRemovable($kind, $targetId);
        if ($kind === 'role') {
            // 移出也是一次「改别人权限」的动作，非超管不能动权限比自己高的角色
            GrantGuard::assertRoleOperable($operator, $targetId);
        }

        // 空选择由 batchIds 直接抛 422，这里不需要再兜底
        $ids = Tree::batchIds($ids);

        $visible = self::scopedUserIds($ids);
        $skipped = array_values(array_diff($ids, $visible));
        if ($visible === []) {
            return ['affected' => 0, 'skipped' => $skipped];
        }

        $affected = (int)$conf['pivot']::where($conf['column'], $targetId)->whereIn('user_id', $visible)->delete();

        return ['affected' => $affected, 'skipped' => $skipped];
    }

    /** @return array{model:class-string,pivot:class-string,column:string} */
    private static function conf(string $kind): array
    {
        if (!isset(self::KINDS[$kind])) {
            // 只有本类的调用方会传 kind，走到这里说明代码写错了，不是用户输入问题
            throw new ApiException('Unknown member kind: ' . $kind, ErrorCode::INTERNAL_ERROR);
        }

        return self::KINDS[$kind];
    }

    /**
     * 目标必须存在且在数据范围内：越权 403、不存在 404。
     *
     * 与 `DeptLogic::assertInScope` 同一套口径，只是目标类型参数化了。
     */
    private static function assertTarget(string $kind, int $targetId): void
    {
        if ($targetId <= 0) {
            throw new ApiException(I18n::t('common.select_required'), ErrorCode::PARAM_INVALID);
        }

        $model = self::conf($kind)['model'];
        if ($model::newScopedQuery()->where('id', $targetId)->count() > 0) {
            return;
        }

        if ($model::withoutGlobalScope()->where('id', $targetId)->find()) {
            throw new ApiException(I18n::t($kind . '.no_permission'), ErrorCode::NO_PERMISSION);
        }

        throw new ApiException(I18n::t($kind . '.not_found'), ErrorCode::NOT_FOUND);
    }

    /**
     * 超管角色的成员不允许移出。
     *
     * 理由：超管是「唯一能改别人权限」的那一层，把它的人清空等于把系统锁死，
     * 而这个动作在界面上只是一次普通的「移出」。要调整请走用户页改角色。
     */
    private static function assertRemovable(string $kind, int $targetId): void
    {
        if ($kind !== 'role') {
            return;
        }

        if (Role::withoutGlobalScope()->where('id', $targetId)->where('code', 'super_admin')->count() > 0) {
            throw new ApiException(I18n::t('role.super_member_locked'), ErrorCode::PARAM_INVALID);
        }
    }

    /**
     * 当前数据范围内实际可操作的用户 id（越权 / 已进回收站的都会落选）。
     *
     * @param  int[] $ids
     * @return int[]
     */
    private static function scopedUserIds(array $ids): array
    {
        return array_map('intval', User::newScopedQuery()->whereIn('id', $ids)->column('id'));
    }
}
