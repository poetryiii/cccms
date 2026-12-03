<?php

declare(strict_types=1);

namespace plugin\cccms\support;

use plugin\cccms\support\OpenApi\Naming;
use plugin\cccms\support\OpenApi\Params;
use plugin\cccms\support\OpenApi\Spec;
use plugin\cccms\support\OpenApi\Tables;
use Webman\Route;

/**
 * 由「路由表 + 权限注解 + 控制器源码」生成 OpenAPI 3.1 文档（F1）。
 *
 * ## 为什么以路由表为唯一入口
 *
 * 本项目 `Route::disableDefaultRoute()`，只有 `config/route.php`（及生成器产出的
 * `config/route/*.php`）里声明过的路径可访问 —— 路由表就是**接口清单**。
 * 因此文档从 `Route::getRoutes()` 反查控制器，而不是反过来扫控制器：这样「写了方法
 * 但没挂路由」的接口不会出现在文档里（它本来就调不到），而「挂了路由但方法不存在」
 * 会被 `check()` 直接判错。
 *
 * ## 参数、主表、枚举是怎么来的
 *
 * 没有额外的参数注解体系，全部靠读源码推断。三条推断链各有一个协作者：
 *   - `OpenApi\Params`：从方法体 `$request->get('x')`、入参值对象、被转调的 Logic
 *     方法体里读参数（名字 / 类型 / 是否必填 / 枚举）；整包透传时标 `unbounded`。
 *   - `OpenApi\Tables`：由「控制器 → Logic → 模型/表名」推出主表；聚合接口不猜。
 *   - `OpenApi\Source`：方法体切片、`use` 解析、门面转调跳转，两条推断链共用。
 *
 * 值域不在 PHP 里重复声明，直接读库表（见 `support/SchemaMeta`）：
 *   - 请求参数：`CHECK (col IN (...))` + 列注释标签 → `enum: [{value,label}]`；
 *   - 返回字段：按主表结构列出字段、类型与枚举（仅 GET；写接口返回 id / null 会误导）。
 *
 * 主表推断结果随详情下发（`table` / `response.inferred`），前端据此提示「按表结构推断」。
 * 代价同样是启发式：`check()` 只把「结构性不一致」当错误，参数覆盖度不做门禁
 * （否则会逼着大家给启发式打补丁）。
 *
 * 本类只保留对外契约（operations / tree / detail / build / check）与文档元数据缓存；
 * 组装 spec 见 `OpenApi\Spec`，命名口径见 `OpenApi\Naming`。
 */
final class OpenApi
{
    public const SPEC_VERSION = '3.1.0';

    /**
     * 文档元数据缓存：`控制器@方法#HTTP` => doc。
     *
     * `operations()` 在树、详情、spec 三个入口各跑一遍，`build()` 还要遍历全部操作；
     * 每次反射 + 读源码文件会让文档页在几百条路由下明显变慢。
     *
     * @var array<string,array<string,mixed>>
     */
    private static array $docs = [];

    /**
     * 全部操作（一条路由 + 一个 HTTP 方法 = 一条记录）。
     *
     * @return array<int,array<string,mixed>>
     */
    public static function operations(): array
    {
        $items = [];
        foreach (Route::getRoutes() as $route) {
            $callback = $route->getCallback();
            // 闭包路由没有可反射的目标，无法生成文档（当前代码里没有）
            if (!is_array($callback) || count($callback) !== 2 || !is_string($callback[0])) {
                continue;
            }
            [$controller, $action] = $callback;
            if (!is_string($action)) {
                continue;
            }

            $meta = PermissionMeta::of($controller, $action);
            $path = $route->getPath();
            foreach ($route->getMethods() as $method) {
                $doc = self::docOf($controller, $action, $path, $method);

                $items[] = [
                    'id' => $method . ' ' . $path,
                    'method' => $method,
                    'path' => $path,
                    'controller' => $controller,
                    'action' => $action,
                    'plugin' => Naming::plugin($controller),
                    'slug' => $meta['slug'],
                    'summary' => Naming::summary($meta['slug'], $meta['title'], $action),
                    'group' => Naming::groupKey($controller, $meta['slug'], $meta['group']),
                    'noAuth' => (bool)$meta['noAuth'],
                    'noLogin' => (bool)$meta['noLogin'],
                    // 是否写：判定交给运行时闸门（`ReadOnlyGate::isWrite()`），文档不另立一套口径。
                    // 之前这一格是「靠 HTTP 方法猜」，POST 的预览 / 模板导出因此被误标成写。
                    'write' => ReadOnlyGate::isWrite($method, $meta),
                    'params' => $doc['params'],
                    'unbounded' => $doc['unbounded'],
                    'table' => $doc['table'],
                    'response' => $doc['response'],
                ];
            }
        }

        // 无 slug 的公开接口（如 `GET /config/ui`）默认按控制器归到 `common:Config`，
        // 但同控制器下已有带 slug 的动作时，它们其实属于同一个业务模块 —— 并入后者，
        // 否则文档里会同时出现「配置管理」和「Config」两个组，看着像两套接口。
        $groupByController = [];
        foreach ($items as $item) {
            if ($item['slug'] !== null && !isset($groupByController[$item['controller']])) {
                $groupByController[$item['controller']] = $item['group'];
            }
        }
        foreach ($items as &$item) {
            if ($item['slug'] === null && isset($groupByController[$item['controller']])) {
                $item['group'] = $groupByController[$item['controller']];
            }
        }
        unset($item);

        // 排序键带上插件：内置插件（cccms）排最前，其余按插件名 —— 前端第一层就是插件，
        // 这里排好序，前端不需要再关心插件顺序。
        usort(
            $items,
            static fn (array $a, array $b): int => [
                ($a['plugin'] ?? '') === 'cccms' ? 0 : 1, $a['plugin'], $a['group'], $a['path'], $a['method'],
            ] <=> [
                ($b['plugin'] ?? '') === 'cccms' ? 0 : 1, $b['plugin'], $b['group'], $b['path'], $b['method'],
            ]
        );

        return $items;
    }

