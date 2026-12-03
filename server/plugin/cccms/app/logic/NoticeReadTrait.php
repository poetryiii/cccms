<?php

declare(strict_types=1);

namespace plugin\cccms\app\logic;

use plugin\cccms\app\model\Notice;
use plugin\cccms\app\model\NoticeRead;
use plugin\cccms\app\model\NoticeTarget;
use plugin\cccms\support\ApiException;
use plugin\cccms\support\AuthService;
use plugin\cccms\support\ErrorCode;
use plugin\cccms\support\I18n;
use plugin\cccms\support\PageQuery;
use think\db\BaseQuery;
use think\db\Raw;
use think\facade\Db;

/**
 * 通知：订阅侧读取（我的通知、未读数、已读标记）。
 *
 * 「可见范围」是这里的唯一判定：公告按目标范围展开、通知按人/部门/角色命中，
 * 任何绕过 `visible()` 的查询都会让用户看到不该看的通知。
 *
 * 由 `NoticeLogic` 组合。
 */
trait NoticeReadTrait
{
    /**
     * 我的消息分页（已发布 + 未过期 + 投放给我）
     *
     * @param array<string, mixed> $params
     * @return array{list: list<array<string, mixed>>, total: int}
     */
    public static function myPaginate(int $userId, array $params): array
    {
        $query = self::visible($userId);
        if (!empty($params['only_unread'])) {
            // 子查询代替「把已读 id 全拉进 PHP」：用户已读上千条时不再传输/拼接大数组
            $query->whereNotIn('id', self::readSubQuery($userId));
        }

        $result = PageQuery::paginate($query->order('level', 'desc')->order('id', 'desc'), $params);
        $rows   = $result['list'];

        // 标记已读状态（一次查询，避免逐行查库）
        $ids     = array_map('intval', array_column($rows, 'id'));
        $readIds = $ids === []
            ? []
            : array_map('intval', NoticeRead::where('user_id', $userId)->whereIn('notice_id', $ids)->column('notice_id'));
        foreach ($rows as &$row) {
            $row['is_read'] = in_array((int)$row['id'], $readIds, true);
        }
        unset($row);

        return ['total' => $result['total'], 'list' => $rows];
    }

    /** 未读数量（顶栏角标） */
    public static function unreadCount(int $userId): int
    {
        // 一条 COUNT 完成「可见 - 已读」：原来的写法要把全部可见 id 与已读 id 拉进 PHP 求差集，
        // 公告上千条时每次顶栏刷新都要传输上万个整数
        return self::visible($userId)
            ->whereNotIn('id', self::readSubQuery($userId))
            ->count();
    }

    /**
     * 「该用户已读公告」子查询，供 `whereNotIn` 使用。
     *
     * 只约束当前用户，可见性由外层 `visible()` 决定；
     * 已过期 / 已删除公告的已读记录不会影响外层结果。
     */
    private static function readSubQuery(int $userId): callable
    {
        return static function ($query) use ($userId): void {
            $query->name('notice_read')->where('user_id', $userId)->field('notice_id');
        };
    }

    public static function markRead(int $userId, int $noticeId): void
    {
        $notice = self::visible($userId)->where('id', $noticeId)->find();
        if (!$notice) {
            throw new ApiException(I18n::t('notice.not_found_or_expired'), ErrorCode::NOT_FOUND);
        }

        // 影响行数决定是否 +1：并发 / 双击时只有真正插入的那次计数。
        // 两条语句必须同事务：「已读记录写了、read_count 没加」会让回执报表与未读角标长期漂移，
        // 而且这种偏差没有任何日志能对上，只能靠肉眼发现
        Db::transaction(static function () use ($noticeId, $userId): void {
            if (self::insertRead($noticeId, $userId) > 0) {
                Notice::where('id', $noticeId)->inc('read_count')->update();
            }
        });
    }

