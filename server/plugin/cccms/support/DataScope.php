<?php

declare(strict_types=1);

namespace plugin\cccms\support;

use InvalidArgumentException;
use plugin\cccms\support\DataScope\FieldRules;
use support\Log;
use think\facade\Db;
use Throwable;
use WeakMap;
use think\db\BaseQuery;

/**
 * 数据权限：行级（where 注入）+ 字段级（hidden / readonly / mask / encrypt）。
 *
 * 绑定维度：用户 / 岗位 / 部门（含下级）/ 角色；单条规则内按 `bind_mode` 组合：
 * `or`（默认）任一命中即生效，`and` 要求所有**已填写**的维度都命中（空维度 = 不限）。
 *
 * 档位（role.data_scope）：1 全部数据；2 本部门及以下；3 本部门；4 仅本人；5 自定义。
 * 2/3/4 先加预设基线再叠加自定义行级规则；5 没有基线，一条规则都没命中就看不到数据
 * （fail-closed，不该隔离的表应在模型上声明 `$dataScope = false`）。多角色取最宽松值。
 *
 * 角色口径：规则绑定与动态变量用「有效角色（直连 + 祖先）」；档位只按直连角色计算，
 * 避免子角色因父角色的「全部数据」而隐式扩权。
 *
 * 字段级规则与档位无关，绑定匹配即生效（超管除外）。字段名由调用方保证可信，
 * where 全部参数化。
 */
final class DataScope
{
    use DataScopeRowTrait;
    use DataScopeLookupTrait;

    /**
     * 请求级 scope plan：一次请求内的所有查询共用一份用户维度数据。
     *
     * 此前每次 `row()` / `rules()` 调用都要查一遍角色、岗位、部门、规则（固定约 8 条 SQL）；
     * Logic 层显式调用时每请求只有一两次，无感；但接入模型全局作用域后**每条模型查询都会触发**，
     * 必须收敛为「每请求解析一次」。
     *
     * 键用 UserContext **实例**而不是用户 id：
     *   - webman 常驻进程，静态数组键（用户 id）会跨请求存活，权限变更后不生效；
     *   - UserContext 每次请求由 CheckLogin 重建，WeakMap 随其被回收自动释放，
     *     天然是请求级缓存；也不存在 spl_object_id 复用导致串数据的风险。
     *
     * @var WeakMap<UserContext,array<string,mixed>>|null
     */
    private static ?WeakMap $plans = null;

    /**
     * 字段级规则的编译结果缓存（键：用户实例 → 表名）。
     *
     * 导出 / 批量补名这类**逐行**调用 `applyFieldRules()` 的路径，原本每行都要重编译一次；
     * 编译是纯函数输出，跟着 UserContext 一起被回收即可，不存在跨请求脏读。
     *
     * @var WeakMap<UserContext,array<string,list<array{field:string,action:string}>>>|null
     */
    private static ?WeakMap $compiledRules = null;

    /**
     * 部门子树展开结果（键：用户实例 → 起始部门集合）。
     *
     * 数据范围判定在**每条模型查询**上都会触发，而「本部门及以下」的子树是同一次请求里
     * 反复用到的常量；按用户实例缓存，随 UserContext 回收，不会跨请求拿到过期的组织架构。
     *
     * @var WeakMap<UserContext,array<string,array<int,int>>>|null
     */
    private static ?WeakMap $deptSubtrees = null;

    /**
     * 非请求上下文（队列 / 定时任务进程）的身份覆盖，仅 `runAs()` 使用。
     *
     * HTTP 请求仍然以 `$request->user` 为唯一来源，这个槽位只在 `request()` 为 null 时生效：
     * 异步导出 / 作业消费必须能「以发起者的租户与数据范围」重算，否则会退化成平台视角。
     */
    private static ?UserContext $overrideUser = null;

    /**
     * 字段级动作白名单。
     *
     * 保存时 `DataRuleLogic::prepare()` 已按此校验；**执行期还要再校验一次**
     * （见 `FieldRules::compile()`）：手改 SQL、旧版本数据、迁移异常都可能留下非法动作，
     * 而「遇到未知动作就跳过」等于把本该隐藏 / 掩码的字段原样返回 —— 静默泄漏。
     *
     * 白名单本体放在 `DataScope\FieldRules`（纯函数，可脱离数据库单测），这里保留同名常量
     * 是因为 `DataRuleLogic` 与用例按 `DataScope::FIELD_ACTIONS` 引用。
     */
    public const FIELD_ACTIONS = FieldRules::ACTIONS;

