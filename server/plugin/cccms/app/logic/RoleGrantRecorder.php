<?php

declare(strict_types=1);

namespace plugin\cccms\app\logic;

use plugin\cccms\app\model\RoleGrantLog;
use plugin\cccms\support\Degradation;
use plugin\cccms\support\I18n;
use plugin\cccms\support\SoftDelete;
use plugin\cccms\support\UserContext;
use think\facade\Db;
use Throwable;

/**
 * 角色授权变更流水的**唯一写入口**。
 *
 * 与 `sys_log`（谁调了哪个接口）分工不同：这里记录「授权关系本身怎么变的」——
 * 哪个角色、哪个节点、授予还是收回、数据档位从哪一档改到哪一档。
 * 一条变更按**每个节点一行**落库，便于按时段 / 节点直接筛。
 *
 * ## 写入失败不影响业务
 *
 * 流水表在升级尚未执行时可能不存在（长驻进程里表结构还有进程内缓存），
 * 因为「审计写不进去」而让管理员改不了角色，会让整个权限治理停摆。
 * 所以这里的失败一律 `Degradation::mark('role_grant_log')` 计数后吞掉：
 * `/metrics` 的 `cccms_degraded_total{component="role_grant_log"}` 会立刻反映出来，
 * 日志按 60 秒节流，不会刷屏。
 *
 * ## 快照而不是外键
 *
 * `role_name` / `target_title` 存的是**变更当时**的文案：角色改名、菜单节点被删之后，
 * 历史流水仍然读得懂，所以这里不回查当前值，也不做外键。
 */
final class RoleGrantRecorder
{
    /** 角色级事件：新建 / 删除 */
    public const CREATE = 'create';
    public const DELETE = 'delete';

    /** 节点级事件：授予 / 收回 */
    public const GRANT  = 'grant';
    public const REVOKE = 'revoke';

    /** 档位事件：数据范围 / 按模块范围 */
    public const CHANGE = 'change';

    /** target 取值（非节点 slug 的几种） */
    private const TARGET_SCOPE        = 'data_scope';
    private const TARGET_SCOPE_MAP    = 'scope:';
    private const TARGET_COPY_FROM    = 'copy_from';
    private const TARGET_RESOURCE     = 'resource:';
    private const TARGET_MEMBER       = 'member:';

    /** 列宽（与 `sys_role_grant_log` 一致，超长直接截断而不是让插入失败） */
    private const LEN_NAME   = 64;
    private const LEN_TARGET = 128;
    private const LEN_VALUE  = 64;
    private const LEN_TRACE  = 32;

    /**
     * 新建角色：一条角色级事件 + 每个节点的授予行。
     *
     * @param list<string> $nodes
     */
    public static function created(int $roleId, string $roleName, array $nodes, int $scope, UserContext $operator): void
    {
        $rows = [self::row(self::CREATE, '', '')];

        foreach (self::nodeRows([], $nodes) as $row) {
            $rows[] = $row;
        }
        foreach (self::scopeRows(null, $scope) as $row) {
            $rows[] = $row;
        }

        self::write($roleId, $roleName, $operator, $rows);
    }

    /**
     * 更新角色：只记录**真正变了**的部分。
     *
     * 参数为 `null` 表示「这次请求没动这一维」——避免把「未提交节点」记成
     * 「收回了全部节点」这种假流水。
     *
     * @param list<string>|null        $nodesBefore
     * @param list<string>|null        $nodesAfter
     * @param array<string,int>|null   $mapBefore
     * @param array<string,int>|null   $mapAfter
     */
    public static function updated(
        int $roleId,
        string $roleName,
        UserContext $operator,
        ?array $nodesBefore,
        ?array $nodesAfter,
        ?int $scopeBefore,
        ?int $scopeAfter,
        ?array $mapBefore,
        ?array $mapAfter
    ): void {
        $rows = [];

        if ($nodesBefore !== null && $nodesAfter !== null) {
            foreach (self::nodeRows($nodesBefore, $nodesAfter) as $row) {
                $rows[] = $row;
            }
        }
        if ($scopeBefore !== null && $scopeAfter !== null && $scopeBefore !== $scopeAfter) {
            foreach (self::scopeRows($scopeBefore, $scopeAfter) as $row) {
                $rows[] = $row;
            }
        }
        if ($mapBefore !== null || $mapAfter !== null) {
            foreach (self::scopeMapRows($mapBefore ?? [], $mapAfter ?? []) as $row) {
                $rows[] = $row;
            }
        }

        if ($rows === []) {
            return;
        }

        self::write($roleId, $roleName, $operator, $rows);
    }

