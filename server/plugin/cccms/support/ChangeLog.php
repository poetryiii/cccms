<?php

declare(strict_types=1);

namespace plugin\cccms\support;

use plugin\cccms\app\model\ChangeLog as ChangeLogModel;
use Throwable;

/**
 * 业务变更事实的记录器（改前 / 改后 / 差异 / 理由）。
 *
 * ## 与操作日志的分工
 *
 * `sys_log` 答「谁点了什么」：一次保存一条，记请求参数与响应。它答不出
 * 「这条订单改了 7 次，每次改了哪个字段」—— 请求体是**改后**的模样，改前
 * 的样子从来没落过盘。本类补的就是这一块：**按字段**记差异。
 *
 * ## 三条使用约束
 *
 *   1. **显式调用，默认不记**：只在关键资源（钱、权限、别人看得见的状态）上记。
 *      全站都记等于把写请求拖慢一倍，表也会膨胀到没人愿意查。
 *   2. **只记变化的字段**：整行快照在字段多、变更少的场景下纯属浪费，
 *      查询时还得逐列比对；差异在写入时算好，读的时候直接用。
 *   3. **写失败不阻断业务**：审计是旁路，数据库抖动不该让一次正常保存失败；
 *      失败会 `Degradation::mark()` 留痕（见 `RoleGrantRecorder` 的同一取舍）。
 *
 * ## 凭据字段一律脱敏
 *
 * `password` / `secret` / `token` 这类列即使真的变了，也不能把值写进流水 ——
 * 流水是长期保留、可被更多人查看的表。脱敏在**写入前**做（`sanitize()`），
 * 不是查询时做。
 */
final class ChangeLog
{
    public const ACTION_CREATE = 'create';

    public const ACTION_UPDATE = 'update';

    public const ACTION_DELETE = 'delete';

    /** 脱敏后的占位值 */
    public const REDACTED = '***';

    /** 永远不进流水的列：主键与三个时间戳（时间戳由数据库维护，不是业务事实） */
    private const IGNORE_DEFAULT = ['id', 'create_time', 'update_time', 'delete_time'];

    /**
     * 凭据类列名（按列名包含匹配，大小写不敏感）。
     *
     * 用包含匹配而不是精确列名：`password_hash` / `smtp_password` / `app_secret`
     * 这类命名各模块不统一，漏一个就是一次明文泄露，宁可多脱敏。
     */
    private const SECRET_KEYS = ['password', 'passwd', 'secret', 'token', 'private_key', 'credential', 'salt'];

