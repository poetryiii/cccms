<?php

declare(strict_types=1);

namespace plugin\cccms\support;

use think\facade\Db;
use Throwable;

/**
 * 作用域授权（序号 18）与到期回收（序号 32）。
 *
 * ## 为什么要这张表
 *
 * `sys_user_role` 只记「拥有哪些角色」，而角色上的数据档位是全局的：给某人
 * 「部门主管」角色，他在所有部门都成了主管。现实里同一个人常常是
 * 「A 部门主管、B 部门组员」—— 这需要把**授权**与**人事归属**分开：
 *   - `sys_user_dept` = 他在哪些部门上班（人事事实）；
 *   - 本表 = 他以某个角色管哪些部门（授权事实，可带期限）。
 * 读数据范围时取并集，没有授权记录的人结果与以前完全一致。
 *
 * ## 「到期」与「收回」走同一个判定
 *
 * 生效条件只有一个：`revoked_at IS NULL` + 已到 `valid_from` + 未过 `valid_to`。
 * 到期任务做的事就是把过期行的 `revoked_at` 打上（并写 `revoke_reason`），
 * 于是「手动收回」和「自然到期」在下游看来是同一种状态，不会出现两套判断。
 *
 * ## 授权事实要留痕
 *
 * 每次授予 / 改期 / 收回都写 `sys_change_log`（改前改后 + 理由 + 授予人），
 * 与字典项、配置走同一套；到期是系统动作，只写 `revoke_reason`，不刷流水。
 */
final class RoleScope
{
    private const TABLE = 'role_scope';

    /** 到期回收时写入的原因，与手动收回区分开 */
    public const EXPIRE_REASON = '到期自动回收';

    /**
     * 授予（或改期）：同一 (用户, 角色, 部门) 只有一行。
     *
     * 复用的好处是「延长一次临时授权」不会在库里留下两条互相矛盾的记录，
     * 也不会让「到底以哪一行为准」变成需要看 create_time 的问题。
     *
     * @param string|null $validFrom 生效开始（`Y-m-d` 或 `Y-m-d H:i:s`；null = 立即）
     * @param string|null $validTo   生效截止（null = 长期）
     * @return array<string,mixed> 落库后的行
     */
    public static function grant(
        int $userId,
        int $roleId,
        int $deptId,
        ?string $validFrom = null,
        ?string $validTo = null,
        string $reason = ''
    ): array {
        self::assertExists('user', $userId);
        self::assertExists('role', $roleId);
        self::assertExists('dept', $deptId);

        // 用户没这个角色时，作用域授权读数据范围时不会生效（mergeDeptIds 只看持有角色），
        // 静默存下去会变成「授权成功但什么也没发生」，不如当场说清
        if (Db::name('user_role')->where('user_id', $userId)->where('role_id', $roleId)->count() === 0) {
            throw new ApiException(I18n::t('role_scope.role_not_held'), ErrorCode::PARAM_INVALID);
        }

        $from = self::normalizeTime($validFrom, false);
        $to   = self::normalizeTime($validTo, true);
        if ($to !== null && $from !== null && $to <= $from) {
            throw new ApiException(I18n::t('role_scope.period_invalid'), ErrorCode::PARAM_INVALID);
        }
        if ($to !== null && $to <= date('Y-m-d H:i:s')) {
            // 授一个「已经过期」的权限，用户看到权限却没生效，是最难解释的支持工单
            throw new ApiException(I18n::t('role_scope.period_expired'), ErrorCode::PARAM_INVALID);
        }

        $operator = DataScope::currentUser();
        $key      = self::keyOf($userId, $roleId, $deptId);

        $existing = Db::name(self::TABLE)
            ->where('user_id', $userId)
            ->where('role_id', $roleId)
            ->where('dept_id', $deptId)
            ->find();

        if ($existing) {
            $before = [
                'valid_from' => $existing['valid_from'],
                'valid_to' => $existing['valid_to'],
                'revoked_at' => $existing['revoked_at'],
            ];
            Db::name(self::TABLE)->where('id', (int)$existing['id'])->update([
                'valid_from' => $from,
                'valid_to' => $to,
                'revoked_at' => null,
                'revoke_reason' => '',
                'reason' => mb_substr($reason, 0, 255),
                'granted_by' => $operator?->id ?? 0,
                'granted_by_name' => mb_substr((string)($operator?->username ?? ''), 0, 64),
                'update_time' => date('Y-m-d H:i:s'),
            ]);
            $id = (int)$existing['id'];
            ChangeLog::record('cccms:role_scope', $id, ChangeLog::ACTION_UPDATE, $before, [
                'valid_from' => $from,
                'valid_to' => $to,
                'revoked_at' => null,
            ], ['key' => $key, 'reason' => $reason]);
        } else {
            $id = (int)Db::name(self::TABLE)->insertGetId([
                'user_id' => $userId,
                'role_id' => $roleId,
                'dept_id' => $deptId,
                'valid_from' => $from,
                'valid_to' => $to,
                'reason' => mb_substr($reason, 0, 255),
                'granted_by' => $operator?->id ?? 0,
                'granted_by_name' => mb_substr((string)($operator?->username ?? ''), 0, 64),
                'create_time' => date('Y-m-d H:i:s'),
                'update_time' => date('Y-m-d H:i:s'),
            ]);
            ChangeLog::record('cccms:role_scope', $id, ChangeLog::ACTION_CREATE, [], [
                'user_id' => $userId,
                'role_id' => $roleId,
                'dept_id' => $deptId,
                'valid_from' => $from,
                'valid_to' => $to,
            ], ['key' => $key, 'reason' => $reason]);
        }

        return (array)Db::name(self::TABLE)->where('id', $id)->find();
    }

