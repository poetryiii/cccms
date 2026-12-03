<?php

declare(strict_types=1);

namespace plugin\cccms\support;

use InvalidArgumentException;
use plugin\cccms\support\DataScope\FieldRules;
use think\db\BaseQuery;

/**
 * 数据权限：行级规则（按行判定可见性、字段规则、写入规则）。
 *
 * 行规则是「先拿到候选行再逐条判」，和查询期拼接的 where 条件是两条路径；
 * 任何一处漏判都表现为「列表看不到、详情却能打开」。
 *
 * 由 `DataScope` 组合。
 */
trait DataScopeRowTrait
{
    /**
     * 行级：向查询注入 where。
     *
     * @param array{
     *     owner?: string|callable(mixed, UserContext): void,
     *     table?: string,
     *     dept?: callable(mixed, array<int>): void,
     *     no_baseline?: bool
     * } $options
     *   - owner：「仅本人」按哪个列判定，默认 `create_by`。
     *     系统表（如 sys_user）没有 create_by，应传 `'id'`（"仅本人"= 只看自己这个账号）；
     *     语义不是「某一列等于我」时（如部门表：仅本人 = 我所属的部门），传回调
     *     `callable($query, UserContext $user)`，自行 fail-closed。
     *   - table：当前查询的表（不含前缀），用于只取「不限表」或「指定了这张表」的规则。
     *   - dept：「本部门 / 及以下」如何落到当前表，回调收到的是**已展开好的**部门 id 列表。
     *     不传则默认 `whereIn('dept_id', $ids)`（适用于带 dept_id 的业务表）。
     *     回调需自行 fail-closed：列表为空时不能放行任何数据。
     *   - grant：显式共享 / 授权（`callable($query, UserContext $user, string $table)`）。
     *     与基线是 **OR** 关系（`(基线) OR (共享给我的)`），只对档位 2/3/4 追加：
     *     档位 1 本来就全可见，档位 5 以自定义规则为唯一口径。
     *     回调内部自行用 `whereOr` 追加条件、自行 fail-closed（没有共享时不要加条件）。
     *   - no_baseline：true 时**跳过** data_scope 的预设基线（仅本人 / 本部门），
     *     只叠加自定义行级规则。适用于没有 owner（create_by）与 dept_id 列的业务表，
     *     避免拼出不存在的列导致 SQL 报错；隔离完全由自定义规则表达。
     */
    public static function row(BaseQuery $query, UserContext $user, array $options = []): void
    {
        if ($user->isSuperAdmin()) {
            return;
        }

        $plan = self::plan($user);
        $table = (string)($options['table'] ?? '');
        // 档位支持「按模块覆盖」（`sys_role.data_scope_map`）；没配覆盖时等价于 roleScope。
        // 覆盖只影响本次查询的表，所以在解析规则之前先把表名定下来。
        $scope = self::scopeForTable($plan, $table);

        // 档位 1（全部数据）**只代表不叠加预设基线**，不代表「忽略自定义规则」。
        // 若这里直接 return，会把 `action = row` 的规则一起吞掉，导致
        // 「组长看全部数据，但只准看自己带的 5 个广告账户」这类组合根本配不出来。
        // 下面的基线分支只对 2/3/4/5 生效，scope=1 会自然跳过基线、继续走到规则叠加。
        //
        // 业务表可能既无 create_by 也无 dept_id，此时只走自定义规则（见 docblock）
        $noBaseline = !empty($options['no_baseline']);

        // 预设基线（仅本人 / 本部门）抽成闭包：要能和「显式共享」组合成 (基线 OR 共享)。
        $applyBaseline = static function (BaseQuery $query) use ($options, $scope, $plan, $user): void {
            if ($scope === 4) {
                $applyOwner = $options['owner'] ?? 'create_by';
                if (is_callable($applyOwner)) {
                    $applyOwner($query, $user);
                } else {
                    $query->where((string)$applyOwner, $user->id);
                }

                return;
            }

            if (in_array($scope, [2, 3], true)) {
                $ids = $plan['deptIds'];
                if ($scope === 2) {
                    $ids = self::deptAndChildren($ids, $user);
                }

                $applyDept = $options['dept'] ?? null;
                if (is_callable($applyDept)) {
                    $applyDept($query, $ids);
                } elseif ($ids) {
                    $query->whereIn('dept_id', $ids);
                } else {
                    // fail-closed：声明了「本部门」却没有任何部门，不能退化成「不过滤」
                    $query->whereIn('dept_id', [0]);
                }
            }
        };

        /*
         * 显式共享（`grant` 回调）：只做**追加**可见，不放宽任何档位。
         *
         * 语义是「(基线) OR (共享给我的)」，所以必须和基线包在同一个 where 组里；
         * 若只 as AND 叠加，共享就成了「还要同时满足基线」，等于没生效。
         *
         * 只在 2/3/4 三个档位上追加：
         *   - 档位 1（全部数据）本来就都看得见，没有「追加」的意义；
         *   - 档位 5（自定义）以规则为唯一口径，追加会让「配了规则反而更多」变得不可预期。
         */
        $grant    = $options['grant'] ?? null;
        $withGrant = is_callable($grant) && !$noBaseline && in_array($scope, [2, 3, 4], true);

        if ($withGrant) {
            $query->where(static function ($group) use ($applyBaseline, $grant, $user, $table): void {
                $applyBaseline($group);
                $grant($group, $user, $table);
            });
        } elseif (!$noBaseline) {
            $applyBaseline($query);
        }

        // 自定义行级规则（action=row），在预设基线之上叠加
        $rules = self::rules($user, 'row', $table);

        // 自定义档没有预设基线，完全依赖规则：一条都没命中就必须 fail-closed ——
        // 「自定义规则没填 = 没有任何权限」。否则「绑错对象 / 忘了配规则」会静默变成
        // 「看全部」，比不配还危险。
        //
        // 无条件成立（不再限定受控表）：模型参与数据权限就说明这张表按范围隔离，
        // 此时「没有规则」只能是「无权限」。若某张表压根不该隔离，正确做法是在模型上
        // 声明 `$dataScope = false`，而不是靠它没登记受控表来兜住 —— 那反而会
        // 留下「参与基线却没登记」的静默放行口子。
        if ($scope === 5 && $rules === []) {
            $query->whereRaw('1 = 0');

            return;
        }

        foreach ($rules as $rule) {
            self::applyRowRule($query, $rule, $user);
        }
    }

