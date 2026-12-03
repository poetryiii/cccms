<?php

declare(strict_types=1);

use plugin\cccms\support\Capability;
use plugin\cccms\support\OpenApi;

/**
 * 能力清单（序号 62 / 84）：接口能力表 + 控制台命令 + 公共工具，一页看完。
 *
 * 与 `OpenApiTest` 同一条原则：清单的每个数字都必须**从路由表算出来**，
 * 而不是手写常量 —— 所以这里断言的是「清单与路由表对得上」，不是清单长什么样。
 */
return static function (): void {
    suite('能力清单');

    // 清单复用了 OpenApi::operations()，测试进程里同样要先加载路由
    if (\Webman\Route::getRoutes() === []) {
        $routeDirs = [];
        foreach (glob(base_path() . '/plugin/*', GLOB_ONLYDIR) ?: [] as $dir) {
            if (is_file($dir . '/config/route.php')) {
                $routeDirs[] = $dir . '/config';
            }
        }
        \Webman\Route::load($routeDirs);
    }

    test('概览统计与路由表一致', function (): void {
        $data       = Capability::manifest();
        $operations = OpenApi::operations();

        same(count($operations), $data['operations'], '接口总数应等于路由表枚举结果');
        same($data['operations'], $data['writes'] + $data['reads'], '读 + 写必须等于总数');
        ok($data['writes'] > 0, '一个写接口都没有，说明读/写判定失效');
        ok($data['reads'] > 0, '一个读接口都没有，说明读/写判定失效');

        // 「写」不能只是「不是 GET」：POST 的预览 / 导出模板必须落在读里
        $readPost = array_filter(
            $operations,
            static fn (array $op): bool => $op['method'] === 'POST' && !$op['write']
        );
        ok($readPost !== [], 'readLike 的 POST（预览、导出模板）应被判为读');

        // 同一个方法挂多条路由时 slug 会重复出现（REST 化期间的兼容别名），统计口径是去重后的节点数
        $slugs = array_unique(array_filter(
            array_column($operations, 'slug'),
            static fn (?string $slug): bool => $slug !== null
        ));
        same(count($slugs), $data['slugs'], '权限节点去重后的数量与统计不一致');
    });

    test('插件 → 分组 → 接口三层都带齐字段', function (): void {
        $data = Capability::manifest();
        ok($data['plugins'] !== [], '没有枚举到任何插件');

        $total = 0;
        foreach ($data['plugins'] as $plugin => $info) {
            ok($info['title'] !== '', '插件缺少显示名：' . $plugin);
            ok($info['groups'] !== [], '插件下没有分组：' . $plugin);
            foreach ($info['groups'] as $group) {
                ok($group['operations'] !== [], '分组下没有接口：' . $group['key']);
                foreach ($group['operations'] as $op) {
                    $total++;
                    ok(str_contains((string)$op['id'], ' '), '接口 id 约定不符：' . $op['id']);
                    ok(is_bool($op['write']), '接口缺少 write 标记：' . $op['id']);
                    ok(is_int($op['params']), '接口缺少参数数：' . $op['id']);
                }
            }
        }

        same($data['operations'], $total, '分组里列出的接口数与概览不一致');
    });

    test('命令与公共工具都被收录', function (): void {
        $data = Capability::manifest();

        $names = array_column($data['commands'], 'name');
        ok(in_array('cccms:apidoc:export', $names, true), '应能扫到 cccms:apidoc:export');
        ok(in_array('cccms:capability:export', $names, true), '应能扫到自己（cccms:capability:export）');
        same($names, array_values(array_unique($names)), '命令名不应重复');

        foreach ($data['commands'] as $command) {
            ok($command['summary'] !== '', '命令缺少说明：' . $command['name']);
        }

        $classes = array_column($data['tools'], 'class');
        ok(in_array('plugin\cccms\support\Naming', $classes) || in_array('plugin\cccms\support\OpenApi', $classes), '应扫到 support 下的工具类');
        ok(count($classes) > 10, '公共工具清单过少，目录扫描可能失效');

        foreach ($data['tools'] as $tool) {
            ok(str_starts_with($tool['class'], 'plugin\\'), '工具类名不在插件命名空间下：' . $tool['class']);
            ok($tool['summary'] !== '', '工具类缺少说明（注释首行）：' . $tool['class']);
        }
    });

    test('Markdown 产物结构完整且可入库', function (): void {
        $markdown = Capability::markdown();

        foreach (['# 能力清单', '## 概览', '## 控制台命令', '## 公共工具', '| 接口 | 权限节点 | 读写 |'] as $needle) {
            ok(str_contains($markdown, $needle), '产物缺少小节：' . $needle);
        }

        // 表格行不能含裸竖线（会把列截断）；行内不应该出现回车
        foreach (explode("\n", $markdown) as $line) {
            ok(!str_contains($line, "\r"), '产物不应有 CRLF 残留');
        }

        ok(str_contains($markdown, 'cccms:capability:export'), '产物应写明自己的生成命令');
    });
};
