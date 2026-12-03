<?php

declare(strict_types=1);

namespace plugin\cccms\app\logic;

use plugin\cccms\support\DataScope;
use plugin\cccms\support\input\TrackEventInput;
use plugin\cccms\support\UserContext;
use think\facade\Db;
use Webman\Http\Request;

/**
 * 业务埋点（谁在用、点了什么、错在哪）。
 *
 * 与 `LogLogic` 的分工：
 *   - `LogLogic` / `OperationLog`：**审计**视角。谁在什么时候改了什么，逐条可核对、
 *     防篡改（链式哈希）。回答的是「这笔数据是谁动的」。
 *   - `TrackLogic`：**产品**视角。哪些菜单没人进、哪个按钮点下去就报错、前端异常率多少。
 *     回答的是「功能有没有人用、卡在哪」。可丢、可采样、不参与哈希链。
 *
 * 写入走 `Db::name()->insertAll()`（批量一条 SQL）：埋点不该为每条事件付一次
 * 链锁事务的代价。埋点不建模型、不挂数据权限作用域，避免一个「统计」把整套规则带进来。
 */
final class TrackLogic
{
    public const TABLE = 'track_event';

    /** 统计回看天数上限：再长只是把扫描放大，产品侧不看这么远的明细 */
    private const MAX_DAYS = 90;

    /** 单次统计最多返回多少条 TOP 记录 */
    private const TOP_LIMIT = 20;

    /** 未访问菜单最多列出多少个（按 sort 取前 N，够定位问题即可） */
    private const UNUSED_LIMIT = 50;

    /**
     * 批量写入一批事件，返回实际写入条数。
     *
     * 调用方已经做过清洗（`TrackEventInput`），这里只补齐服务端上下文：
     * 用户 / 租户 / 链路 ID / 会话 ID。写入失败**不抛异常** —— 埋点是可丢数据，
     * 让一次埋点失败把业务接口打成 500 是不可接受的。
     */
    public static function record(TrackEventInput $input, Request $request): int
    {
        if ($input->events === []) {
            return 0;
        }

        // 走 DataScope::currentUser() 而不是 $request->user：后者是中间件挂上的动态属性，
        // 静态分析看不到它的真实类型，写 nullsafe 会被判成"永远非空"。
        $user = DataScope::currentUser();
        $userId = $user instanceof UserContext ? $user->id : 0;
        $traceId = mb_substr((string)($request->traceId ?? ''), 0, 32);
        $sessionId = mb_substr((string)($request->sessionId ?? ''), 0, 32);
        $now = date('Y-m-d H:i:s');

        $rows = [];
        foreach ($input->events as $event) {
            $rows[] = [
                'user_id'     => $userId,
                'event'       => $event['event'],
                'path'        => $event['path'],
                'target'      => $event['target'],
                'value'       => $event['value'],
                'status'      => $event['status'],
                'extra'       => $event['extra'],
                'trace_id'    => $traceId,
                'session_id'  => $sessionId,
                'create_time' => $now,
            ];
        }

        try {
            Db::name(self::TABLE)->insertAll($rows);
        } catch (\Throwable $e) {
            \support\Log::warning('track write failed: ' . $e->getMessage());

            return 0;
        }

        return count($rows);
    }

    /**
     * 聚合统计（供「操作日志 → 业务埋点」面板）。
     *
     * @param int $days 回看天数（1 ~ 90）
     * @return array{
     *   days:int,since:string,
     *   overview:array{total:int,events:int,users:int,errors:int,error_rate:float},
     *   events:list<array{event:string,total:int,users:int}>,
     *   top_paths:list<array{path:string,title:string,total:int,users:int}>,
     *   daily:list<array{day:string,total:int,errors:int}>,
     *   unused_menus:list<array{path:string,title:string}>
     * }
     */
    public static function stats(int $days = 7): array
    {
        $days = max(1, min(self::MAX_DAYS, $days));
        $since = date('Y-m-d H:i:s', strtotime('-' . $days . ' days'));

        $base = static fn () => Db::name(self::TABLE)
            ->where('create_time', '>=', $since);

        $total = (int)$base()->count();
        $errors = (int)$base()->where('status', 0)->count();

        $events = [];
        foreach (
            $base()->field('event, COUNT(*) AS total, COUNT(DISTINCT user_id) AS users')
                ->group('event')
                ->order('total', 'desc')
                ->limit(self::TOP_LIMIT)
                ->select()->toArray() as $row
        ) {
            $events[] = [
                'event' => (string)$row['event'],
                'total' => (int)$row['total'],
                'users' => (int)$row['users'],
            ];
        }

        $titles = self::menuTitles();
        $topPaths = [];
        foreach (
            $base()->where('event', 'menu_view')
                ->field('path, COUNT(*) AS total, COUNT(DISTINCT user_id) AS users')
                ->group('path')
                ->order('total', 'desc')
                ->limit(self::TOP_LIMIT)
                ->select()->toArray() as $row
        ) {
            $path = (string)$row['path'];
            $topPaths[] = [
                'path'  => $path,
                'title' => $titles[$path] ?? '',
                'total' => (int)$row['total'],
                'users' => (int)$row['users'],
            ];
        }

        // 按天聚合用 SQL 完成（7~90 天的行数可能有几十万，读回 PHP 再分组没有意义）
        $daily = [];
        foreach (
            $base()->field('DATE(create_time) AS day, COUNT(*) AS total, SUM(status = 0) AS errors')
                ->group('day')
                ->order('day', 'asc')
                ->select()->toArray() as $row
        ) {
            $daily[] = [
                'day'    => (string)$row['day'],
                'total'  => (int)$row['total'],
                'errors' => (int)$row['errors'],
            ];
        }

        $visited = array_column($topPaths, 'path');
        // TOP 只取前 N，判断「没人用」必须用全量 distinct，不能只看 top_paths
        foreach ($base()->where('event', 'menu_view')->group('target')->column('target') as $target) {
            $visited[] = (string)$target;
        }

        return [
            'days'         => $days,
            'since'        => $since,
            'overview'     => [
                'total'      => $total,
                'events'     => count($events),
                'users'      => count($base()->where('user_id', '>', 0)->group('user_id')->column('user_id')),
                'errors'     => $errors,
                'error_rate' => $total > 0 ? round($errors / $total * 100, 2) : 0.0,
            ],
            'events'       => $events,
            'top_paths'    => $topPaths,
            'daily'        => $daily,
            'unused_menus' => self::unusedMenus(array_unique($visited)),
        ];
    }

    /**
     * 菜单 path => 标题（用于给统计里的 path 补人话）。
     *
     * @return array<string,string>
     */
    private static function menuTitles(): array
    {
        $titles = [];
        $rows = Db::name('menu')
            ->where('type', 2)
            ->where('path', '<>', '')
            ->whereNull('delete_time')
            ->field('path,title')
            ->select()->toArray();

        foreach ($rows as $row) {
            $titles[(string)$row['path']] = (string)$row['title'];
        }

        return $titles;
    }

    /**
     * 统计窗口内**一次都没被访问**的菜单（产品侧最关心的问题：哪个菜单没人用）。
     *
     * @param list<string> $visited 已访问过的菜单 path
     * @return list<array{path:string,title:string}>
     */
    private static function unusedMenus(array $visited): array
    {
        $seen = array_flip($visited);
        $out = [];

        foreach (self::menuTitles() as $path => $title) {
            if ($path === '' || isset($seen[$path])) {
                continue;
            }
            $out[] = ['path' => $path, 'title' => $title];
            if (count($out) >= self::UNUSED_LIMIT) {
                break;
            }
        }

        return $out;
    }
}
