<?php

declare(strict_types=1);

namespace plugin\cccms\command;

/**
 * 体检 `route` 组：路径命名、REST 语义与 RPC 路径基线。
 *
 * 基线在 `config/rest-baseline.json`，**只减不增**：新增一条旧式路径即报错，
 * 只有显式 `--update-rest-baseline` 才能抬升（见 server/README.md 的「接口约定」）。
 *
 * 由 `DoctorCommand` 组合。
 */
trait DoctorRouteTrait
{
    /**
     * 递归列出 PHP 文件（跳过 vendor / runtime / public / data）。
     *
     * @return list<string>
     */
    private static function phpFiles(string $dir): array
    {
        if (!is_dir($dir)) {
            return [];
        }

        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $path = str_replace('\\', '/', $file->getPathname());
            if (preg_match('#/(vendor|runtime|public|data|sdk)/#', $path) === 1) {
                continue;
            }
            $files[] = $path;
        }

        return $files;
    }

    /** server/ 下的相对路径（报告里不出现本机绝对路径） */
    private static function relative(string $file): string
    {
        return str_replace('\\', '/', (string)preg_replace('#^' . preg_quote(base_path(), '#') . '/#', '', $file));
    }

    /**
     * 路由路径命名：每一段必须是 kebab-case。
     *
     * 为什么做成门禁：路径同时出现在 URL、nginx access log、前端 `api/*.ts`、第三方对接文档，
     * 混用 `batchStatus` / `batch_status` 时拼错的表现是 404 —— 只有点到那个按钮才会发现，
     * 而 `api/*.ts` 里一个字符的差异在 Review 时几乎看不出来。
     *
     * 放行：`:id` 这类占位符（后端）与 `{...}`（apidoc 风格）、以及 `*` 通配段。
     *
     * @return array<int,array{level:string,file:string,line:int,msg:string}>
     */
    private static function checkRouteNaming(): array
    {
        $routes   = self::scanRoutes();
        $findings = [];
        $root     = str_replace('\\', '/', base_path()) . '/';

        foreach ($routes as $route) {
            $path = $route['path'];
            $file = str_replace('\\', '/', str_replace($root, '', $route['file']));

            foreach (explode('/', trim($path, '/')) as $segment) {
                if ($segment === '' || $segment === '*' || str_starts_with($segment, ':')) {
                    continue;
                }
                if (preg_match('/^\{[^}]*\}$/', $segment) === 1) {
                    continue;
                }
                if (preg_match('/^[a-z0-9\-]+$/', $segment) === 1) {
                    continue;
                }

                $findings[] = [
                    'level' => 'error',
                    'file'  => $file,
                    'line'  => 0,
                    'msg'   => "路由 {$path} 的路径段 `{$segment}` 不是 kebab-case"
                        . '（小写 + 连字符；见 server/README.md 的「接口约定」）',
                ];
            }
        }

        // REST 语义：基线内的历史路径放行，基线外的一条都不许新增
        $baseline = self::restBaseline();
        foreach ($routes as $route) {
            if (!self::isRpcStyle($route['method'], $route['path'])) {
                continue;
            }

            $key = strtoupper($route['method']) . ' ' . $route['path'];
            if (isset($baseline[$key])) {
                continue;
            }

            $file = str_replace('\\', '/', str_replace($root, '', $route['file']));

            $findings[] = [
                'level' => 'error',
                'file'  => $file,
                'line'  => 0,
                'msg'   => "路由 {$key} 是 RPC 风格（动词进路径）：资源型改成 `PUT|DELETE {$route['path']}/{id}`，"
                    . '动作型改成 `/actions/{verb}`（见 server/README.md 的「接口约定」）',
            ];
        }

        return $findings;
    }

    /**
     * 扫出全部路由声明（单引号与双引号都认）。
     *
     * 旧实现只匹配单引号：写成 `Route::put("/user/{id}", ...)` 会被**静默漏检** ——
     * 门禁最怕的不是报错，而是"看起来通过了其实没扫到"。
     *
     * @return array<int,array{method:string,path:string,file:string}>
     */
    private static function scanRoutes(): array
    {
        $files = [];
        foreach (self::ROUTE_FILES as $pattern) {
            foreach (glob(base_path() . '/' . $pattern) ?: [] as $file) {
                $files[] = $file;
            }
        }
        // array_unique：`plugin/*/config/route.php` 与更具体的模式可能命中同一个文件
        $files = array_values(array_unique($files));
        sort($files);

        $routes = [];
        foreach ($files as $file) {
            $src = (string)file_get_contents($file);
            preg_match_all(
                "/Route::(get|post|put|patch|delete|any|options)\s*\(\s*['\"]([^'\"]+)['\"]/i",
                $src,
                $matches,
                PREG_SET_ORDER
            );

            foreach ($matches as $match) {
                $routes[] = [
                    'method' => strtoupper($match[1]),
                    'path'   => $match[2],
                    'file'   => $file,
                ];
            }
        }

        return $routes;
    }

    /**
     * 是否为 RPC 风格（动词进路径）。
     *
     * 只认"最后一段是动作"这一种形态：`/user/save`、`/user/batch-delete`、
     * `/user/reset-password`。`/user/{id}`、`/user/actions/batch-delete`、
     * `/log/trace` 都不算 —— 判据越窄，门禁越不会因为误报被关掉。
     */
    private static function isRpcStyle(string $method, string $path): bool
    {
        $segments = array_values(array_filter(
            explode('/', strtolower(trim($path, '/'))),
            static fn (string $s): bool => $s !== ''
        ));

        if ($segments === []) {
            return false;
        }

        // 动作段（`/actions/...`）就是规范写法本身
        if (in_array('actions', $segments, true)) {
            return false;
        }

        $last = (string)end($segments);

        // 资源条目：`{id}` / `:id` / `*`
        if ($last === '*' || str_starts_with($last, ':') || preg_match('/^\{.+\}$/', $last) === 1) {
            return false;
        }

        if (in_array($last, self::REST_VERBS, true)) {
            return true;
        }

        // batch-* / bulk-* 一律算动作（批量启停、批量分配都是"动作"而不是子资源）
        if (preg_match('/^(batch|bulk)[-_]/', $last) === 1) {
            return true;
        }

        // reset-password / change-password：密码不是资源，是动作
        return preg_match('/[-_](password|pwd)$/', $last) === 1;
    }

    /**
     * 读取 REST 基线（`METHOD path` 集合）。
     *
     * @return array<string,true>
     */
    private static function restBaseline(): array
    {
        $file = base_path() . '/' . self::REST_BASELINE;
        if (!is_file($file)) {
            return [];
        }

        $raw = json_decode((string)file_get_contents($file), true);
        $out = [];
        foreach ((array)($raw['routes'] ?? []) as $item) {
            if (is_string($item) && $item !== '') {
                $out[$item] = true;
            }
        }

        return $out;
    }

    /**
     * 重写 REST 基线（只在显式 `--update-rest-baseline` 时调用）。
     *
     * 与覆盖率基线同一套治理思路：基线只允许在"评审过的改造"里抬升，
     * CI 跑 doctor 时**只读不写** —— 否则门禁会被自己的运行改绿。
     */
    private static function writeRestBaseline(): int
    {
        $keys = [];
        foreach (self::scanRoutes() as $route) {
            if (self::isRpcStyle($route['method'], $route['path'])) {
                $keys[strtoupper($route['method']) . ' ' . $route['path']] = true;
            }
        }

        $routes = array_keys($keys);
        sort($routes);

        $file = base_path() . '/' . self::REST_BASELINE;
        $dir  = dirname($file);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        file_put_contents($file, (string)json_encode([
            'updated_at' => date('Y-m-d'),
            'note'       => 'RPC 风格路径基线：只减不增。新增一条即 doctor 报错，改造完成后删掉对应条目。',
            'routes'     => $routes,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n");

        return count($routes);
    }
}