    /**
     * 应用一条行级规则。
     *
     * in / between 的取值在界面里用逗号分隔，这里拆成数组走 whereIn / whereBetween；
     * 否则 where(field, 'in', 'a,b') 会生成非法 SQL。
     *
     * value_type=dynamic 时，取值里的 `{变量}` 会先按当前用户解析成 id 集合
     * （可与字面量混用），因此 `dept_id in {dept.subtree}` 这类「动态范围」
     * 也能作为普通自定义规则叠加在 data_scope 基线上。
     *
     * @param array<string,mixed> $rule
     */
    private static function applyRowRule(BaseQuery $query, array $rule, UserContext $user): void
    {
        $field     = (string)$rule['field'];
        $operator  = strtolower(trim((string)$rule['operator']));
        $raw       = (string)$rule['value'];
        $isDynamic = ((string)($rule['value_type'] ?? 'static')) === 'dynamic';

        // 静态取值保持原语义（含 `= ''` 这种边界），只有动态取值才需要解析变量
        $values = $isDynamic ? self::resolveValues($raw, $user) : [];

        if ($operator === 'in') {
            $items = $isDynamic
                ? $values
                : array_values(array_filter(
                    array_map('trim', explode(',', $raw)),
                    static fn ($item) => $item !== ''
                ));
            // fail-closed：解析后为空不能退化成「不过滤」
            $query->whereIn($field, $items ?: ['']);

            return;
        }

        if ($operator === 'between') {
            $parts = $isDynamic
                ? $values
                : array_map('trim', explode(',', $raw));
            if (count($parts) < 2) {
                return; // 取值不完整：宁可这条规则不生效，也不生成非法 SQL
            }
            $query->whereBetween($field, [$parts[0], $parts[1]]);

            return;
        }

        if (!in_array($operator, self::ROW_OPERATORS, true)) {
            return;
        }

        if (!$isDynamic) {
            $query->where($field, $operator, $raw);

            return;
        }

        // 动态变量没解析出任何值（如用户没有部门）→ 该条规则不生效
        if ($values === []) {
            return;
        }
        // 变量展开成多个值（{dept.subtree} 等）时，标量操作符按「属于」处理
        if (count($values) > 1) {
            $query->whereIn($field, $values);

            return;
        }

        $query->where($field, $operator, $values[0]);
    }

