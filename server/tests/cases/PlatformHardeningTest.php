<?php

declare(strict_types=1);

use plugin\cccms\support\ApiException;
use plugin\cccms\support\Degradation;
use plugin\cccms\support\ExecutionContext;
use plugin\cccms\support\PlatformNodes;
use plugin\cccms\support\UserContext;

/**
 * 基座化回归：平台级能力、执行上下文、降级计数、队列身份快照。
 *
 * 这些是「多租户基座」最容易在后续迭代里被无声改坏的四处：
 * 少一个前缀、静态状态没清干净、降级变成静默、队列忘了带身份 —— 都能让整套隔离失效。
 */
return static function (): void {
    suite('平台级门禁与执行上下文（基座化）');

    test('平台节点清单：按冒号边界判定，刻意例外保持可访问', function (): void {
        ok(PlatformNodes::isPlatformOnly('cccms:backup'), '模块根节点本身也算平台级');
        ok(PlatformNodes::isPlatformOnly('cccms:backup:download'), '整库备份下载必须是平台级');
        ok(PlatformNodes::isPlatformOnly('cccms:upgrade:apply'), '代码同步必须是平台级');
        ok(!PlatformNodes::isPlatformOnly('cccms:backupfoo:read'), '不能把 backupfoo 误判成 backup 前缀');
        ok(!PlatformNodes::isPlatformOnly('cccms:crontab:save'), '定时任务按 CrontabPlatformTask 分级，不整模块禁用');
        ok(!PlatformNodes::isPlatformOnly('cccms:online:index'), '在线会话不整模块禁用');
        ok(!PlatformNodes::isPlatformOnly('cccms:config:save'), '配置已分层，非平台键可改');
    });

    test('非超管一律拒绝平台级节点', function (): void {
        $operator = new UserContext(2, 'ops', superAdmin: false, permissions: ['cccms:backup:download']);
        $super    = new UserContext(1, 'admin', superAdmin: true);

        try {
            PlatformNodes::assertAccessible($operator, 'cccms:backup:download');
            fail('非超管即使持有权限码也不能下载整库备份');
        } catch (ApiException $e) {
            ok(str_contains($e->getMessage(), '平台'), '错误文案要说明原因');
        }

        PlatformNodes::assertAccessible($super, 'cccms:backup:download');
        PlatformNodes::assertAccessible($operator, 'cccms:user:index');
        PlatformNodes::assertAccessible($operator, null);
        ok(true, '超管 / 普通业务节点 / 无节点均放行');
    });

    test('执行上下文：set / remove 后回到「未设置」（协程下也不串值）', function (): void {
        $key = 'test.execution_context';
        ExecutionContext::remove($key);

        same(null, ExecutionContext::get($key), '初始应为未设置');
        ExecutionContext::set($key, 7);
        same(7, ExecutionContext::get($key), '写入后应读到 7');
        ExecutionContext::remove($key);
        same(null, ExecutionContext::get($key), 'remove 必须真的删掉，否则 runAs 会串租户');
    });

    test('降级计数：组件维度累加且不影响业务返回值', function (): void {
        Degradation::reset();
        Degradation::mark('test_component', 'unit test');
        Degradation::mark('test_component', 'unit test');
        $counts = Degradation::counters();

        ok(($counts['test_component'] ?? 0) >= 2, '同一组件应累计至少两次');
        ok(is_array($counts), 'counters 必须是可直接喂给 /metrics 的数组');
    });

    test('队列投递：自动写入发起者身份快照', function (): void {
        // 不真的投递（会留下作业行）：用反射拿到 push() 会注入的默认值逻辑不可行，
        // 因此这里只断言常量契约 —— 消费端读的 key 必须与投递端写的一致。
        $jobSource = (string)file_get_contents(
            dirname(__DIR__, 2) . '/plugin/cccms/support/JobQueue.php'
        );
        contains("'_user_id'", $jobSource, '投递端必须注入 _user_id（消费端据此还原数据权限）');
    });
};