    /**
     * 绑定维度的组合方式（`sys_data_rule.bind_mode`）。
     *
     *   - `or`（默认）：任一维度命中即生效 —— 更宽；
     *   - `and`：所有**已填写**的维度都要命中 —— 更窄，用于表达「张三 且 在客服岗」。
     *
     * 只在「有绑定」时有意义：四个维度都空 = 全局规则，与 mode 无关。
     */
    public const BIND_MODES = ['or', 'and'];

    /** 组合方式的中文名（界面展示用） */
    public const BIND_MODE_LABELS = [
        'or'  => '任一命中',
        'and' => '全部命中',
    ];

    /** 行级操作符白名单（供规则管理界面校验，避免 operator 被注入） */
    public const ROW_OPERATORS = ['=', '!=', '<>', '>', '>=', '<', '<=', 'like', 'in', 'between'];

    /** 操作符的语义化名称（界面展示用，与 ROW_OPERATORS 一一对应） */
    public const OPERATOR_LABELS = [
        '='       => '等于',
        '!='      => '不等于',
        '<>'      => '不等于',
        '>'       => '大于',
        '>='      => '大于等于',
        '<'       => '小于',
        '<='      => '小于等于',
        'like'    => '包含',
        'in'      => '属于',
        'between' => '介于',
    ];

    /**
     * 行级取值的类型。
     *   - static ：取值就是字面量（可逗号分隔多个）；
     *   - dynamic：取值里的 `{变量}` 在执行时按当前用户解析（见 VALUE_VARS）。
     */
    public const VALUE_TYPES = ['static', 'dynamic'];

    /**
     * 动态变量：占位符 => 说明。
     *
     * 用法：行级规则把取值类型选为「动态变量」，取值里写占位符即可，例如
     *   `dept_id in {dept.subtree}`  → 本部门及其所有下级
     * 多个变量 / 字面量可混用（逗号分隔），会合并成一个集合走 `IN`。
     */
    public const VALUE_VARS = [
        '{user.id}'      => '当前用户 ID',
        '{dept.ids}'     => '我所属的部门（不含下级）',
        '{dept.subtree}' => '我所属部门及其所有下级',
        '{post.ids}'     => '我的岗位',
        '{role.ids}'     => '我的角色',
    ];

    /**
     * 受控表兜底名单（不含前缀）。
     *
     * 「某张表能否做数据权限」本质上取决于两张表是否真的接了数据权限：
     * 模型有没有参与（`BaseModel::$dataScope`）、业务层有没有调用本类。
     * 正式名单由 `sys_data_scope_table` 可视化维护；这里只在该表不存在 /
     * 没有任何启用行时兜底，避免升级过程中退化成「全部表都可配」。
     *
     * 受控表控制的是**自定义规则**：只有受控表才会出现在规则页的「目标表」候选中，
     * 保存与执行时也才会放行。预设基线（仅本人 / 本部门）则由模型声明决定 ——
     * 例如 `sys_dept` 不登记受控（不能配自定义规则），但部门页仍按「本部门及以下」收窄。
     */
    public const DEFAULT_TABLES = ['user'];

    /**
     * 当前受控表（不含前缀，仅启用中的）；表不存在时回退 DEFAULT_TABLES
     *
     * @return array<int, string>
     */
    public static function guardedTables(): array
    {
        // 请求内复用 scope plan；CLI / 登录前没有用户上下文时直接查库
        $user = self::currentUser();

        return $user !== null ? self::plan($user)['tables'] : self::queryGuardedTables();
    }

    /**
     * 受控表直查（构建 plan 时用，不做缓存）。
     *
     * @return array<int, string>
     */
    private static function queryGuardedTables(): array
    {
        try {
            $tables = Db::name('data_scope_table')->where('status', 1)->column('table_name');
        } catch (Throwable) {
            return self::DEFAULT_TABLES;
        }

        $tables = array_values(array_filter(
            array_map('strval', (array)$tables),
            static fn (string $t): bool => $t !== ''
        ));

        return $tables ?: self::DEFAULT_TABLES;
    }

    /**
     * 当前用户的**数据范围档位**（1 全部 / 2 本部门及以下 / 3 本部门 / 4 仅本人 / 5 自定义）。
     *
     * 专供「授权力上限」判定使用（`GrantGuard::assertScope`）：非超管只能把不宽于自身的
     * 档位授予别人，否则「改角色」就成了「给自己扩权」的入口。
     *
     * 超管直接返回 1（全部数据）；口径与 `row()` 里的 `isSuperAdmin()` 直通一致 ——
     * 若这里返回 4 而 `row()` 直通，就会出现「超管不能建全部数据角色」的矛盾。
     */
    public static function effectiveScope(UserContext $user): int
    {
        if ($user->isSuperAdmin()) {
            return 1;
        }

        return (int)(self::plan($user)['roleScope'] ?? 4);
    }