    /**
     * 记一条变更事实。
     *
     * @param string              $resource   资源类型（业务标识，如 `cccms:dict_item`）
     * @param int                 $resourceId 资源 ID；批量操作传 0
     * @param string              $action     create / update / delete
     * @param array<string,mixed> $before     改前（新建传空数组）
     * @param array<string,mixed> $after      改后（删除传空数组）
     * @param array{key?:string,reason?:string,extra_ignore?:array<int,string>,force?:bool} $options
     *        `key` 是资源名快照（改名/删除后仍可读），`reason` 是变更理由，
     *        `extra_ignore` 补几个本资源特有、不该记的列，
     *        `force` 脱敏后两侧相同也要落一条（凭据轮换：值不可见，但必须留痕）
     * @return int|null 写入的流水 ID；无实际差异（update）或写入失败时返回 null
     */
    public static function record(
        string $resource,
        int $resourceId,
        string $action,
        array $before = [],
        array $after = [],
        array $options = []
    ): ?int {
        $action = strtolower(trim($action));
        if (!in_array($action, [self::ACTION_CREATE, self::ACTION_UPDATE, self::ACTION_DELETE], true)) {
            // 传错动作是开发期错误，直接抛：静默吞掉会写出一批无法解释的流水
            throw new ApiException(I18n::t('change_log.action_invalid', ['action' => $action]), ErrorCode::PARAM_INVALID);
        }

        $ignore = array_merge(self::IGNORE_DEFAULT, $options['extra_ignore'] ?? []);

        $beforeRow = self::sanitize($before, $ignore);
        $afterRow  = self::sanitize($after, $ignore);

        $changedBefore = null;
        $changedAfter  = null;
        if ($action === self::ACTION_UPDATE) {
            $changedBefore = [];
            $changedAfter  = [];
            foreach (self::diff($beforeRow, $afterRow) as $field => $pair) {
                $changedBefore[$field] = $pair['before'];
                $changedAfter[$field]  = $pair['after'];
            }
            if ($changedBefore === []) {
                if (empty($options['force'])) {
                    return null;   // 一个字都没改，不制造噪音
                }
                // force：值被脱敏成占位符后两侧相同，但调用方明确知道「凭据被轮换了」。
                // 这种情况下「记一条看不出值的改动」比「什么都不记」更符合审计诉求。
                $changedBefore = $beforeRow ?: null;
                $changedAfter  = $afterRow ?: null;
            }
        } elseif ($action === self::ACTION_CREATE) {
            $changedAfter = $afterRow ?: null;
        } else {
            $changedBefore = $beforeRow ?: null;
        }

        $user = DataScope::currentUser();

        try {
            $model = ChangeLogModel::create([
                'resource' => mb_substr($resource, 0, 64),
                'resource_id' => max(0, $resourceId),
                'resource_key' => mb_substr((string)($options['key'] ?? ''), 0, 128),
                'action' => $action,
                'before_value' => $changedBefore,
                'after_value' => $changedAfter,
                'reason' => mb_substr((string)($options['reason'] ?? ''), 0, 255),
                'operator_id' => $user?->id ?? 0,
                'operator_name' => mb_substr((string)($user?->username ?? ''), 0, 64),
                'trace_id' => Tracing\Tracer::traceId(),
            ]);

            return (int)$model->id;
        } catch (Throwable $e) {
            // 审计是旁路：写不进去也不能让业务保存失败，但要能被健康检查看到
            Degradation::mark('change_log', 'write: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * 按资源看时间线（序号 37）：最近在前。
     *
     * @return array<int,array<string,mixed>>
     */
    public static function timeline(string $resource, int $resourceId, int $limit = 50): array
    {
        $rows = ChangeLogModel::where('resource', $resource)
            ->where('resource_id', $resourceId)
            ->order('id', 'desc')
            ->limit(max(1, min(200, $limit)))
            ->select()
            ->toArray();

        $items = [];
        foreach ($rows as $row) {
            $before = is_array($row['before_value'] ?? null) ? $row['before_value'] : [];
            $after  = is_array($row['after_value'] ?? null) ? $row['after_value'] : [];

            // 统一成「字段 => 改前/改后」：新建只有改后、删除只有改前，前端不必分三套渲染
            $fields = [];
            foreach (array_unique(array_merge(array_keys($before), array_keys($after))) as $field) {
                $fields[] = [
                    'field' => (string)$field,
                    'before' => $before[$field] ?? null,
                    'after' => $after[$field] ?? null,
                ];
            }

            $items[] = [
                'id' => (int)$row['id'],
                'action' => (string)$row['action'],
                'key' => (string)($row['resource_key'] ?? ''),
                'reason' => (string)($row['reason'] ?? ''),
                'operator_id' => (int)($row['operator_id'] ?? 0),
                'operator_name' => (string)($row['operator_name'] ?? ''),
                'trace_id' => (string)($row['trace_id'] ?? ''),
                'create_time' => (string)($row['create_time'] ?? ''),
                'fields' => $fields,
            ];
        }

        return $items;
    }

    /**
     * 逐字段差异（纯函数，便于测试与非数据库场景复用）。
     *
     * 只返回**值真的变了**的字段：新增字段算变化，消失的字段也算（改前有、改后没有）。
     *
     * @param array<string,mixed> $before
     * @param array<string,mixed> $after
     * @return array<string,array{before:mixed,after:mixed}>
     */
    public static function diff(array $before, array $after): array
    {
        $diff = [];
        foreach (array_unique(array_merge(array_keys($before), array_keys($after))) as $field) {
            $old = $before[$field] ?? null;
            $new = $after[$field] ?? null;
            // 宽松比较：`1` 与 `'1'` 是同一个值（数据库读回来的类型与表单提交的不一致）
            if ($old == $new) {
                continue;
            }
            $diff[(string)$field] = ['before' => $old, 'after' => $new];
        }

        return $diff;
    }

    /**
     * 清理待落库的一行：去掉忽略列、脱敏凭据列。
     *
     * @param array<string,mixed> $row
     * @param array<int,string>   $ignore
     * @return array<string,mixed>
     */
    public static function sanitize(array $row, array $ignore = []): array
    {
        $ignore = array_merge(self::IGNORE_DEFAULT, $ignore);

        $clean = [];
        foreach ($row as $field => $value) {
            $field = (string)$field;
            if (in_array($field, $ignore, true)) {
                continue;
            }
            if (self::isSecret($field)) {
                $clean[$field] = $value === null || $value === '' ? null : self::REDACTED;
                continue;
            }
            $clean[$field] = is_scalar($value) || $value === null ? $value : (string)json_encode($value, JSON_UNESCAPED_UNICODE);
        }

        return $clean;
    }

    private static function isSecret(string $field): bool
    {
        $field = strtolower($field);
        foreach (self::SECRET_KEYS as $needle) {
            if (str_contains($field, $needle)) {
                return true;
            }
        }

        return false;
    }
}
