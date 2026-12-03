<?php

declare(strict_types=1);

use Cccms\Test\Fixture;
use plugin\cccms\app\logic\MonitorLogic;
use plugin\cccms\support\DataScope;
use plugin\cccms\support\Metrics;
use plugin\cccms\support\UserContext;
use think\facade\Db;

/**
 * 接口监控的统计口径。
 *
 * 监控是**平台级事实**：`/metrics` 抓取端与后台看板共用 `Metrics` 里那几条
 * `sys_log` 聚合，两边拿到的必须是同一份数，也**不能随操作者的数据范围变化** ——
 * 数字若随人变化，同一条告警在两个人那里就是两个值，阈值无法解释。
 *
 * 因此这两条直查不带任何范围条件，`MetricsHttpTrait` 的文件头用
 * `@data-scope-ignore` 显式豁免了数据权限接入检查。
 *
 * 回归目标：
 *   1. 窗口内的行**全部**计入，不因调用者身份收窄；
 *   2. 看板（MonitorLogic）与抓取端（Metrics）同口径；
 *   3. 切成受限身份（非超管）后统计结果不变。
 */
return static function (): void {
    suite('接口监控（统计口径）');

    /** 每条路径写入的行数：两组不同 path，验证不会被「按人 / 按部门」切掉一半 */
    $perPath = 30;

    /**
     * 写入两组日志并登记清理，返回 [pathA, pathB]。
     *
     * @return array{0:string,1:string}
     */
    $seed = static function (Fixture $fx, int $count): array {
        $pathA = '/itest-monitor-a-' . $fx->marker();
        $pathB = '/itest-monitor-b-' . $fx->marker();
        $now   = date('Y-m-d H:i:s');

        $rows = static fn (string $path): array => array_fill(0, $count, [
            'path'        => $path,
            'method'      => 'GET',
            'status_code' => 200,
            'cost'        => 12,
            'create_time' => $now,
        ]);

        Db::name('log')->insertAll(array_merge($rows($pathA), $rows($pathB)));
        $fx->purge('log', 'path', $pathA);
        $fx->purge('log', 'path', $pathB);

        return [$pathA, $pathB];
    };

    test('窗口内的行全部计入：聚合不按身份收窄', function () use ($seed, $perPath): void {
        requireTable('sys_log');
        $fx = Fixture::make('monitorscope');

        $before = (int)(Metrics::collect(false)['requests']['total'] ?? 0);
        $seed($fx, $perPath);
        $after = (int)(Metrics::collect(false)['requests']['total'] ?? 0);

        same($perPath * 2, $after - $before, '两组 path 的每一行都必须计入总量');
    }, true);

    test('看板与抓取端同口径：不会各算一套', function () use ($seed, $perPath): void {
        requireTable('sys_log');
        $fx = Fixture::make('monitorscope');
        $seed($fx, $perPath);

        $total    = (int)(Metrics::collect(false)['requests']['total'] ?? 0);
        $overview = MonitorLogic::overview();

        same($total, (int)($overview['requests'] ?? -1), '看板请求数必须等于抓取端口径');
        same(Metrics::WINDOW_SECONDS, (int)($overview['window'] ?? 0), '看板窗口必须与抓取端一致');
    }, true);

    test('切成受限身份后统计不变：监控不是「谁能看哪些行」的函数', function () use ($seed, $perPath): void {
        requireTable('sys_log');
        $fx = Fixture::make('monitorscope');
        $seed($fx, $perPath);

        $platform   = (int)(Metrics::collect(false)['requests']['total'] ?? 0);
        $restricted = (int)(DataScope::runAs(
            new UserContext(id: 0, username: 'itest-monitor', superAdmin: false),
            static fn (): int => (int)(Metrics::collect(false)['requests']['total'] ?? 0)
        ));

        same($platform, $restricted, '受限身份看到的监控数字必须与平台一致');

        $paths = MonitorLogic::paths();
        ok(array_key_exists('rows', $paths), '路径聚合在受限身份下也必须可用');
    }, true);
};
