<?php

declare(strict_types=1);

namespace plugin\cccms\app\logic;

use plugin\cccms\support\ErrorCode;
use plugin\cccms\app\model\Role;
use plugin\cccms\app\model\RoleGrantLog;
use plugin\cccms\app\model\RoleNode;
use plugin\cccms\support\ApiException;
use plugin\cccms\support\AuthService;
use plugin\cccms\support\DataScope;
use plugin\cccms\support\FilterInput;
use plugin\cccms\support\GrantGuard;
use plugin\cccms\support\I18n;
use plugin\cccms\support\PageQuery;
use plugin\cccms\support\Tree;
use plugin\cccms\support\UniqueGuard;
use plugin\cccms\support\UserContext;
use think\facade\Db;

/**
 * 角色管理逻辑（含继承与节点授权）。
 *
 * 查询统一走 `Role` / `RoleNode` 模型；角色表当前声明为**不参与**数据权限
 * （组织架构数据，见 `app/model/Role.php`），因此作用域是空操作 ——
 * 但入口统一后，将来若要给角色加隔离，只改模型声明即可生效。
 *
 * 需要看到全量数据的判定（存在性）用 `withoutGlobalScope()`（仍受租户边界约束）；
 * 唯一标识这类**全局索引**校验必须用 `withoutAllScopes()` 完全绕过租户作用域。
 */
final class RoleLogic
{
    /**
     * 可写字段白名单（防 Mass Assignment）。
     *
     * `nodes` 不是表列，是前端勾选的权限节点数组，由 `pullNodes()` 摘出来单独授权。
     * 刻意不含 `id` / `tenant_id` / `create_time` / `delete_time`。
     */
    private const FIELDS = ['name', 'code', 'data_scope', 'data_scope_map', 'is_readonly', 'parent_id', 'sort', 'status', 'remark', 'nodes'];

    /**
     * @param array<string, mixed> $params
     * @return array{list: list<array<string, mixed>>, total: int}
     */
    public static function paginate(array $params): array
    {
        // trashed=1 → 回收站视图（只看已删除）；软删除过滤由模型层承担
        $query = !empty($params['trashed']) ? Role::onlyTrashed() : Role::newScopedQuery();
        if (!empty($params['name'])) {
            $query->where('name', 'like', '%' . $params['name'] . '%');
        }
        // 列头筛选支持多选，值形如 `1,0`
        $statuses = FilterInput::ints($params['status'] ?? null);
        if ($statuses !== []) {
            $query->whereIn('status', $statuses);
        }
        $dataScopes = FilterInput::ints($params['data_scope'] ?? null);
        if ($dataScopes !== []) {
            $query->whereIn('data_scope', $dataScopes);
        }
        // 左侧角色树选中节点后，只列出该角色及其所有下级
        if (!empty($params['node_id'])) {
            $query->whereIn('id', self::subtreeIds((int)$params['node_id']));
        }
        $query->order('sort', 'asc')->order('id', 'asc');

        $result = PageQuery::paginate($query, $params);
        // 出参给对象而不是 JSON 字符串：前端表单直接回填，不必再解析一次
        foreach ($result['list'] as &$row) {
            $row['data_scope_map'] = DataScope::decodeScopeMap($row['data_scope_map'] ?? null);
        }
        unset($row);

        return $result;
    }

    /**
     * 角色自身 + 所有下级角色 id
     *
     * @return array<int, int|string>
     */
    public static function subtreeIds(int $id): array
    {
        return Tree::subtreeIds(Role::withoutGlobalScope()->column('parent_id', 'id'), [$id]);
    }

    /**
     * 角色树（含继承，供选择器）。
     *
     * @return list<array<string, mixed>>
     */
    public static function tree(): array
    {
        $all = Role::withoutGlobalScope()->order('sort', 'asc')->select()->toArray();

        return Tree::buildTree($all, 0);
    }