    /**
     * 给定部门 → 自身 + 所有下级（请求内缓存）。
     *
     * 序号 5：子树不再靠「整张部门表的 id => parent_id 读进内存再 BFS」，
     * 而是由 `DeptPath` 用一次 `path` 前缀匹配算出来；同一请求内（一条规则里绑了
     * 多个部门、行级与字段级规则先后判定）结果缓存到 UserContext 生命周期上，
     * 既避免重复查库，也不会跨请求残留（权限/组织变更后立即生效）。
     *
     * @param array<int,mixed> $ids
     * @return array<int,int>
     */
    public static function deptSubtreeIds(UserContext $user, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map('intval', $ids),
            static fn (int $id): bool => $id > 0
        )));
        if ($ids === []) {
            return [];
        }
        sort($ids);
        $key = implode(',', $ids);

        self::$deptSubtrees ??= new WeakMap();
        $cache = self::$deptSubtrees[$user] ?? [];
        if (!array_key_exists($key, $cache)) {
            $cache[$key] = DeptPath::subtreeIds($ids);
            self::$deptSubtrees[$user] = $cache;
        }

        return $cache[$key];
    }

    /** 合法档位（与 `sys_role.data_scope` 的 CHECK 约束一致） */
    public const SCOPES = [1, 2, 3, 4, 5];

    /** 档位映射的键：表名（不含前缀）或 `前缀*`；长度上限与表名对齐 */
    private const SCOPE_MAP_KEY = '/^[a-z0-9][a-z0-9_]{0,63}$/';

    /**
     * 解析「按模块档位」配置（`sys_role.data_scope_map`）—— 宽松解析，供执行期使用。
     *
     * 存的是 JSON 对象：键为表名（不含前缀）或 `前缀*`，值为 1–5；
     * 特殊键 `default` 覆盖该角色的基础档位。非法项直接丢弃（保存侧已由
     * `RoleLogic::normalizeScopeMap()` 严格校验，这里只防手工 SQL / 旧数据）。
     *
     * @return array<string,int>
     */
    public static function decodeScopeMap(mixed $raw): array
    {
        if (is_array($raw)) {
            $decoded = $raw;
        } elseif (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
        } else {
            return [];
        }

        if (!is_array($decoded)) {
            return [];
        }

        $out = [];
        foreach ($decoded as $key => $value) {
            $key = strtolower(trim((string)$key));
            // `*` 只能出现在末尾（`order_*`）；表名部分仍按标识符校验
            if (substr_count($key, '*') > 1 || ($key !== '' && str_contains($key, '*') && !str_ends_with($key, '*'))) {
                continue;
            }
            $name = rtrim($key, '*');
            if ($name === '' || !preg_match(self::SCOPE_MAP_KEY, $name)) {
                continue;
            }
            $scope = (int)$value;
            if (!in_array($scope, self::SCOPES, true)) {
                continue;
            }
            $out[$key] = $scope;
        }

        return $out;
    }

    /**
     * 某张表当前适用的档位：精确表名 → 最长前缀 → `default` → 角色基础档位。
     *
     * 匹配不到时回落到 `roleScope`，因此**不配覆盖就完全沿用原行为**；
     * 配了只会让指定模块更窄或更宽（宽的那侧仍受 `GrantGuard` 上限约束）。
     *
     * @param array<string,mixed> $plan `plan()` 返回的数组
     */
    public static function scopeForTable(array $plan, string $table): int
    {
        $map   = (array)($plan['tableScopes'] ?? []);
        $scope = (int)($plan['roleScope'] ?? 4);

        if ($map === []) {
            return $scope;
        }
        if (isset($map['default'])) {
            $scope = (int)$map['default'];
        }
        if ($table === '') {
            return $scope;
        }
        // 表名可能带库前缀（`app.sys_file`），映射里统一按末段匹配
        $table = strtolower(trim($table));
        $pos   = strrpos($table, '.');
        if ($pos !== false) {
            $table = substr($table, $pos + 1);
        }
        if (isset($map[$table])) {
            return (int)$map[$table];
        }

        $best    = null;
        $bestLen = 0;
        foreach ($map as $key => $value) {
            if (!str_ends_with((string)$key, '*')) {
                continue;
            }
            $prefix = substr((string)$key, 0, -1);
            if ($prefix === '' || !str_starts_with($table, $prefix)) {
                continue;
            }
            if (strlen($prefix) > $bestLen) {
                $best    = (int)$value;
                $bestLen = strlen($prefix);
            }
        }

        return $best ?? $scope;
    }

    /**
     * 该表被配成 `hidden` 的字段（出参不返回）。
     *
     * 导出层用它决定**整列不出现**：只靠 `toArray()` 过滤的话，导出文件里会留下
     * 「列还在、值全空」的列，拿到文件的人分不清是「权限脱敏」还是「数据缺失」。
     *
     * @return list<string>
     */
    public static function hiddenFields(string $table): array
    {
        $user = self::currentUser();
        if ($user === null || $user->isSuperAdmin()) {
            return [];
        }

        try {
            $compiled = self::compiledFieldRules($user, $table);
        } catch (InvalidArgumentException) {
            // 规则编译失败时 `applyFieldRules()` 会把整行清空（fail-closed）；
            // 这里不额外隐藏列，避免「错一条规则导致整张表导出为空」的二次伤害
            return [];
        }

        $out = [];
        foreach ($compiled as $item) {
            if ($item['action'] === 'hidden') {
                $out[] = (string)$item['field'];
            }
        }

        return $out;
    }

    /**
     * 编译后的字段级规则（按 用户实例 + 表 缓存）。
     *
     * 逐行调用 `applyFieldRules()` 的场景（导出、批量补名）会在同一张表上重复编译；
     * 编译是纯函数输出，缓存在请求级 WeakMap 里是安全的。
     *
     * @return list<array{field:string,action:string}>
     * @throws InvalidArgumentException
     */
    private static function compiledFieldRules(UserContext $user, string $table): array
    {
        self::$compiledRules ??= new WeakMap();
        $cache = self::$compiledRules[$user] ?? [];
        if (array_key_exists($table, $cache)) {
            return $cache[$table];
        }

        $compiled      = self::compileFieldRules(self::rules($user, 'field', $table));
        $cache[$table] = $compiled;
        self::$compiledRules[$user] = $cache;

        return $compiled;
    }

    /** 当前请求的用户上下文；CLI、登录前、公共路由返回 null */
    public static function currentUser(): ?UserContext
    {
        $request = function_exists('request') ? request() : null;
        $user    = $request?->user;

        if ($user instanceof UserContext) {
            return $user;
        }

        return self::$overrideUser;
    }

    /**
     * 以指定身份执行一段代码（`null` = 平台 / 无身份），执行完**恢复原身份**。
     *
     * 为什么需要：定时任务的「立即执行」在**当前 worker 内**跑，沿用操作者身份时，
     * 同一个任务「手动」与「定时」会处理不同数据集、把数据写到不同租户（P1-2）。
     * 执行身份应当只由任务归属决定，操作者只体现在日志的 `source=manual` 上。
     *
     * 用 try/finally 恢复：webman 的 worker 常驻，身份一旦泄漏给后续请求就是越权。
     * 无请求上下文（CLI / 调度进程）时直接执行 —— 那里本来就是平台身份。
     */
    public static function runAs(?UserContext $user, callable $fn): mixed
    {
        $request = function_exists('request') ? request() : null;

        // 队列 / 定时任务进程没有 `request()`：此时身份挂在进程内静态槽里，
        // 由 try/finally 恢复。这些进程是单线程串行消费的，不存在两个任务并发
        // 共享同一槽位的情况；一旦改成协程模型，这里必须换成协程上下文。
        if ($request === null) {
            $previous        = self::$overrideUser;
            self::$overrideUser = $user;

            try {
                return $fn();
            } finally {
                self::$overrideUser = $previous;
            }
        }

        $previous = $request->user ?? null;
        $request->user = $user;

        try {
            return $fn();
        } finally {
            $request->user = $previous;
        }
    }

    /**
     * 模型全局作用域入口（由 app/model/BaseModel::scopeDataScope 调用）。
     *
     * 与 Logic 层显式调用的区别只有「用户从哪来」：这里取当前请求的用户上下文，
     * 取不到就不作用域 —— 覆盖 CLI（定时任务 / 命令 / 迁移）、登录链路
     * （数据范围本身来自被查的这行数据）与公共路由三类场景。
     *
     * @param mixed      $query  模型查询对象
     * @param string     $table  模型对应表名（不含前缀）
     * @param array<string, mixed> $config $config 模型声明：false=不参与；数组=参与，可覆盖 owner / dept / no_baseline
     */
    public static function applyToModelQuery($query, string $table, array|bool $config): void
    {
        // 显式声明不参与（基础设施表：菜单 / 配置 / 字典 / 关联表…）
        if ($config === false) {
            return;
        }

        $user = self::currentUser();
        if ($user === null) {
            return;
        }

        // 表名以模型为准，避免声明与实际不符
        self::row($query, $user, array_merge($config, ['table' => $table]));
    }

    /**
     * 本次请求的 scope plan（惰性构建，一次请求只算一次）。
     *
     * @return array{
     *     tables:array<int,string>,
     *     roleScope:int,
     *     tableScopes:array<string,int>,
     *     roleIds:array<int,int>,
     *     effectiveRoleIds:array<int,int>,
     *     postIds:array<int,int>,
     *     deptIds:array<int,int>,
     *     rules:array<int,array<string,mixed>>
     * }
     */
    private static function plan(UserContext $user): array
    {
        self::$plans ??= new WeakMap();
        if (isset(self::$plans[$user])) {
            return self::$plans[$user];
        }

        $roleIds = array_map('intval', Db::name('user_role')->where('user_id', $user->id)->column('role_id'));

        // 角色 data_scope 取并集（最宽松值最小者）；无角色 / 角色全禁用 → 退化为「仅本人」。
        //
        // **只按直连角色计算档位，不含祖先角色**（与下面 effectiveRoleIds 的差别是刻意的）：
        // 档位如果跟随祖先，子角色用户会因父角色「全部数据」而放大范围 —— 属于隐式扩权，
        // 与「新增子角色不影响父角色」的设计相反。角色的**权限节点**才走继承。
        $roleScope   = 4;
        $tableScopes = [];
        if ($roleIds !== []) {
            // 一次取回档位 + 按模块覆盖（同一批直连角色，口径一致）
            $roles = SoftDelete::apply(Db::name('role'))
                ->whereIn('id', $roleIds)
                ->where('status', 1)
                ->field('data_scope,data_scope_map')
                ->select()
                ->toArray();
            $scopes = [];
            foreach ($roles as $row) {
                $scopes[] = (int)$row['data_scope'];
                // 多角色合并：同一键取最宽松（数值最小），与 data_scope 的 min() 同口径
                foreach (self::decodeScopeMap($row['data_scope_map'] ?? null) as $key => $value) {
                    $tableScopes[$key] = isset($tableScopes[$key]) ? min($tableScopes[$key], $value) : $value;
                }
            }
            if ($scopes !== []) {
                $roleScope = (int)min($scopes);
            }
        }

        $plan = [
            'tables'      => self::queryGuardedTables(),
            'roleScope'   => $roleScope,
            // 按模块档位覆盖（`sys_role.data_scope_map`），由 scopeForTable() 消费
            'tableScopes' => $tableScopes,
            'roleIds'     => $roleIds,
            // 有效角色 = 直连 + 祖先（与鉴权 AuthService::effectiveRoleIds 同口径）。
            // 规则的「绑定角色」与动态变量 {role.ids} 都用它，避免出现
            // 「按权限能进这个菜单、数据规则却匹配不上父角色」的割裂。
            'effectiveRoleIds' => AuthService::effectiveRoleIds($user->id, true),
            'postIds'     => array_map('intval', Db::name('user_post')->where('user_id', $user->id)->column('post_id')),
            /*
             * 「我的部门」= 任职部门 ∪ 作用域授权里的部门。
             *
             * 后者是「这个人以什么身份在哪些部门管事」：同一个人可以是 A 部门主管、
             * B 部门组员（序号 18）。任职部门是人事事实，作用域授权是**授权事实**，
             * 二者取并集才是他能看到的范围；没有作用域授权的人（绝大多数）结果不变。
             */
            'deptIds'     => RoleScope::mergeDeptIds(
                $user->id,
                array_map('intval', Db::name('user_dept')->where('user_id', $user->id)->column('dept_id'))
            ),
            // 已进回收站的规则不能再生效；action / 目标表 / 绑定过滤在 rules() 里做（纯内存）。
            // 显式按 id 排序：顺序对行级规则（AND 叠加）没有影响，但字段级动作是**按顺序依次处理**的
            // （applyFieldRules 逐条 switch），不指定顺序时就取决于 DB 返回顺序 ——
            // 同一字段被多个字段级规则命中时，结果会变成不可复现。这里固定为创建顺序。
            'rules'       => SoftDelete::apply(Db::name('data_rule'))
                ->order('id', 'asc')
                ->select()
                ->toArray(),
        ];

        self::$plans[$user] = $plan;

        return $plan;
    }

    /** 该表是否登记为受控表（决定能不能配自定义规则、规则会不会生效） */
    public static function canGuard(string $table): bool
    {
        return in_array($table, self::guardedTables(), true);
    }

}