    /**
     * 分组树（供文档页左侧导航；不带 controller/action 等重字段）。
     *
     * 层级为 **插件 → 分组 → 接口**：分组上带 `plugin` / `pluginTitle`，前端据此拼三层树。
     * 不直接在服务端嵌套，是为了让「分组」这个粒度保持稳定 —— 详情、权限节点、
     * 分组标题都按 group key 定位，嵌套会把同一份信息表达两遍。
     *
     * @return array<int,array{key:string,title:string,plugin:string,pluginTitle:string,operations:array<int,array<string,mixed>>}>
     */
    public static function tree(): array
    {
        $groups = [];
        foreach (self::operations() as $item) {
            $key = (string)$item['group'];
            $groups[$key] ??= [
                'key' => $key,
                'title' => Naming::groupTitle($key),
                'plugin' => (string)$item['plugin'],
                'pluginTitle' => Naming::pluginTitle((string)$item['plugin']),
                'operations' => [],
            ];
            $groups[$key]['operations'][] = [
                'id' => $item['id'],
                'method' => $item['method'],
                'path' => $item['path'],
                'summary' => $item['summary'],
                'slug' => $item['slug'],
                'noLogin' => $item['noLogin'],
                'noAuth' => $item['noAuth'],
                'write' => $item['write'],
            ];
        }

        // 与 operations() 同口径：cccms 优先，其余按插件名，再按分组 key
        uksort($groups, static function (string $a, string $b) use ($groups): int {
            $left  = $groups[$a];
            $right = $groups[$b];

            return [
                $left['plugin'] === 'cccms' ? 0 : 1, $left['plugin'], $a,
            ] <=> [
                $right['plugin'] === 'cccms' ? 0 : 1, $right['plugin'], $b,
            ];
        });

        return array_values($groups);
    }

    /**
     * 单条操作详情（按 `GET /user` 这种 id 取）。
     *
     * @return array<string,mixed>|null
     */
    public static function detail(string $id): ?array
    {
        foreach (self::operations() as $item) {
            if ($item['id'] === $id) {
                return $item;
            }
        }

        return null;
    }

    /**
     * 生成完整的 OpenAPI 3.1 文档（组装逻辑在 `OpenApi\Spec`）。
     *
     * @return array<string,mixed>
     */
    public static function build(string $serverUrl = '/api'): array
    {
        return Spec::build(self::operations(), $serverUrl);
    }