    /** @return array<string, mixed> */
    public static function read(int $id): array
    {
        $role = self::assertExists($id);
        $nodes = self::nodes($id);
        $role['data_scope_map'] = DataScope::decodeScopeMap($role['data_scope_map'] ?? null);

        return array_merge($role, $nodes);
    }

    /**
     * 新增角色。
     *
     * `$operator` 是**必须**的：节点与档位都要过 `GrantGuard` 的授权力上限，
     * 否则「有 role:save 节点」就等于「有超管」。传 null 不做校验是不允许的写法，
     * 因此这里不放默认值 —— 漏传会在编译期/运行期立刻暴露，而不是静默放开。
     *
     * @param array<string, mixed> $data
     */
    public static function create(array $data, UserContext $operator): int
    {
        $data = FilterInput::only($data, self::FIELDS);

        self::assertUniqueCode((string)($data['code'] ?? ''), 0);

        $nodes = self::pullNodes($data);
        // 先校验再开事务：被拒绝的请求不该占用连接与行锁
        GrantGuard::assertNodes($operator, $nodes);
        // 未传档位时落库默认值 4（仅本人），校验同样按 4 走
        GrantGuard::assertScope($operator, (int)($data['data_scope'] ?? 4));
        // 按模块档位：归一化（非法键 / 非法档位直接拒绝）后逐项过授予上限
        if (array_key_exists('data_scope_map', $data)) {
            $data['data_scope_map'] = self::normalizeScopeMap($data['data_scope_map']);
            GrantGuard::assertScopeMap($operator, DataScope::decodeScopeMap($data['data_scope_map']));
        }

        // 角色与授权节点同成败：只写进一半会出现「角色存在但无任何权限」
        $id = Db::transaction(static function () use ($data, $nodes, $operator): int {
            // 新增还没有归属，插入语句不需要数据权限条件
            $id = (int)Role::withoutGlobalScope()->insertGetId($data);
            self::assignNodes($id, $nodes);

            // 流水与角色同一个事务：新建即授权，不能只留下角色、流水里查不到它是谁配的
            RoleGrantRecorder::created(
                $id,
                (string)($data['name'] ?? ''),
                $nodes,
                (int)($data['data_scope'] ?? 4),
                $operator
            );

            return $id;
        });

        return $id;
    }

