<?php

declare(strict_types=1);

namespace plugin\cccms\support;

use think\db\BaseQuery;

/**
 * 列表分页的唯一执行入口：`count()` + `page()` + `select()`。
 *
 * 此前 11 个 Logic 各写一遍这三行，口径靠人记：
 *   - 有的忘了 `PageInput::of()`，直接把 `limit` 透传给 SQL；
 *   - 有的把 `count()` 写在排序之后（无害但多余），有的写在之前；
 *   - 返回结构有人给 `['total','list']`，有人顺手多塞一个字段。
 *
 * 用法（排序 / 字段裁剪在调用前设置，`count()` 不受它们影响）：
 *
 * ```php
 * SortInput::apply($query, $params, self::SORTABLE);
 * return PageQuery::paginate($query, $params);
 * ```
 *
 * ## 大表（序号 83）
 *
 *   - **禁止全字段查询**：宽表（日志 / 明细流水）在调用前用 `field()` / `withoutField()`
 *     裁掉列表不展示的重字段（`params` / `result` / `ua` 这类），详情再按 id 取全文；
 *   - **深分页改游标**：`page` 很大时 `LIMIT offset, n` 会先扫过 offset 行。
 *     大表列表传 `$maxOffset`，超过就明确报错引导改用 {@see CursorPage}；
 *     统计不要用本类，走各模块的按天汇总表。
 */
final class PageQuery
{
    /**
     * @param  BaseQuery            $query        已带好 where / order / field 的查询对象
     * @param  array<string,mixed>  $params       原始请求参数（读 page / limit）
     * @param  int                  $defaultLimit 未传 limit 时的页大小（各模块可不同，上限仍是 MAX_LIMIT）
     * @param  int                  $maxOffset    允许的最大偏移量（0 = 不限制）；超过则报错引导走游标
     * @return array{total:int,list:array<int,array<string,mixed>>}
     */
    public static function paginate(
        BaseQuery $query,
        array $params,
        int $defaultLimit = PageInput::DEFAULT_LIMIT,
        int $maxOffset = 0
    ): array {
        ['page' => $page, 'limit' => $limit] = PageInput::of($params, $defaultLimit);
        self::assertOffset($page, $limit, $maxOffset);

        // 先取总数再分页：count() 会清掉 order，必须在 select 之前执行才有意义
        $total = (int)$query->count();

        return [
            'total' => $total,
            'list'  => $query->page($page, $limit)->select()->toArray(),
        ];
    }

    /**
     * 深分页闸：`LIMIT offset, n` 的代价随 offset 线性增长，大表上第 1000 页可能就是秒级。
     *
     * 报错而不是静默截断：截断会让用户以为「数据只有这么多」，而实际上是他翻太深了。
     * 错误信息里给出上限，前端可以引导到时间范围筛选或「加载更多」（游标）模式。
     */
    private static function assertOffset(int $page, int $limit, int $maxOffset): void
    {
        if ($maxOffset <= 0) {
            return;
        }

        if (($page - 1) * $limit < $maxOffset) {
            return;
        }

        throw new ApiException(
            I18n::t('common.deep_page', ['max' => $maxOffset]),
            ErrorCode::PARAM_INVALID
        );
    }

    /**
     * 总数已由调用方算好的分页（聚合查询 / 带 `field()` 表达式的查询）。
     *
     * 这类查询不能直接 `count()`：`GROUP BY` 后 count 得到的是分组数，
     * `JSON_LENGTH()` 这类字段表达式也会让 count 语义跑偏。调用方用 `clone` 单独算总数，
     * 这里只负责页大小上限与切片，保证与 {@see paginate()} 的返回结构一致。
     *
     * @param  array<string,mixed>  $params
     * @return array{total:int,list:array<int,array<string,mixed>>}
     */
    public static function paginateWithTotal(
        BaseQuery $query,
        int $total,
        array $params,
        int $defaultLimit = PageInput::DEFAULT_LIMIT
    ): array {
        ['page' => $page, 'limit' => $limit] = PageInput::of($params, $defaultLimit);

        return [
            'total' => $total,
            'list'  => $query->page($page, $limit)->select()->toArray(),
        ];
    }

    /**
     * 合成行分页：数据不是一页 SQL 查出来的（例如租户列表要插入"平台租户"这一合成行）。
     *
     * 调用方给出**完整**行集，这里统一做 limit 上限与切片，避免为了分页又手写一遍
     * `array_slice()` + `max(1, ...)` —— 手写版最容易漏掉 `MAX_LIMIT`。
     *
     * @param  array<int,array<string,mixed>> $rows   完整行集（已按最终顺序排好）
     * @param  array<string,mixed>            $params 原始请求参数（读 page / limit）
     * @return array{total:int,list:array<int,array<string,mixed>>}
     */
    public static function synthetic(array $rows, array $params, int $defaultLimit = PageInput::DEFAULT_LIMIT): array
    {
        ['page' => $page, 'limit' => $limit] = PageInput::of($params, $defaultLimit);

        return [
            'total' => count($rows),
            'list'  => array_slice($rows, ($page - 1) * $limit, $limit),
        ];
    }
}