    /** 手动收回（幂等：已收回的直接返回，不重复写流水） */
    public static function revoke(int $id, string $reason = ''): void
    {
        $row = Db::name(self::TABLE)->where('id', $id)->find();
        if (!$row) {
            throw new ApiException(I18n::t('role_scope.not_found'), ErrorCode::NOT_FOUND);
        }
        if ($row['revoked_at'] !== null && $row['revoked_at'] !== '') {
            return;
        }

        $now = date('Y-m-d H:i:s');
        Db::name(self::TABLE)->where('id', $id)->update([
            'revoked_at' => $now,
            'revoke_reason' => mb_substr($reason !== '' ? $reason : I18n::t('role_scope.revoked_manual'), 0, 255),
            'update_time' => $now,
        ]);

        ChangeLog::record('cccms:role_scope', $id, ChangeLog::ACTION_UPDATE,
            ['revoked_at' => null],
            ['revoked_at' => $now],
            [
                'key' => self::keyOf((int)$row['user_id'], (int)$row['role_id'], (int)$row['dept_id']),
                'reason' => $reason !== '' ? $reason : I18n::t('role_scope.revoked_manual'),
            ]
        );
    }

    /**
     * 某人的作用域授权（默认只列生效中的）。
     *
     * @return array<int,array<string,mixed>>
     */
    public static function listByUser(int $userId, bool $includeInactive = false): array
    {
        $query = Db::name(self::TABLE)->where('user_id', $userId);
        if (!$includeInactive) {
            self::applyActive($query);
        }

        $rows = $query->order('id', 'desc')->select()->toArray();

        // 生效状态给前端直接用，别让页面各自抄一遍时间比较
        $now = date('Y-m-d H:i:s');
        foreach ($rows as &$row) {
            $row['active'] = self::isActive($row, $now);
            $row['expired'] = $row['valid_to'] !== null && $row['valid_to'] !== '' && (string)$row['valid_to'] <= $now;
        }
        unset($row);

        return $rows;
    }

    /**
     * 生效中的作用域部门（去重）。
     *
     * @return array<int,int>
     */
    public static function deptIds(int $userId, ?int $roleId = null): array
    {
        $query = Db::name(self::TABLE)->where('user_id', $userId);
        self::applyActive($query);
        if ($roleId !== null) {
            $query->where('role_id', $roleId);
        }

        return array_values(array_unique(array_map('intval', $query->column('dept_id'))));
    }