    /** @param array<string, mixed> $data */
    public static function update(int $id, array $data, UserContext $operator): void
    {
        $data = FilterInput::only($data, self::FIELDS);

        $role = self::assertExists($id);
        // 授权力上限：改一个比自己权限高的角色（含超管角色）本身就是提权的前置动作——
        // 例如先把对方的节点清空、再把档位改宽，最后把自己塞进去
        GrantGuard::assertRoleOperable($operator, $id);

        if ($role['code'] === 'super_admin') {
            // 超管角色保护：code 不可改
            unset($data['code']);
        }
        if (array_key_exists('is_readonly', $data) && (int)$data['is_readonly'] === 1) {
            self::assertReadOnlyMarkAllowed($id, (string)$role['code'], $operator);
        }
        if (!empty($data['code'])) {
            self::assertUniqueCode((string)$data['code'], $id);
        }
        // 只有显式带了 nodes 才重设节点（不带表示「不动节点」）
        $hasNodes = array_key_exists('nodes', $data);
        $nodes    = self::pullNodes($data);
        // 变更前快照：流水的「授予 / 收回」靠它和新值做差集，必须取在写入之前
        $beforeNodes = $hasNodes ? array_map('strval', RoleNode::where('role_id', $id)->column('node')) : [];

        if ($hasNodes) {
            GrantGuard::assertNodes($operator, $nodes);
        }
        // 档位只在显式修改时校验；未传表示「沿用原值」，原值本就是通过校验才写进去的
        if (array_key_exists('data_scope', $data)) {
            GrantGuard::assertScope($operator, (int)$data['data_scope']);
        }
        // 按模块档位同理：只在显式修改时校验；传空值表示「清空覆盖，回到单档位」
        if (array_key_exists('data_scope_map', $data)) {
            $data['data_scope_map'] = self::normalizeScopeMap($data['data_scope_map']);
            GrantGuard::assertScopeMap($operator, DataScope::decodeScopeMap($data['data_scope_map']));
        }

        // 变更前的按模块档位：null 表示这次没提交该字段（不动），空数组表示原本没有覆盖
        $beforeMap = array_key_exists('data_scope_map', $data)
            ? DataScope::decodeScopeMap($role['data_scope_map'] ?? null)
            : null;

        Db::transaction(static function () use ($data, $id, $hasNodes, $nodes, $role, $beforeNodes, $beforeMap, $operator): void {
            if ($data) {
                Role::where('id', $id)->update($data);
            }
            if ($hasNodes) {
                self::assignNodes($id, $nodes);
            }

            // 流水与变更同事务，并且只记真正变了的部分（未提交的维度传 null）
            RoleGrantRecorder::updated(
                $id,
                (string)($data['name'] ?? $role['name']),
                $operator,
                $hasNodes ? $beforeNodes : null,
                $hasNodes ? array_map('strval', $nodes) : null,
                array_key_exists('data_scope', $data) ? (int)$role['data_scope'] : null,
                array_key_exists('data_scope', $data) ? (int)$data['data_scope'] : null,
                $beforeMap,
                array_key_exists('data_scope_map', $data)
                    ? DataScope::decodeScopeMap($data['data_scope_map'] ?? null)
                    : null
            );
        });
    }

    /**
     * 复制角色（含 `data_scope` 与**自身**节点授权）。
     *
     * 刻意**不复制子角色**：子角色自带 `parent_id` 指向源角色，一并复制会让两棵树纠缠。
     *
     * `data_scope` 必须显式复制：档位不随继承传递（见 `DataScope`），漏复制会让副本
     * 静默落到默认档「仅本人」，权限被无声收窄。
     *
     * 只复制**自身**节点（`sys_role_node` 里属于源角色的行），不含继承来的祖先节点 ——
     * 继承会在副本挂到同一父角色时自然生效，写死进来反而会在源角色调整后失效。
     *
     * @param array<string,mixed> $override 可覆盖 name / code / parent_id / sort / status
     * @param UserContext         $operator 操作者：节点与档位都要过授权力上限
     */
    public static function copy(int $sourceId, array $override, UserContext $operator): int
    {
        $source = self::assertExists($sourceId);

        // 复制 = 原样授予源角色的节点与档位，因此必须过同一套上限：
        // 否则「先复制超管角色、再把它挂到自己身上」就绕过了 assertRoleAssignable
        GrantGuard::assertRoleOperable($operator, $sourceId);
        GrantGuard::assertScope($operator, (int)$source['data_scope']);
        GrantGuard::assertScopeMap($operator, DataScope::decodeScopeMap($source['data_scope_map'] ?? null));

        $parentId = array_key_exists('parent_id', $override)
            ? (int)$override['parent_id']
            : (int)$source['parent_id'];
        self::assertParentValid($parentId);

        $name = trim((string)($override['name'] ?? ''));
        if ($name === '') {
            $name = mb_substr($source['name'] . I18n::t('role.copy_suffix'), 0, 64);
        }

        $code = trim((string)($override['code'] ?? ''));
        if ($code === '') {
            $code = self::suggestCode((string)$source['code']);
        }
        self::assertUniqueCode($code, 0);

        // 源角色的自身节点：复制与流水用的是同一份，避免两处各查一次拿到不同结果
        $sourceNodes = array_map('strval', RoleNode::where('role_id', $sourceId)->column('node'));

        // 角色行与授权节点必须同生共死：只插了角色、节点没写进去的话，
        // 会留下一个**零授权**的角色（还能正常登录后台，但什么都点不开），
        // 排查时很难想到是复制那一步断的
        $id = Db::transaction(static function () use ($source, $sourceId, $sourceNodes, $name, $code, $parentId, $override, $operator): int {
            $id = (int)Role::withoutGlobalScope()->insertGetId([
                'name'       => mb_substr($name, 0, 64),
                'code'       => mb_substr($code, 0, 64),
                'data_scope' => (int)$source['data_scope'],
                // 覆盖配置必须一起复制：漏复制会让副本静默回到单档位（权限被无声改变）
                'data_scope_map' => $source['data_scope_map'] ?? null,
                'parent_id'  => $parentId,
                'sort'       => self::intOr((int)$source['sort'], $override['sort'] ?? null),
                // 「另存为模板」＝ 复制成禁用角色：不影响任何人的权限，待需要时再启用
                'status'     => self::intOr((int)$source['status'], $override['status'] ?? null),
                'remark'     => (string)$source['remark'],
            ]);

            self::assignNodes($id, $sourceNodes);

            // 副本的授权是「一次性从源角色抄来的」，流水里必须能看出这一段来历
            RoleGrantRecorder::copied(
                $id,
                mb_substr($name, 0, 64),
                $sourceId,
                (string)$source['name'],
                $sourceNodes,
                $operator
            );

            return $id;
        });

        return $id;
    }

