<?php

declare(strict_types=1);

use plugin\cccms\support\Metrics;
use plugin\cccms\support\OpenApi;
use plugin\cccms\support\PermissionMeta;

/**
 * 接口文档（F1）与接口路径归一化（F4）。
 *
 * 这里的 ①③ 是**门禁性质**的断言：路由、权限注解、文档三者一旦不同步就失败，
 * 让 `php tests/run.php OpenApi` 能当 CI 里 openapi-check 的等价物。
 */
return static function (): void {
    suite('接口文档与路径归一化');

    // 测试运行器不经过 webman 的 HTTP 启动流程：直接 require 路由文件会因为在
    // `Route::$instance` 为 null 时调用 addRoute() 而致命错误，必须走 Route::load()。
    //
    // 必须加载**所有**插件：只加载 cccms 时，业务插件里声明了权限节点的方法会被
    // `OpenApi::check()` 误判成「未挂路由」。
    if (\Webman\Route::getRoutes() === []) {
        $routeDirs = [];
        foreach (glob(base_path() . '/plugin/*', GLOB_ONLYDIR) ?: [] as $dir) {
            if (is_file($dir . '/config/route.php')) {
                $routeDirs[] = $dir . '/config';
            }
        }
        \Webman\Route::load($routeDirs);
    }

    test('路由可枚举，且每条操作都有方法/路径/控制器', function (): void {
        $operations = OpenApi::operations();
        ok($operations !== [], '未枚举到任何路由：路由文件未加载或 Route::getRoutes() 为空');

        foreach ($operations as $op) {
            ok($op['method'] !== '' && $op['path'] !== '', '操作缺少 method 或 path');
            ok(str_contains($op['controller'], 'Controller'), '操作未指向控制器：' . $op['path']);
            ok($op['id'] === $op['method'] . ' ' . $op['path'], '操作 id 约定不符：' . $op['id']);
        }
    });

    test('路由与权限注解一致（文档门禁）', function (): void {
        $errors = OpenApi::check();
        ok($errors === [], "存在不一致：\n" . implode("\n", $errors));
    });

    test('OpenAPI 3.1 文档结构完整', function (): void {
        $spec = OpenApi::build('/api');
        ok($spec['openapi'] === '3.1.0', 'openapi 版本必须是 3.1.0');
        ok(isset($spec['paths']) && $spec['paths'] !== [], 'paths 不能为空');
        ok(isset($spec['components']['schemas']['Envelope']), '缺少统一信封 schema');
        ok(isset($spec['components']['securitySchemes']['bearerAuth']), '缺少 bearerAuth 安全方案');
        ok($spec['servers'][0]['url'] === '/api', 'servers 未按参数覆盖');

        // 公开接口不应要求鉴权：安全清单为空数组（而不是缺失字段）
        $operations = OpenApi::operations();
        foreach ($operations as $op) {
            $node = $spec['paths'][$op['path']][strtolower($op['method'])];
            ok(isset($node['security']), '操作缺少 security 字段：' . $op['id']);
            if ($op['noLogin'] || $op['noAuth']) {
                ok($node['security'] === [], '公开接口却要求鉴权：' . $op['id']);
            }
        }
    });

    test('读/写标记与只读闸门同源（能力清单必填列）', function (): void {
        // 「写」不能靠 HTTP 方法猜：POST 的预览、导出模板语义是读。
        // 判定必须与运行时闸门 `ReadOnlyGate::isWrite()` 一致，否则文档写着读、实际被拦。
        $spec = OpenApi::build('/api');
        foreach (OpenApi::operations() as $op) {
            $node = $spec['paths'][$op['path']][strtolower((string)$op['method'])];
            ok(($node['x-write'] ?? null) === $op['write'], 'spec 缺少 x-write 或与记录不符：' . $op['id']);

            if (in_array(strtoupper((string)$op['method']), ['GET', 'HEAD', 'OPTIONS'], true)) {
                same(false, $op['write'], '安全方法不应判为写：' . $op['id']);
            }

            if (strtoupper((string)$op['method']) === 'POST') {
                $meta = PermissionMeta::of((string)$op['controller'], (string)$op['action']);
                same(empty($meta['readLike']), $op['write'], 'POST 的读/写判定与 readLike 不一致：' . $op['id']);
            }
        }

        // 至少存在一个「POST 但是读」的端点，否则这条判定等于没被验证过
        ok(
            array_filter(
                OpenApi::operations(),
                static fn (array $op): bool => $op['method'] === 'POST' && $op['write'] === false
            ) !== [],
            '应有 readLike 的 POST 端点（预览 / 导出模板）'
        );
    });

    test('分组树带插件归属（前端三层树：插件 → 分组 → 接口）', function (): void {
        $groups = OpenApi::tree();
        ok($groups !== [], '分组树不能为空');

        foreach ($groups as $group) {
            ok(($group['plugin'] ?? '') !== '', '分组缺少 plugin：' . ($group['key'] ?? '?'));
            ok(($group['pluginTitle'] ?? '') !== '', '分组缺少 pluginTitle：' . ($group['key'] ?? '?'));
            ok($group['operations'] !== [], '分组不应为空：' . $group['key']);
        }

        // 内置插件排最前（业务插件按插件名跟在后面）
        same('cccms', $groups[0]['plugin'], '内置插件 cccms 应排在最前');
        same(
            count($groups),
            count(array_unique(array_column($groups, 'key'))),
            '分组 key 不应重复（前端用它做节点 id）'
        );
    });

    test('参数类型从强转推断', function (): void {
        // 抽查一个已知签名：/log 的 page / limit 是 (int) 强转
        $detail = OpenApi::detail('GET /v1/log');
        if ($detail === null) {
            return;
        }
        $types = [];
        foreach ($detail['params'] as $param) {
            $types[$param['name']] = $param['type'];
        }
        if (isset($types['page'])) {
            ok($types['page'] === 'integer', 'page 应推断为 integer，实际 ' . $types['page']);
        }
    });


    test('路径归一化（控 label 基数）', function (): void {
        ok(Metrics::normalizePath('/user') === '/user', '普通路径不应被改写');
        ok(Metrics::normalizePath('/user/123') === '/user/{n}', '数字段应归一化');
        ok(Metrics::normalizePath('/order/123/item/456') === '/order/{n}/item/{n}', '多段数字应全部归一化');
        ok(
            Metrics::normalizePath('/pay/9f8e7d6c5b4a39281706') === '/pay/{id}',
            '长 hex 段应归一化为 {id}'
        );
        ok(
            Metrics::normalizePath('/x/3f2504e0-4f89-11d3-9a0c-0305e82c3301') === '/x/{uuid}',
            'uuid 段应归一化为 {uuid}'
        );
        ok(Metrics::normalizePath('') === '(unknown)', '空路径应有兜底值');

        $long = '/' . str_repeat('a', 200);
        ok(mb_strlen(Metrics::normalizePath($long)) <= 81, '超长路径应被截断');
    });

    // ------------------------------------------------------------------
    // 写接口把取参搬进入参值对象（`support/input`）后，参数仍要回到文档里
    // ------------------------------------------------------------------

    test('入参值对象：用户新增的 body 参数、类型与必填', function (): void {
        $schema = OpenApi::build('/api')['paths']['/v1/user']['post']['requestBody']['content']['application/json']['schema'] ?? [];
        $props  = $schema['properties'] ?? [];

        same(11, count($props), '用户新增应有 11 个可写字段（DTO 的字段集合）');
        same(['username', 'password'], $schema['required'] ?? [], '只有 username / password 是必填');
        same('string', $props['username']['type'] ?? null);
        same('string', $props['password']['type'] ?? null);
        same('integer', $props['status']['type'] ?? null, 'status 是 tinyint → integer');
        same('array', $props['role_ids']['type'] ?? null, 'role_ids 是关联数组');
        same('integer', $props['role_ids']['items']['type'] ?? null, 'role_ids 的元素是 integer');
    });

    test('入参值对象：角色新增的 nodes 是字符串数组，数据范围带枚举', function (): void {
        $schema = OpenApi::build('/api')['paths']['/v1/role']['post']['requestBody']['content']['application/json']['schema'] ?? [];
        $props  = $schema['properties'] ?? [];

        same('array', $props['nodes']['type'] ?? null, 'nodes 是权限节点 slug 数组');
        same('string', $props['nodes']['items']['type'] ?? null, 'nodes 的元素是 slug 字符串');
        same([1, 2, 3, 4, 5], $props['data_scope']['enum'] ?? [], 'data_scope 应带 1..5 的枚举');
        same(['name', 'code'], $schema['required'] ?? [], 'name / code 必填');
    });

    test('入参值对象：7 个写入口的参数都回到文档里（合计 54）', function (): void {
        $spec     = OpenApi::build('/api');
        // user 是 REST 资源：新增 POST /user、修改 PUT /user/{id}，不再是 /user/save、/user/update
        $expected = [
            ['POST', '/v1/user',        11],
            ['PUT',  '/v1/user/{id}',   12],
            ['POST', '/v1/role',         9],
            ['POST', '/v1/dict',         5],
            ['PUT',  '/v1/dict/{id}',    6],
            ['POST', '/v1/dept',         7],
            ['POST', '/v1/post',         4],
        ];

        $actual  = [];
        $total   = 0;
        $wanted  = [];
        foreach ($expected as [$method, $path, $count]) {
            $props          = $spec['paths'][$path][strtolower($method)]['requestBody']['content']['application/json']['schema']['properties'] ?? [];
            $actual[$path]  = count($props);
            $wanted[$path]  = $count;
            $total         += count($props);
        }

        same($wanted, $actual, '写接口参数数量与 DTO 字段数不一致（少 = 推断失效，多 = 混进了非 DTO 参数）');
        same(54, $total, '7 个入口的参数合计');
    });

    test('入参值对象：旧的 $request->post() 推断路径不受影响', function (): void {
        $props = OpenApi::build('/api')['paths']['/v1/user/actions/reset-password']['post']['requestBody']['content']['application/json']['schema']['properties'] ?? [];

        ok(isset($props['password']), 'reset-password 仍应识别 body 里的 password（未改 DTO 的接口）');
    });

    test('入参值对象：第二批写入口（定时任务/通知/租户/分类/附件）都回到文档里（合计 87）', function (): void {
        $spec     = OpenApi::build('/api');
        $expected = [
            // 定时任务多了 long_running（长任务异步开关），两个入口各 +1
            ['POST', '/v1/crontab',            12],
            ['PUT',  '/v1/crontab/{id}',       13],
            ['POST', '/v1/notice',              9],
            ['PUT',  '/v1/notice/{id}',        10],
            ['POST', '/v1/tenant',              8],
            ['PUT',  '/v1/tenant/{id}',         9],
            // 分类四件套已 REST 化：新增走集合、修改走条目
            ['POST', '/v1/dict/category',        5],
            ['PUT',  '/v1/dict/category/{id}',   6],
            ['POST', '/v1/file/category',        5],
            ['PUT',  '/v1/file/category/{id}',   6],
            ['POST', '/v1/file/actions/move',    2],
            ['POST', '/v1/file/public',          2],
        ];

        $actual = [];
        $wanted = [];
        $total  = 0;
        foreach ($expected as [$method, $path, $count]) {
            $props         = $spec['paths'][$path][strtolower($method)]['requestBody']['content']['application/json']['schema']['properties'] ?? [];
            $actual[$path] = count($props);
            $wanted[$path] = $count;
            $total        += count($props);
        }

        same($wanted, $actual, '写接口参数数量与 DTO 字段数不一致（少 = 推断失效，多 = 混进了非 DTO 参数）');
        same(87, $total, '12 个入口的参数合计');

        // 方法体收进 trait 的入口（分类）与布尔位（is_public）必须能被推断
        $public = $spec['paths']['/v1/file/public']['post']['requestBody']['content']['application/json']['schema'];
        same('boolean', $public['properties']['is_public']['type'] ?? null);
        same(['id', 'is_public'], $public['required'] ?? []);
    });
};