    /**
     * 把作用域部门并进「我的部门」（`DataScope` 计划构建时调用）。
     *
     * 用 try/catch 包住是刻意的：这段代码在**每次请求的鉴权路径**上，
     * 一旦表没迁移 / 查询出错就把整个后台带崩，比少几个部门严重得多。
     * 出错时退回纯任职部门，与没有该功能时的行为一致。
     *
     * 只认「用户确实还持有该角色」的授权：角色被收回后，作用域授权不该继续给范围。
     *
     * @param array<int,int> $base 任职部门
     * @return array<int,int>
     */
    public static function mergeDeptIds(int $userId, array $base): array
    {
        try {
            $roleIds = array_map('intval', Db::name('user_role')->where('user_id', $userId)->column('role_id'));
            if ($roleIds === []) {
                return $base;
            }

            $query = Db::name(self::TABLE)
                ->where('user_id', $userId)
                ->whereIn('role_id', $roleIds);
            self::applyActive($query);

            $extra = array_map('intval', $query->column('dept_id'));

            return array_values(array_unique(array_merge($base, $extra)));
        } catch (Throwable $e) {
            Degradation::mark('role_scope', 'mergeDeptIds: ' . $e->getMessage());

            return $base;
        }
    }

    /**
     * 到期回收：把过期未收回的授权标记为已收回。
     *
     * 只标 `revoked_at`，不删行 —— 授权历史要能回答「他曾经管过哪些部门」。
     *
     * @return int 本次回收的条数
     */
    public static function expire(?string $now = null): int
    {
        $now = $now ?? date('Y-m-d H:i:s');

        $count = Db::name(self::TABLE)
            ->where('revoked_at', null)
            ->whereNotNull('valid_to')
            ->where('valid_to', '<=', $now)
            ->update([
                'revoked_at' => $now,
                'revoke_reason' => self::EXPIRE_REASON,
                'update_time' => $now,
            ]);

        return (int)$count;
    }

    /** 生效判定：未收回 + 已到生效时间 + 未过截止时间 */
    public static function isActive(array $row, string $now): bool
    {
        if (($row['revoked_at'] ?? null) !== null && (string)$row['revoked_at'] !== '') {
            return false;
        }
        if (($row['valid_from'] ?? null) !== null && (string)$row['valid_from'] !== '' && (string)$row['valid_from'] > $now) {
            return false;
        }
        if (($row['valid_to'] ?? null) !== null && (string)$row['valid_to'] !== '' && (string)$row['valid_to'] <= $now) {
            return false;
        }

        return true;
    }

    /** 追加「生效中」条件（与 `isActive()` 同一口径，只是下推到 SQL） */
    private static function applyActive($query): void
    {
        $now = date('Y-m-d H:i:s');
        $query->whereNull('revoked_at')
            ->where(static function ($q) use ($now): void {
                $q->whereNull('valid_from')->whereOr('valid_from', '<=', $now);
            })
            ->where(static function ($q) use ($now): void {
                $q->whereNull('valid_to')->whereOr('valid_to', '>', $now);
            });
    }

    /** 变更流水的资源名：`user:12 role:3 dept:7`，不依赖任何名字快照 */
    private static function keyOf(int $userId, int $roleId, int $deptId): string
    {
        return sprintf('user:%d role:%d dept:%d', $userId, $roleId, $deptId);
    }

    /** 授权目标必须真实存在（部门/角色/用户被删掉后不该还能被授权） */
    private static function assertExists(string $table, int $id): void
    {
        if ($id <= 0 || Db::name($table)->where('id', $id)->count() === 0) {
            throw new ApiException(I18n::t('role_scope.target_missing', ['table' => $table, 'id' => $id]), ErrorCode::PARAM_INVALID);
        }
    }

    /**
     * 时间规范化：`Y-m-d` 补成当天边界（截止日含当天），空串视作「不设限」。
     */
    private static function normalizeTime(?string $value, bool $endOfDay): ?string
    {
        $value = trim((string)$value);
        if ($value === '') {
            return null;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
            return $value . ($endOfDay ? ' 23:59:59' : ' 00:00:00');
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(:\d{2})?$/', $value) === 1) {
            return strlen($value) === 16 ? $value . ':00' : $value;
        }

        throw new ApiException(I18n::t('role_scope.time_invalid', ['value' => $value]), ErrorCode::PARAM_INVALID);
    }

}