    /**
     * 归一化「按模块档位」（`sys_role.data_scope_map`）。
     *
     * 接受 JSON 字符串或数组，输出紧凑 JSON；无配置时返回 null（清空覆盖）。
     * 键必须是表名（不含前缀，小写标识符）或以 `*` 结尾的前缀；值必须是 1–5。
     *
     * 这里**严格报错而不是丢弃非法项**：静默丢弃会让管理员以为配上了、
     * 实际没生效，比直接拒绝更难排查。
     */
    private static function normalizeScopeMap(mixed $raw): ?string
    {
        if ($raw === null || $raw === '' || $raw === []) {
            return null;
        }

        $decoded = is_array($raw) ? $raw : json_decode((string)$raw, true);
        if (!is_array($decoded)) {
            throw new ApiException(I18n::t('role.scope_map_invalid'), ErrorCode::PARAM_INVALID);
        }

        $out = [];
        foreach ($decoded as $key => $value) {
            $key = strtolower(trim((string)$key));
            // `*` 只能作为前缀通配出现在末尾；表名部分与数据库标识符同规则
            if (!preg_match('/^[a-z0-9][a-z0-9_]{0,63}\*?$/', $key) || !is_numeric($value)) {
                throw new ApiException(I18n::t('role.scope_map_invalid'), ErrorCode::PARAM_INVALID);
            }
            $scope = (int)$value;
            if (!in_array($scope, DataScope::SCOPES, true)) {
                throw new ApiException(I18n::t('role.scope_map_invalid'), ErrorCode::PARAM_INVALID);
            }
            $out[$key] = $scope;
        }

        return $out === [] ? null : json_encode($out, JSON_UNESCAPED_UNICODE);
    }

    /** 覆盖值为空（null / 空串）时取源角色的值，避免前端漏传把状态改成「禁用」 */
    private static function intOr(int $fallback, mixed $value): int
    {
        return ($value === null || $value === '') ? $fallback : (int)$value;
    }

    /** 由源标识派生一个未被占用的角色标识（`code_copy` / `code_copy2` …） */
    private static function suggestCode(string $sourceCode): string
    {
        $base = mb_substr($sourceCode, 0, 56);
        // 角色标识唯一键是 `(tenant_id, code)`：派生只需要在本租户内不冲突。
        // `withoutGlobalScope()` 保留租户边界、解除数据权限（软删行仍占用唯一键）。
        $taken = Role::withoutGlobalScope()->withTrashed()->column('code');

        for ($i = 1; $i <= 50; $i++) {
            $code = $base . ($i === 1 ? '_copy' : '_copy' . $i);
            if (!in_array($code, $taken, true)) {
                return $code;
            }
        }

        throw new ApiException(I18n::t('role.code_generate_failed'), ErrorCode::PARAM_INVALID);
    }

