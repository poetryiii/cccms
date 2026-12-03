<?php

declare(strict_types=1);

namespace plugin\cccms\support\OpenApi;

use ReflectionClass;
use Throwable;
use plugin\cccms\support\SchemaMeta;

/**
 * 接口主表推断：决定「返回字段按哪张表的列结构列出枚举与类型」。
 *
 * 链路：控制器方法 → `XxxLogic::method()` → 方法体里的模型类 / `Db::name()`。
 * 命中多张表说明是聚合接口（看板、统计），**不猜**，直接放弃返回字段；
 * 没有 Logic 调用（登录、公开接口）时按路由路径映射：`/dict/data` → `sys_dict_data`。
 */
final class Tables
{
    /**
     * 推断接口对应的主表（拿不到返回 null，宁可不写也不猜）。
     */
    public static function of(string $controller, string $action, string $path): ?string
    {
        $tables = [];
        foreach (self::logicTargets($controller, $action) as $target) {
            foreach (self::ofLogic($target['class'], $target['method']) as $table) {
                $tables[$table] = true;
            }
        }

        if (count($tables) === 1) {
            return (string)array_key_first($tables);
        }
        if (count($tables) > 1) {
            return null;
        }

        return self::fromPath($path);
    }

    /**
     * 控制器方法体里调用的 `XxxLogic::method(...)`（类名按控制器文件的 use 解析）。
     *
     * `Params` 也要用它：整包透传时得知道该往哪个 Logic 方法里再读一层参数。
     *
     * @return array<int,array{class:string,method:string}>
     */
    public static function logicTargets(string $controller, string $action): array
    {
        $body = Source::methodBody($controller, $action);
        if ($body === null) {
            return [];
        }

        $imports = Source::importsOf($controller);
        preg_match_all('/([A-Z]\w*Logic)::(\w+)\s*\(/', $body, $matches, PREG_SET_ORDER);

        $targets = [];
        foreach ($matches as $match) {
            $class = $imports[$match[1]] ?? null;
            if ($class === null) {
                continue;
            }
            $targets[] = ['class' => $class, 'method' => $match[2]];
        }

        return $targets;
    }

    /**
     * 路由路径 → 表名：`/crontab/log` 先试 `sys_crontab_log`，再退回 `sys_crontab`。
     *
     * 只接受库里真实存在的表，所以 `/monitor/paths`、`/auth/login` 这类会自然落空。
     */
    private static function fromPath(string $path): ?string
    {
        $segments = [];
        foreach (explode('/', trim($path, '/')) as $segment) {
            if ($segment === '' || str_starts_with($segment, '{')) {
                continue;
            }
            // /dataRule → data_rule（路由里是驼峰，表名是下划线）
            $segments[] = strtolower((string)preg_replace('/(?<!^)[A-Z]/', '_$0', $segment));
        }

        for ($length = count($segments); $length >= 1; $length--) {
            $table = SchemaMeta::resolve(implode('_', array_slice($segments, 0, $length)));
            if ($table !== null) {
                return $table;
            }
        }

        return null;
    }

    /**
     * Logic 方法里引用的表（模型类 → 模型 `$name` → 真实表名；外加 `Db::name()` / `Db::table()`）。
     *
     * @return array<int,string>
     */
    private static function ofLogic(string $logic, string $method, int $depth = 0): array
    {
        $body = Source::methodBody($logic, $method);
        if ($body === null) {
            return [];
        }

        $imports = Source::importsOf($logic);
        $tables  = [];

        preg_match_all('/([A-Z]\w*)::/', $body, $matches);
        foreach (array_unique($matches[1]) as $short) {
            $class = $imports[$short] ?? null;
            if ($class === null || !str_contains($class, '\\app\\model\\')) {
                continue;
            }
            $table = self::ofModel($class);
            if ($table !== null) {
                $tables[$table] = true;
            }
        }

        preg_match_all('/Db::(?:name|table)\(\s*[\'"]([\w]+)[\'"]/', $body, $matches);
        foreach ($matches[1] as $name) {
            $table = SchemaMeta::resolve($name);
            if ($table !== null) {
                $tables[$table] = true;
            }
        }

        // 门面转调：拆分后模型引用留在子域里，主类只剩一行 return。
        // 只跟纯门面（避免把协作类的表都算成本接口的主表），且限两跳防环。
        if ($depth < 2 && $tables === [] && Source::isFacade($body)
            && preg_match('/([A-Z]\w*)::(\w+)\s*\(/', $body, $m)
        ) {
            $target = Source::resolveRefClass($logic, $m[1]);
            if ($target !== null && $target !== $logic) {
                foreach (self::ofLogic($target, $m[2], $depth + 1) as $table) {
                    $tables[$table] = true;
                }
            }
        }

        return array_keys($tables);
    }

    /** 模型类 → 真实表名（模型只声明 `$name = 'crontab'`，前缀由连接配置补全） */
    private static function ofModel(string $class): ?string
    {
        try {
            $defaults = (new ReflectionClass($class))->getDefaultProperties();
        } catch (Throwable) {
            return null;
        }

        $name = $defaults['name'] ?? null;
        if (!is_string($name) || $name === '') {
            // 没声明 $name 时 think-orm 用类名转下划线（CrontabLog → crontab_log）
            $short = substr($class, (int)strrpos($class, '\\') + 1);
            $name  = strtolower((string)preg_replace('/(?<!^)[A-Z]/', '_$0', $short));
        }

        return SchemaMeta::resolve($name);
    }
}