    /** 全部标记已读 */
    public static function markAllRead(int $userId): int
    {
        $ids = array_map('intval', self::visible($userId)->column('id'));
        if ($ids === []) {
            return 0;
        }

        $read = array_map('intval', NoticeRead::where('user_id', $userId)->whereIn('notice_id', $ids)->column('notice_id'));
        $todo = array_values(array_diff($ids, $read));
        if ($todo === []) {
            return 0;
        }

        // 插入与计数同事务：批量已读一次要改几十上百行，中途失败的概率比单条高得多
        return (int)Db::transaction(static function () use ($todo, $userId): int {
            // 一条多值 upsert 完成整批：逐条插入在 1000 条未读时就是 1000 次往返
            $inserted = self::insertReads($todo, $userId);

            if ($inserted > 0) {
                // 并发下可能有别的请求同时插入了几条，这里按整批 +1 计数；
                // 极端情况下 read_count 会略高于实际人数，换来的是「不再 N 次往返」
                Notice::whereIn('id', $todo)->inc('read_count')->update();
            }

            return $inserted;
        });
    }

    /**
     * 插入一条已读记录，返回 1 = 本次真正写入，0 = 已存在（含并发写入）。
     */
    private static function insertRead(int $noticeId, int $userId): int
    {
        return self::insertReads([$noticeId], $userId);
    }

    /**
     * 批量写入已读记录（一条多值 upsert），返回本次真正新增的行数。
     *
     * 唯一键 `uk_notice_user(notice_id, user_id)` 保证幂等：命中时 `id = id` 不做任何改动，
     * MySQL 对「命中但未改动」返回 0 行，因此返回值天然等于新增条数，`read_count` 只加新增的那些。
     *   - 不用 `REPLACE`：它会先删后插，把首次已读时间覆盖成本次时间；
     *   - 不用「先查后插」：并发下照样会撞唯一键，也没有减少往返。
     *
     * @param array<int,int> $noticeIds
     */
    private static function insertReads(array $noticeIds, int $userId): int
    {
        if ($noticeIds === []) {
            return 0;
        }

        $now  = date('Y-m-d H:i:s');
        $rows = [];
        foreach ($noticeIds as $noticeId) {
            $rows[] = [
                'notice_id' => $noticeId,
                'user_id'   => $userId,
                'read_time' => $now,
            ];
        }

        return (int)Db::name('notice_read')
            ->duplicate(['id' => new Raw('`id`')])
            ->insertAll($rows);
    }

    /** 该用户可见的公告（已发布 + 未过期 + 投放给他） */
    private static function visible(int $userId): BaseQuery
    {
        $now = date('Y-m-d H:i:s');

        $query = Notice::newScopedQuery()
            ->where('status', 1)
            ->where(function ($query) use ($now): void {
                $query->whereNull('publish_at')->whereOr('publish_at', '<=', $now);
            })
            ->where(function ($query) use ($now): void {
                $query->whereNull('expire_at')->whereOr('expire_at', '>', $now);
            });

        // 定向投放：scope=0 对所有人可见；scope!=0 只对命中的目标可见
        $targetIds = self::targetedNoticeIds($userId);
        $query->where(function ($query) use ($targetIds): void {
            $query->where('scope', 0);
            if ($targetIds !== []) {
                $query->whereOr('id', 'in', $targetIds);
            }
        });

        return $query;
    }

    /**
     * 当前用户命中的「定向投放」公告 id（scope != 0）。
     *
     * @return array<int, int|string>
     */
    private static function targetedNoticeIds(int $userId): array
    {
        $ids = [];

        // 指定用户
        $ids = array_merge($ids, NoticeTarget::where('target_type', 'user')->where('target_id', $userId)->column('notice_id'));

        // 指定角色（有效角色 = 直连 + 祖先，与鉴权同口径）
        $roleIds = AuthService::effectiveRoleIds($userId);
        if ($roleIds !== []) {
            $ids = array_merge($ids, NoticeTarget::where('target_type', 'role')->whereIn('target_id', $roleIds)->column('notice_id'));
        }

        // 指定部门（含下级）
        $deptIds = self::userDeptSubtree($userId);
        if ($deptIds !== []) {
            $ids = array_merge($ids, NoticeTarget::where('target_type', 'dept')->whereIn('target_id', $deptIds)->column('notice_id'));
        }

        return array_values(array_unique(array_map('intval', $ids)));
    }
}