    /**
     * 校验父角色的合法性：存在且继承深度不超过 5 层。
     *
     * 深度口径与 `AuthService::effectiveRoleIds()` 的向上遍历上限一致：
     * 从父角色走到根节点的**步数**不得超过 5，否则副本的祖先链会被截断。
     *
     * 复制出来的是**新角色**、没有子角色，因此不可能成环；`$depth` 上限同时兜住了
     * 「历史数据里已存在环」的情况，不会死循环。
     */
    private static function assertParentValid(int $parentId): void
    {
        if ($parentId <= 0) {
            return;
        }

        $parents = Role::withoutGlobalScope()->column('parent_id', 'id');
        if (!isset($parents[$parentId])) {
            throw new ApiException(I18n::t('role.parent_not_found'), ErrorCode::PARAM_INVALID);
        }

        $current = $parentId;
        $depth   = 0;
        while ($current > 0) {
            if (++$depth > 5) {
                throw new ApiException(I18n::t('role.inherit_depth_exceeded'), ErrorCode::PARAM_INVALID);
            }
            $current = (int)($parents[$current] ?? 0);
        }
    }

    public static function delete(int $id, UserContext $operator): void
    {
        $role = self::assertExists($id);
        if ($role['code'] === 'super_admin') {
            throw new ApiException(I18n::t('role.cannot_delete_super'), ErrorCode::PARAM_INVALID);
        }
        // 非超管不能删权限比自己高的角色：删掉「组长」等于把全组降权，是一次隐式提权
        GrantGuard::assertRoleOperable($operator, $id);
        // 有子角色则禁止删除（避免继承链断裂）
        if (Role::withoutGlobalScope()->where('parent_id', $id)->count() > 0) {
            throw new ApiException(I18n::t('role.has_children'), ErrorCode::PARAM_INVALID);
        }
        // 软删除：进回收站；role_node / user_role 保留，恢复后授权与分配原样回来。
        // 已软删的角色在 AuthService（登录/鉴权）与 DataScope（数据范围）里都会被过滤，
        // 因此不会继续授予任何权限。
        Db::transaction(static function () use ($id, $role, $operator): void {
            Role::destroy($id);
            RoleGrantRecorder::deleted($id, (string)$role['name'], $operator);
        });
    }

    /**
     * 角色的节点（含继承标记）。
     *
     * @return array<string, mixed>
     */
    public static function nodes(int $id): array
    {
        self::assertExists($id);
        $own = RoleNode::where('role_id', $id)->column('node');
        $inherited = [];
        $parent = (int)Role::withoutGlobalScope()->where('id', $id)->value('parent_id');
        $guard = 0;
        while ($parent > 0 && $guard++ < 5) {
            $inherited = array_merge($inherited, RoleNode::where('role_id', $parent)->column('node'));
            $parent = (int)Role::withoutGlobalScope()->where('id', $parent)->value('parent_id');
        }

        return [
            'own'       => array_values(array_unique($own)),
            'inherited' => array_values(array_unique($inherited)),
        ];
    }

    /**
     * 保存后的授权体检（只提示，不拦截）。
     *
     * 基于**有效节点**算：子角色只授按钮、菜单由父角色给是正常写法，
     * 只看 own 会把这种正确配置报成问题。校验规则见 {@see RoleHealth}。
     *
     * @return list<string> 已翻译的提示；空数组表示没发现问题
     */
    public static function healthOf(int $id): array
    {
        $nodes = self::nodes($id);

        return RoleHealth::check(array_merge($nodes['own'], $nodes['inherited']));
    }

