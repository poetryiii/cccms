<?php

declare(strict_types=1);

namespace plugin\cccms\support\OpenApi;

use ReflectionClass;
use ReflectionMethod;
use Throwable;

/**
 * 源码反射工具：方法体切片、`use` 导入解析、门面判定与同族类解析。
 *
 * `OpenApi` 的静态推断全部建立在读源码上 —— 反射只给行号，参数名、类型、
 * 是否有默认值都得回到方法体里找。这些读法集中在这里，是为了让参数推断
 * （`Params`）与主表推断（`Tables`）共用**同一份行缓存**和**同一套命名空间
 * 解析规则**：两边各写一份正则的后果是，拆分出来的子域类只能被其中一边看见。
 */
final class Source
{
    /**
     * 源码文件缓存：`文件路径` => 行数组。
     *
     * 同一请求里同一个文件会被反射很多次（一个控制器十几个方法、一个 Logic 被
     * 多个接口引用），每次 `file()` 会让文档页在几百条路由下明显变慢。
     *
     * @var array<string, array<int, string>>
     */
    private static array $lines = [];

    /** 方法体源码（含大括号，按反射给的行号切片） */
    public static function methodBody(string $class, string $method): ?string
    {
        try {
            $ref = new ReflectionMethod($class, $method);
        } catch (Throwable) {
            return null;
        }

        $file  = $ref->getFileName();
        $start = $ref->getStartLine();
        $end   = $ref->getEndLine();
        if ($file === false || $start === false || $end === false || !is_file($file)) {
            return null;
        }

        if (!isset(self::$lines[$file])) {
            $lines = file($file);
            if ($lines === false) {
                return null;
            }
            self::$lines[$file] = $lines;
        }

        return implode('', array_slice(self::$lines[$file], $start - 1, $end - $start + 1));
    }

    /**
     * 类所在文件顶部的 `use` 语句：短类名 => 完整类名。
     *
     * 只解析命名空间级 use（本项目没有 function / const 导入），够定位 Logic / Model / DTO。
     *
     * @return array<string,string>
     */
    public static function importsOf(string $class): array
    {
        try {
            $file = (new ReflectionClass($class))->getFileName();
        } catch (Throwable) {
            return [];
        }
        if ($file === false || !is_file($file)) {
            return [];
        }

        return self::fileImports($file);
    }

    /**
     * 指定文件顶部的 `use` 语句：短类名 => 完整类名。
     *
     * trait / 父类里的方法体按**方法所在文件**解析导入 —— PHP 的
     * `getDeclaringClass()` 对 trait 方法返回的是使用方，按类解析会漏掉
     * 写在 trait 文件里的 use。
     *
     * @return array<string,string>
     */
    public static function fileImports(string $file): array
    {
        $source = (string)file_get_contents($file);
        preg_match_all('/^use\s+([^;]+);/m', $source, $matches);

        $imports = [];
        foreach ($matches[1] as $raw) {
            $raw   = trim($raw);
            $alias = null;
            if (preg_match('/^(.+?)\s+as\s+(\w+)$/i', $raw, $m) === 1) {
                $raw   = trim($m[1]);
                $alias = $m[2];
            }
            $short             = $alias ?? substr($raw, (int)strrpos($raw, '\\') + 1);
            $imports[$short]   = $raw;
        }

        return $imports;
    }

    /**
     * 方法里声明为数组的参数名（`paginate(array $params)` → `['params']`）。
     *
     * 无类型参数也算：老代码把 `$params` 裸着传是常态，漏了它就读不到过滤条件。
     *
     * @return list<string>
     */
    public static function arrayParamVars(string $class, string $method): array
    {
        try {
            $ref = new ReflectionMethod($class, $method);
        } catch (Throwable) {
            return [];
        }

        $vars = [];
        foreach ($ref->getParameters() as $param) {
            $type = $param->getType();
            if ($type === null || ($type instanceof \ReflectionNamedType && $type->getName() === 'array')) {
                $vars[] = $param->getName();
            }
        }

        return $vars;
    }

    /**
     * 方法体是否只是「一行转调」（拆分后主类保留的对外门面）。
     *
     * 只对纯门面做透传：带业务代码的方法不跟，否则会把无关的协作类参数也算进来。
     */
    public static function isFacade(string $body): bool
    {
        $open  = strpos($body, '{');
        $close = strrpos($body, '}');
        if ($open === false || $close === false || $close <= $open) {
            return false;
        }

        $inner = trim(substr($body, $open + 1, $close - $open - 1));

        return (bool)preg_match('/^(?:return\s+)?[A-Z]\w*::\w+\s*\([^;]*\);$/s', $inner);
    }

    /**
     * 方法体里引用的同族类全名（`AccountOAuthLogic` → `plugin\...\logic\AccountOAuthLogic`）。
     *
     * 先查 use 导入，再退回当前类的命名空间 —— 同目录的子域类不需要 use，
     * 只按 imports 解析会漏掉拆分出来的全部协作者。
     */
    public static function resolveRefClass(string $from, string $short): ?string
    {
        $imports = self::importsOf($from);
        if (isset($imports[$short]) && class_exists($imports[$short])) {
            return $imports[$short];
        }

        $pos = strrpos($from, '\\');
        if ($pos === false) {
            return null;
        }

        $candidate = substr($from, 0, $pos + 1) . $short;

        return class_exists($candidate) ? $candidate : null;
    }

    /** 从 `(int)$request->get('x')` 这类前置强转推断参数类型 */
    public static function inferType(string $body, int $offset): string
    {
        $prefix = substr($body, max(0, $offset - 12), 12);

        return match (true) {
            (bool)preg_match('/\(int\)\s*$/', $prefix) => 'integer',
            (bool)preg_match('/\(float\)\s*$/', $prefix) => 'number',
            (bool)preg_match('/\(bool\)\s*$/', $prefix) => 'boolean',
            default => 'string',
        };
    }
}
