<?php

declare(strict_types=1);

use plugin\cccms\app\logic\FileLogic;
use plugin\cccms\support\ApiException;

/**
 * 批量操作的单次上限（`FileLogic::MAX_BATCH`）。
 *
 * 为什么值得钉住：批量接口的参数是「前端勾选的行」，但接口本身可以被直接调用。
 * 不设限时一次请求就能构造上万条 `IN`，把连接与内存一起占满；
 * 上限校验必须发生在**碰库之前** —— 否则限流的意义只剩「少查一点」。
 *
 * 回收站（恢复 / 彻底删除）共用同一个收敛点 `RecycleLogic::ids()`，
 * 但那条路径需要真实数据，这里只覆盖能离线判定的一半。
 */
return static function (): void {
    suite('批量操作上限');

    test('附件批量移动：超过上限在碰库前就被拒绝', function (): void {
        $caught = null;

        try {
            FileLogic::move(array_fill(0, FileLogic::MAX_BATCH + 1, 7), 0);
        } catch (ApiException $e) {
            $caught = $e;
        }

        ok($caught !== null, '501 条必须被拒绝');
        ok(
            str_contains($caught->getMessage(), (string)FileLogic::MAX_BATCH),
            '提示里要给出上限值，否则用户不知道要分几批：' . $caught->getMessage()
        );
    });

    test('上限值是 500：够覆盖一页勾选，又不会让一条 IN 过长', function (): void {
        same(500, FileLogic::MAX_BATCH);
    });
};