    /**
     * 两个角色的权限差异：回答「为什么他能进这个页面，我不能」。
     *
     * 比的是**有效权限**（自身 + 继承），与实际生效口径一致 —— 只看 own 会把
     * 「子角色靠父角色拿到的菜单」误报成差异，反而更难排查。
     *
     * 已删除的菜单节点不参与比较（`titleMap()` 不含回收站里的节点），
     * 因为它们已经不授予任何权限，列出来只会是噪声。
     *
     * @return array<string, mixed>
     */
    public static function compare(int $leftId, int $rightId): array
    {
        $left  = self::assertExists($leftId);
        $right = self::assertExists($rightId);

        $titles = MenuLogic::titleMap();

        // 有效节点：自身 + 继承，去掉已删除的节点
        $effective = static function (array $nodes) use ($titles): array {
            $all = array_unique(array_merge($nodes['own'], $nodes['inherited']));

            return array_values(array_filter($all, static fn (string $node): bool => isset($titles[$node])));
        };

        $leftAll  = $effective(self::nodes($leftId));
        $rightAll = $effective(self::nodes($rightId));

        $leftFlip  = array_flip($leftAll);
        $rightFlip = array_flip($rightAll);

        $toItems = static function (array $slugs) use ($titles): array {
            $out = [];
            foreach ($slugs as $slug) {
                $out[] = ['node' => $slug, 'title' => $titles[$slug]];
            }
            usort($out, static fn (array $a, array $b): int => strcmp((string)$a['node'], (string)$b['node']));

            return $out;
        };

        // 按模块档位：只列**取值不同**的键，同一个值不必占一行
        $leftMap  = DataScope::decodeScopeMap($left['data_scope_map'] ?? null);
        $rightMap = DataScope::decodeScopeMap($right['data_scope_map'] ?? null);
        $keys     = array_unique(array_merge(array_keys($leftMap), array_keys($rightMap)));
        sort($keys);
        $mapDiff = [];
        foreach ($keys as $key) {
            $before = $leftMap[$key] ?? null;
            $after  = $rightMap[$key] ?? null;
            if ($before === $after) {
                continue;
            }
            $mapDiff[] = ['key' => (string)$key, 'left' => $before, 'right' => $after];
        }

        return [
            'left' => [
                'id'         => $leftId,
                'name'       => (string)$left['name'],
                'code'       => (string)$left['code'],
                'data_scope' => (int)$left['data_scope'],
            ],
            'right' => [
                'id'         => $rightId,
                'name'       => (string)$right['name'],
                'code'       => (string)$right['code'],
                'data_scope' => (int)$right['data_scope'],
            ],
            'nodes' => [
                'only_left'  => $toItems(array_values(array_filter($leftAll, static fn (string $n): bool => !isset($rightFlip[$n])))),
                'only_right' => $toItems(array_values(array_filter($rightAll, static fn (string $n): bool => !isset($leftFlip[$n])))),
                // 共有数量：左侧总数减去「仅左侧有」的条数
                'common'     => count($leftFlip) - count(array_filter($leftAll, static fn (string $n): bool => !isset($rightFlip[$n]))),
            ],
            'scope' => [
                'left'  => (int)$left['data_scope'],
                'right' => (int)$right['data_scope'],
                'map'   => $mapDiff,
            ],
        ];
    }

    /**
     * 某角色的授权变更流水（新的在前）。
     *
     * 谁能看由「授权变更流水」这个权限点控制；不再叠行级数据权限 ——
     * 同一角色的流水要能看到底，否则恰恰在最需要查清的时候缺一块
     * （见 `RoleGrantLog` 的模型注释）。
     *
     * 租户边界仍然生效：流水行带 `tenant_id`，模型作用域自动收敛。
     *
     * @param array<string,mixed> $params 支持 `action`（逗号分隔多选）与分页参数
     * @return array{list: list<array<string,mixed>>, total: int}
     */
    public static function grantLogs(int $roleId, array $params): array
    {
        // 角色必须存在且属于当前租户，否则可以借 id 读别家的流水
        self::assertExists($roleId);

        $query = RoleGrantLog::where('role_id', $roleId);

        $actions = FilterInput::values($params['action'] ?? null);
        if ($actions !== []) {
            $query->whereIn('action', $actions);
        }

        // 自增主键倒序：同一秒内批量写入的多行也有稳定顺序
        $query->order('id', 'desc');

        return PageQuery::paginate($query, $params);
    }