    /**
     * 删除角色：只留一条角色级事件。
     *
     * 不额外补「收回节点」行：`sys_role_node` 在软删期间仍然保留，恢复角色后
     * 授权原样回来；把节点逐条记成「收回」反而会误导成「这些节点被转给了别人」。
     */
    public static function deleted(int $roleId, string $roleName, UserContext $operator): void
    {
        self::write($roleId, $roleName, $operator, [self::row(self::DELETE, '', '')]);
    }

    /**
     * 复制角色：来源角色记在 `target = copy_from` 上，节点同样逐条记授予。
     *
     * @param list<string> $nodes 副本实际写入的节点（源角色的自身节点）
     */
    public static function copied(
        int $roleId,
        string $roleName,
        int $sourceId,
        string $sourceName,
        array $nodes,
        UserContext $operator
    ): void {
        $rows = [self::row(self::CREATE, self::TARGET_COPY_FROM, $sourceName)];

        foreach (self::nodeRows([], $nodes) as $row) {
            $rows[] = $row;
        }

        self::write($roleId, $roleName, $operator, $rows);
    }

    /**
     * 业务资源白名单变更（`sys_role_resource`）：授予 / 收回逐条记录。
     *
     * @param list<string> $before
     * @param list<string> $after
     */
    public static function resourceReplaced(
        int $roleId,
        string $roleName,
        string $type,
        string $typeLabel,
        array $before,
        array $after,
        UserContext $operator
    ): void {
        // 与 `RoleResourceGrant::replaceForRole()` 同一套归一（去空、去重、trim）：
        // 否则客户端多传一个空串就会多出一条「授予了空 ID」的假流水
        $old = array_flip(self::ids($before));
        $new = array_flip(self::ids($after));
        $rows = [];

        foreach ($new as $id => $_) {
            if (!isset($old[$id])) {
                $rows[] = self::row(self::GRANT, self::TARGET_RESOURCE . $type . ':' . $id, $typeLabel);
            }
        }
        foreach ($old as $id => $_) {
            if (!isset($new[$id])) {
                $rows[] = self::row(self::REVOKE, self::TARGET_RESOURCE . $type . ':' . $id, $typeLabel);
            }
        }

        if ($rows === []) {
            return;
        }

        self::write($roleId, $roleName, $operator, $rows);
    }

    /**
     * 人员侧一键回收：把这个角色从这个用户身上摘掉。
     *
     * `target = member:<用户ID>`、`target_title = 用户名快照` —— 从角色视角看，
     * 「谁被移出了这个角色」和「哪个节点被收回」一样是授权变更，
     * 事后查「这个人的权限是什么时候没的」只需按 target 反查。
     */
    public static function memberRevoked(
        int $roleId,
        string $roleName,
        int $userId,
        string $userName,
        UserContext $operator
    ): void {
        self::write($roleId, $roleName, $operator, [
            self::row(self::REVOKE, self::TARGET_MEMBER . $userId, $userName, '1', ''),
        ]);
    }

    /**
     * 节点差异 → 流水行（授予 / 收回）。
     *
     * @param list<string> $before
     * @param list<string> $after
     * @return list<array<string,string>>
     */
    private static function nodeRows(array $before, array $after): array
    {
        $old = array_flip(self::slugs($before));
        $new = array_flip(self::slugs($after));

        if ($old === [] && $new === []) {
            return [];
        }

        $titles = self::nodeTitles(array_merge(array_keys($old), array_keys($new)));
        $rows   = [];

        foreach ($new as $slug => $_) {
            if (!isset($old[$slug])) {
                $rows[] = self::row(self::GRANT, (string)$slug, self::nodeTitle((string)$slug, $titles), '', '1');
            }
        }
        foreach ($old as $slug => $_) {
            if (!isset($new[$slug])) {
                $rows[] = self::row(self::REVOKE, (string)$slug, self::nodeTitle((string)$slug, $titles), '1', '');
            }
        }

        return $rows;
    }

    /** @return list<array<string,string>> */
    private static function scopeRows(?int $before, ?int $after): array
    {
        return [self::row(
            self::CHANGE,
            self::TARGET_SCOPE,
            I18n::t('role.grant_target_scope'),
            $before === null ? '' : (string)$before,
            $after === null ? '' : (string)$after
        )];
    }

    /**
     * 按模块档位差异：一个模块一行，`target = scope:<表名>`。
     *
     * 不把整份 JSON 塞进 `before_value`（列宽 64）：JSON 一截断就完全读不懂了。
     *
     * @param array<string,int> $before
     * @param array<string,int> $after
     * @return list<array<string,string>>
     */
    private static function scopeMapRows(array $before, array $after): array
    {
        $keys = array_unique(array_merge(array_keys($before), array_keys($after)));
        $rows = [];

        foreach ($keys as $key) {
            $key  = (string)$key;
            $old  = isset($before[$key]) ? (string)$before[$key] : '';
            $new  = isset($after[$key]) ? (string)$after[$key] : '';
            if ($old === $new) {
                continue;
            }

            $rows[] = self::row(
                self::CHANGE,
                self::TARGET_SCOPE_MAP . $key,
                I18n::t('role.grant_target_scope_map'),
                $old,
                $new
            );
        }

        return $rows;
    }