    /**
     * 解析动态取值：按逗号拆分，把 `{变量}` 展开为当前用户对应的 id 集合。
     *
     * 只有「整段就是一个占位符」才会被展开（`1,{dept.ids}` 这种混用也支持）。
     *
     * @return array<int,string>
     */
    private static function resolveValues(string $raw, UserContext $user): array
    {
        $out = [];
        foreach (array_map('trim', explode(',', $raw)) as $part) {
            if ($part === '') {
                continue;
            }
            if (isset(self::VALUE_VARS[$part])) {
                foreach (self::variableValues($part, $user) as $value) {
                    $out[] = (string)$value;
                }
                continue;
            }
            $out[] = $part;
        }

        return array_values(array_unique($out));
    }

    /**
     * 单个变量 → 当前用户对应的值集合。
     *
     * @return array<int,int|string>
     */
    private static function variableValues(string $var, UserContext $user): array
    {
        return match ($var) {
            '{user.id}'      => [$user->id],
            '{dept.ids}'     => self::userDeptIds($user),
            '{dept.subtree}' => self::userDeptSubtreeIds($user),
            '{post.ids}'     => self::userPostIds($user),
            '{role.ids}'     => self::userRoleIds($user),
            default          => [],
        };
    }

    /**
     * 出参字段级规则（模型层调用，见 `BaseModel::toArray()`）。
     *
     *   - hidden  → 不出参
     *   - mask    → 掩码（如 138****8888）
     *   - encrypt → 密文（前端解密）
     *   - readonly→ 出参照常，写入侧剔除（见 applyWriteRules）
     *
     * 「掩码值被表单原样回写」的问题由 `applyWriteRules()` 兜住，所以列表与单条详情
     * 可以用同一套出参语义，不需要再区分场景。
     *
     * @param array<string,mixed> $row
     * @param string              $table 当前查询的表（不含前缀）；用于筛掉指定了别的表的规则
     */
    public static function applyFieldRules(array &$row, string $table): void
    {
        $user = self::currentUser();
        if ($user === null || $user->isSuperAdmin()) {
            return;
        }

        try {
            $compiled = self::compiledFieldRules($user, $table);
        } catch (InvalidArgumentException $e) {
            // 编译失败 → 整行拒绝：无法确定损坏的规则原本要保护哪个字段，
            // 就不能挑「看起来没问题」的部分返回。
            $row = [];
            self::reportBrokenRule($e);

            return;
        }

        foreach ($compiled as $item) {
            $field = $item['field'];
            if (!array_key_exists($field, $row)) {
                continue;
            }
            switch ($item['action']) {
                case 'hidden':
                    unset($row[$field]);
                    break;
                case 'mask':
                    $row[$field] = FieldRules::mask((string)$row[$field], $field);
                    break;
                case 'encrypt':
                    // 未配置密钥时保持原样，避免用公开默认密钥「假装加密」
                    if (Cipher::configured()) {
                        $row[$field] = Cipher::encrypt((string)$row[$field]);
                    }
                    break;
                    // readonly：出参照常，仅入参剔除
            }
        }
    }

    /**
     * 把字段级规则编译成有序的「字段 + 动作」列表（实现见 `DataScope\FieldRules::compile()`）。
     *
     * 保留这个入口是因为 `DataRuleLogic` / 用例按 `DataScope::compileFieldRules()` 调用；
     * 编译语义（顺序保留、非法即整条拒绝）写在 `FieldRules` 里，那里是纯函数，可单测。
     *
     * @param array<int,array<string,mixed>> $rules 已按目标表过滤后的字段级规则
     * @return list<array{field:string,action:string}>
     * @throws InvalidArgumentException
     */
    public static function compileFieldRules(array $rules): array
    {
        return FieldRules::compile($rules);
    }

    /**
     * 入参字段级规则（模型层调用，见 `app/model/ScopedQuery.php`）。
     *
     * 剔除全部四种动作：
     *   - readonly：可见但不可改；
     *   - hidden / mask / encrypt：操作者拿不到真实值，若允许提交，掩码 / 密文 / 空值会写库。
     *
     * 依赖「当前请求用户」，所以只能在**执行期**（查询构造器真正写库前）取，
     * 无法像声明式配置那样在配置期生成。
     *
     * @param array<string,mixed> $data
     * @param string              $table 当前写入的表（不含前缀）
     */
    public static function applyWriteRules(array &$data, string $table): void
    {
        $user = self::currentUser();
        if ($user === null || $user->isSuperAdmin()) {
            return;
        }

        try {
            $compiled = self::compiledFieldRules($user, $table);
        } catch (InvalidArgumentException $e) {
            // 与出参同口径：规则不可信时拒绝这次写入，而不是按「部分规则」猜
            $data = [];
            self::reportBrokenRule($e);

            return;
        }

        foreach ($compiled as $item) {
            unset($data[$item['field']]);
        }
    }
}