    /**
     * 取出并剔除「权限节点」相关键。
     *
     * - `nodes`：前端勾选的节点数组；
     * - `own` / `inherited`：`read()` 回显给前端的关联数据，编辑时会被原样带回来。
     *
     * 三者都不是 sys_role 的列，透传给 insert/update 会触发 think-orm 的
     * fields_strict 校验：`fields not exists: [nodes]`。
     *
     * @param array<string,mixed> $data 引用传入，调用后这些键已被剔除
     * @return array<string, mixed>
     */
    private static function pullNodes(array &$data): array
    {
        $nodes = $data['nodes'] ?? [];
        unset($data['nodes'], $data['own'], $data['inherited']);

        if (is_string($nodes)) {
            $decoded = json_decode($nodes, true);
            $nodes   = is_array($decoded) ? $decoded : [];
        }

        return is_array($nodes) ? $nodes : [];
    }

    /** @param array<string, mixed> $nodes */
    private static function assignNodes(int $roleId, array $nodes): void
    {
        RoleNode::where('role_id', $roleId)->delete();

        $rows = [];
        foreach (array_unique(array_map('strval', $nodes)) as $node) {
            if ($node !== '') {
                $rows[] = ['role_id' => $roleId, 'node' => $node];
            }
        }
        if ($rows !== []) {
            // 一次批量插入：勾选上百个节点时不再产生上百条 INSERT，缩短事务持锁时间
            RoleNode::insertAll($rows);
        }
    }

    /**
     * 标只读是一道「会把自己锁死」的操作，必须挡两类误操作：
     *
     *   1. 把 `super_admin` 标成只读 —— 全站从此无法改任何配置；
     *   2. 把**操作者自己持有（含继承）**的角色标成只读 —— 下一次请求起
     *      `CheckAuth` 会拒绝他的所有写操作，连把这个标记改回去都做不到。
     *
     * 用 `effectiveRoleIds()` 而不是 `$operator->roles`（角色 code）：
     * 角色继承是「子继承父」，把父角色标只读同样会让子角色用户整体变只读。
     */
    private static function assertReadOnlyMarkAllowed(int $roleId, string $roleCode, UserContext $operator): void
    {
        if ($roleCode === 'super_admin') {
            throw new ApiException(I18n::t('role.readonly_super_forbidden'), ErrorCode::NO_PERMISSION);
        }

        if (in_array($roleId, AuthService::effectiveRoleIds($operator->id), true)) {
            throw new ApiException(I18n::t('role.readonly_self_lockout'), ErrorCode::NO_PERMISSION);
        }
    }

    /** @return array<string, mixed> */
    private static function assertExists(int $id): array
    {
        $role = Role::withoutGlobalScope()->where('id', $id)->find();
        if (!$role) {
            throw new ApiException(I18n::t('role.not_found'), ErrorCode::ROLE_NOT_FOUND);
        }

        return $role->toArray();
    }

    private static function assertUniqueCode(string $code, int $excludeId): void
    {
        if ($code === '') {
            throw new ApiException(I18n::t('role.code_required'), ErrorCode::PARAM_INVALID);
        }

        UniqueGuard::assertFree(
            Role::class,
            'code',
            $code,
            $excludeId,
            'role.code_exists',
            'role.code_in_trash',
            ['code' => $code]
        );
    }
}