    /**
     * 统一补上公共列并落库。
     *
     * 租户由 `RoleGrantLog::$tenantScope = true` + `ScopedQuery` 自动盖章，
     * 这里不（也不能）自己填 `tenant_id`。
     *
     * @param list<array<string,string>> $rows
     */
    private static function write(int $roleId, string $roleName, UserContext $operator, array $rows): void
    {
        if ($rows === []) {
            return;
        }

        try {
            $roleName = self::cut($roleName, self::LEN_NAME);
            $traceId  = self::traceId();
            $time     = date('Y-m-d H:i:s');

            $payload = [];
            foreach ($rows as $row) {
                $payload[] = [
                    'role_id'       => $roleId,
                    'role_name'     => $roleName,
                    'action'        => $row['action'],
                    'target'        => $row['target'],
                    'target_title'  => $row['target_title'],
                    'before_value'  => $row['before_value'],
                    'after_value'   => $row['after_value'],
                    'operator_id'   => $operator->id,
                    'operator_name' => self::cut($operator->username, self::LEN_NAME),
                    'trace_id'      => $traceId,
                    'create_time'   => $time,
                ];
            }

            RoleGrantLog::insertAll($payload);
        } catch (Throwable $e) {
            // 审计写不进去不能让授权变更本身失败；但必须可观测（见类注释）
            Degradation::mark('role_grant_log', 'write: ' . $e->getMessage());
        }
    }

    /** @return array<string,string> */
    private static function row(string $action, string $target, string $title, string $before = '', string $after = ''): array
    {
        return [
            'action'       => self::cut($action, 16),
            'target'       => self::cut($target, self::LEN_TARGET),
            'target_title' => self::cut($title, self::LEN_TARGET),
            'before_value' => self::cut($before, self::LEN_VALUE),
            'after_value'  => self::cut($after, self::LEN_VALUE),
        ];
    }

    /**
     * 节点标题快照：语言包优先（与菜单树同口径），其次库里的标题，最后退回 slug。
     *
     * @param array<string,string> $titles
     */
    private static function nodeTitle(string $slug, array $titles): string
    {
        $key = 'menu.' . $slug;
        if (I18n::has($key)) {
            return I18n::t($key);
        }

        $title = (string)($titles[$slug] ?? '');

        return $title !== '' ? $title : $slug;
    }

    /**
     * 批量取节点标题（一次查询，避免为每个节点单独回表）。
     *
     * @param list<string> $slugs
     * @return array<string,string>
     */
    private static function nodeTitles(array $slugs): array
    {
        $slugs = array_values(array_unique(array_map('strval', $slugs)));
        if ($slugs === []) {
            return [];
        }

        try {
            // 菜单是平台级表（不参与租户隔离），直查即可；软删节点不再提供标题
            return SoftDelete::apply(Db::name('menu'))
                ->whereIn('node', $slugs)
                ->column('title', 'node');
        } catch (Throwable) {
            // 取不到标题不影响流水本身，退回 slug 展示
            return [];
        }
    }

    /**
     * 节点 slug 归一：去空、去重、转字符串。
     *
     * @param array<int|string,mixed> $nodes
     * @return list<string>
     */
    private static function slugs(array $nodes): array
    {
        $out = [];
        foreach ($nodes as $node) {
            $slug = trim((string)$node);
            if ($slug !== '' && !in_array($slug, $out, true)) {
                $out[] = $slug;
            }
        }

        return $out;
    }

    /**
     * 资源 ID 归一：去空、去重，保留原始字符串形态（业务 ID 可能是非数字）。
     *
     * @param array<int|string,mixed> $ids
     * @return list<string>
     */
    private static function ids(array $ids): array
    {
        $out = [];
        foreach ($ids as $id) {
            $id = trim((string)$id);
            if ($id !== '' && !in_array($id, $out, true)) {
                $out[] = $id;
            }
        }

        return $out;
    }

    /** 关联请求链路：与 `sys_log.trace_id` 同源，可在两处互查同一次操作 */
    private static function traceId(): string
    {
        try {
            $request = function_exists('request') ? request() : null;

            return self::cut((string)($request->traceId ?? ''), self::LEN_TRACE);
        } catch (Throwable) {
            return '';
        }
    }

    private static function cut(string $value, int $length): string
    {
        return mb_substr($value, 0, $length);
    }
}