    /**
     * 接口文档一致性校验（返回非空即不一致，供文档页 / 自检使用）。
     *
     * 只查**结构性**问题，能明确判定的才报：
     *   ① 路由指向的控制器方法不存在；
     *   ② 控制器里声明了 #[Permission] 却没有任何路由能调到它（前端点不到、文档也没有）；
     *   ③ 非 NoLogin 路由缺少鉴权属性（fail-closed，与 perm-scan 口径一致）；
     *   ④ slug 格式非法或被多个动作占用。
     *
     * @return array<int,string>
     */
    public static function check(): array
    {
        $errors = [];
        $routed = [];
        $slugs  = [];

        foreach (self::operations() as $item) {
            $where = $item['controller'] . '::' . $item['action']
                . '（' . $item['method'] . ' ' . $item['path'] . '）';

            if (!method_exists($item['controller'], $item['action'])) {
                $errors[] = "[路由] {$where} 指向的方法不存在";
                continue;
            }
            $routed[$item['controller'] . '@' . $item['action']] = true;

            /*
             * OPTIONS / HEAD 不参与 fail-closed 判定。
             *
             * 它们不是业务接口：OPTIONS 是 CORS 预检落点（真正响应由守卫中间件短路返回
             * 204，见 Cors 中间件），HEAD 由 GET 派生。这类方法没有「谁可以调」
             * 的语义，套 #[Permission] 反而是假声明；若要放开、也只能声明 #[NoLogin]，
             * 而那是把一个框架行为写成业务契约。
             */
            if (in_array(strtoupper((string)$item['method']), ['OPTIONS', 'HEAD'], true)) {
                continue;
            }

            // 只对「CCCMS 业务插件」强制 fail-closed：公开前台插件
            // 本就不声明鉴权注解，压低噪音的标准与 PermScanner::pluginScanners 一致
            if (Naming::guarded($item['controller'])
                && $item['slug'] === null
                && !$item['noLogin']
                && !$item['noAuth']
            ) {
                $errors[] = "[fail-closed] {$where} 未声明 #[Permission]/#[NoAuth]/#[NoLogin]";
            }
            if ($item['slug'] !== null) {
                if (!preg_match(PermScanner::SLUG_PATTERN, (string)$item['slug'])) {
                    $errors[] = "[格式] {$where} slug '{$item['slug']}' 非法（需 a:b:c 及以上，全小写）";
                }
                $target = $item['controller'] . '@' . $item['action'];
                if (isset($slugs[$item['slug']]) && $slugs[$item['slug']]['target'] !== $target) {
                    // 只有「不同方法共用一个 slug」才是真冲突。
                    // 同一个方法挂多条路由（REST 资源 + 显式动作）时 slug 相同是必然的，
                    // 不该判为错误；路由表本身保证同一路径不会注册两次。
                    $errors[] = "[唯一] slug '{$item['slug']}' 重复：{$slugs[$item['slug']]['where']} 与 {$where}";
                }
                $slugs[$item['slug']] = ['target' => $target, 'where' => $where];
            }
        }

        foreach (PermScanner::pluginScanners() as $scanner) {
            foreach ($scanner->scan() as $item) {
                if ($item['slug'] === null) {
                    continue;
                }
                $key = $item['controller'] . '@' . $item['action'];
                if (!isset($routed[$key])) {
                    $errors[] = '[未挂路由] ' . $item['controller'] . '::' . $item['action']
                        . ' 声明了 ' . $item['slug'] . ' 但没有任何路由指向它（前端调不到，文档也不会出现）';
                }
            }
        }

        return $errors;
    }

    /**
     * 单条操作的文档元数据（反射 / 源码解析结果按 控制器@方法#HTTP 缓存）。
     *
     * @return array{params:array<int,array<string,mixed>>,unbounded:bool,table:string|null,response:array<string,mixed>}
     */
    private static function docOf(string $controller, string $action, string $path, string $method): array
    {
        $key = $controller . '@' . $action . '#' . strtoupper($method);
        if (isset(self::$docs[$key])) {
            return self::$docs[$key];
        }

        $params = Params::of($controller, $action);
        $table  = Tables::of($controller, $action, $path);

        // 整包透传：参数在 Logic 里才被拆开，顺着往下再读一层
        $items = $params['items'];
        if ($params['unbounded']) {
            $items = Params::merge($items, Params::fromLogic($controller, $action));
        }

        $enriched = [];
        foreach ($items as $param) {
            $enriched[] = Params::enrich($param, $table);
        }

        // 返回字段只对 GET 推断：写接口返回的是 id / null，列出整表字段会误导
        $response = ['table' => null, 'inferred' => false, 'fields' => []];
        if (strtoupper($method) === 'GET' && $table !== null) {
            $fields = [];
            foreach (SchemaMeta::table($table) as $name => $column) {
                // 控件与校验与生成器同源（FieldMeta）：文档消费方也能直接渲染表单
                $field = FieldMeta::describe(
                    [
                        'name'     => $name,
                        'type'     => $column['type'],
                        'full'     => $column['full'] ?? '',
                        'nullable' => $column['nullable'] ?? true,
                        'comment'  => $column['comment'],
                    ],
                    $column['enum']
                );
                $fields[] = [
                    'name' => $name,
                    'type' => $column['type'],
                    'comment' => $column['comment'],
                    'enum' => $column['enum'],
                    'control' => $field['control'],
                    'label' => $field['label'],
                    'rules' => $field['rules'],
                ];
            }
            $response = ['table' => $table, 'inferred' => true, 'fields' => $fields];
        }

        return self::$docs[$key] = [
            'params' => $enriched,
            'unbounded' => $params['unbounded'],
            'table' => $table,
            'response' => $response,
        ];
    }
}
