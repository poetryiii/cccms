<?php

declare(strict_types=1);

namespace plugin\cccms\support\OpenApi;

use ReflectionClass;
use ReflectionMethod;
use Throwable;
use plugin\cccms\support\SchemaMeta;

/**
 * 请求参数推断：从控制器方法体、入参值对象、被转调的 Logic 方法体里静态读参数。
 *
 * 三条来源按顺序合并，同名同位置只保留先出现的：
 *   ① 控制器方法体的 `$request->get/post/input/all('x', 默认值)`；
 *   ② `XxxInput::fromRequest($request)` 的值对象（`InputField::string($raw, '键名', ...)`）；
 *   ③ 整包透传时（`$request->get()` 无参）顺着 `XxxLogic::method($params)` 再读一层。
 *
 * 全是启发式：读不出来就不写，宁缺不猜 —— `check()` 只把结构性不一致当错误，
 * 参数覆盖度不做门禁（否则会逼着大家给启发式打补丁）。
 */
final class Params
{
    /**
     * 控制器动作能静态读到的参数。
     *
     * @return array{items:array<int,array<string,mixed>>,unbounded:bool}
     */
    public static function of(string $controller, string $action): array
    {
        $body = Source::methodBody($controller, $action);
        if ($body === null) {
            return ['items' => [], 'unbounded' => false];
        }

        // 整包透传：参数在 Logic 里才被拆开，这里只能先拿参数名
        $unbounded = (bool)preg_match('/[$]request->(?:get|post|input|all)\(\s*\)/', $body);

        $items = [];
        $seen  = [];
        preg_match_all(
            '/[$]request->(get|post|input|all)\(\s*[\'"]([\w.]+)[\'"]\s*(?:,\s*([^)]*))?\)/',
            $body,
            $matches,
            PREG_SET_ORDER | PREG_OFFSET_CAPTURE
        );

        foreach ($matches as $match) {
            $accessor   = $match[1][0];
            $name       = $match[2][0];
            $hasDefault = isset($match[3]) && (int)$match[3][1] >= 0 && trim($match[3][0]) !== '';
            $in         = $accessor === 'post' ? 'body' : 'query';
            $key        = $in . ':' . $name;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            $items[] = [
                'name' => $name,
                'in' => $in,
                'type' => Source::inferType($body, (int)$match[0][1]),
                // 有默认值 = 可省略；没有默认值就是必填
                'required' => !$hasDefault,
            ];
        }

        // 取参搬进值对象后方法体里没有 `$request->post('x')`：顺着一层 DTO 读回来。
        // 两条路径合并（同名同位置保留先出现的），控制器里混用两种写法也不会漏。
        return ['items' => self::merge($items, self::fromInput($controller, $body)), 'unbounded' => $unbounded];
    }

    /**
     * 从入参值对象里读请求体参数（`XxxInput::fromRequest($request)` → `fromArray()`）。
     *
     * 只认 `support/input/InputField` 的取值方法：字段名是第一个字符串实参，
     * 必填是第三个实参为 `true`（`idFromRequest()` 取行标识，恒定必填）。
     * 值对象里若有自定义转换（不走 InputField），静态读不出来 —— 宁可不写，也不猜。
     *
     * @return array<int,array<string,mixed>>
     */
    public static function fromInput(string $controller, string $body): array
    {
        $methodFile = null;
        if (preg_match('/([A-Z]\w*Input)::fromRequest\s*\(/', $body, $matched) !== 1) {
            // 方法体收进 trait / 父类（`$this->categoryCreate($request)`）的入口：顺着这一跳进去再找。
            // DTO 的 use 写在方法体所在文件（trait）—— PHP 对 trait 方法的 getDeclaringClass()
            // 返回使用方，按类解析导入会漏，所以这里按**文件**解析。
            if (preg_match('/[$]this->(\w+)\s*\(\s*[$]request\s*[,)]/', $body, $delegate) !== 1) {
                return [];
            }

            try {
                $ref        = new ReflectionMethod($controller, $delegate[1]);
                $methodFile = $ref->getFileName();
            } catch (Throwable) {
                return [];
            }

            $body = Source::methodBody($controller, $delegate[1]) ?? '';
            if (preg_match('/([A-Z]\w*Input)::fromRequest\s*\(/', $body, $matched) !== 1) {
                return [];
            }
        }

        if ($methodFile === null) {
            try {
                $methodFile = (new ReflectionClass($controller))->getFileName();
            } catch (Throwable) {
                return [];
            }
        }
        if ($methodFile === false || !is_file($methodFile)) {
            return [];
        }

        $class = Source::fileImports($methodFile)[$matched[1]] ?? null;
        if ($class === null) {
            // use 没写全的兜底：DTO 与控制器同命名空间（同目录协作类不需要 use）
            $pos       = strrpos($controller, '\\');
            $candidate = ($pos === false ? '' : substr($controller, 0, $pos + 1)) . $matched[1];
            $class     = class_exists($candidate) ? $candidate : null;
        }
        if ($class === null || !class_exists($class)) {
            return [];
        }

        $source = Source::methodBody($class, 'fromArray');
        if ($source === null) {
            return [];
        }

        preg_match_all(
            '/InputField::(string|int|enumInt|stringEnum|intList|stringList|bool|json|idFromRequest)\s*\(([^;]*?)\)/',
            $source,
            $calls,
            PREG_SET_ORDER
        );

        $items = [];
        $seen  = [];
        foreach ($calls as $call) {
            $accessor = $call[1];
            $args     = array_map('trim', explode(',', $call[2]));

            if ($accessor === 'idFromRequest') {
                $name = 'id';
            } elseif (preg_match('/[\'"](\w+)[\'"]/', $args[1] ?? '', $nameMatch) === 1) {
                $name = $nameMatch[1];
            } else {
                continue;
            }
            if (isset($seen[$name])) {
                continue;
            }
            $seen[$name] = true;

            $param = [
                'name'     => $name,
                'in'       => 'body',
                'type'     => self::inputType($accessor),
                'required' => $accessor === 'idFromRequest'
                    || (isset($args[2]) && $args[2] === 'true'),
            ];

            if ($accessor === 'intList') {
                $param['items'] = ['type' => 'integer'];
            } elseif ($accessor === 'stringList') {
                $param['items'] = ['type' => 'string'];
            } elseif (($accessor === 'enumInt' || $accessor === 'stringEnum') && isset($args[2])) {
                // `self::STATUS` → [0, 1]；有值就带上 enum，主表列有更细的标签时由 enrich() 覆盖
                $enum = self::constValue($class, $args[2]);
                if ($enum !== []) {
                    $param['enum'] = array_map(static fn (mixed $value): array => ['value' => $value], $enum);
                }
            }

            $items[] = $param;
        }

        return $items;
    }

    /**
     * 控制器把整个查询串透传给 Logic 时，从 Logic 方法体里补参数。
     *
     * 只读签名里声明为数组的参数（`$params['x']`），并且只取 query —— 写接口的
     * `$request->post()` 透传走 `$data['x']` 且中间常经过白名单，静态读出来也未必准，
     * 索性不猜。`PageInput::of()` / `PageQuery::paginate()` 隐含 page / limit，单独补上。
     *
     * @return array<int,array{name:string,in:string,type:string,required:bool}>
     */
    public static function fromLogic(string $controller, string $action): array
    {
        $found = [];
        foreach (Tables::logicTargets($controller, $action) as $target) {
            self::collect($target['class'], $target['method'], $found, 0);
        }

        return array_values($found);
    }

    /**
     * 收集一个 Logic 方法（含它 `self::helper($params)` 调用的同族方法）读取的参数。
     *
     * 递归限两跳：`paginate()` 把过滤条件委托给 `filtered($params)` 是常见写法，
     * 再往下就是层层抽象，读出来的东西也不再可信。
     *
     * @param array<string,array{name:string,in:string,type:string,required:bool}> $found
     */
    private static function collect(string $class, string $method, array &$found, int $depth): void
    {
        $body = Source::methodBody($class, $method);
        if ($body === null) {
            return;
        }

        $vars = Source::arrayParamVars($class, $method);
        foreach ($vars as $var) {
            preg_match_all('/[$]' . preg_quote($var, '/') . '\s*\[\s*[\'"]([\w]+)[\'"]\s*\]/', $body, $m);
            foreach ($m[1] as $name) {
                $found[$name] ??= ['name' => $name, 'in' => 'query', 'type' => 'string', 'required' => false];
            }
        }

        // 只读分页入口都在 PageQuery 上（paginate / paginateWithTotal / synthetic），
        // 直接调 PageInput::of() 也必须识别：三者都隐含 page / limit。
        if (
            str_contains($body, 'PageInput::of(')
            || str_contains($body, 'PageQuery::paginate(')
            || str_contains($body, 'PageQuery::paginateWithTotal(')
            || str_contains($body, 'PageQuery::synthetic(')
        ) {
            $found['page']  ??= ['name' => 'page', 'in' => 'query', 'type' => 'integer', 'required' => false];
            $found['limit'] ??= ['name' => 'limit', 'in' => 'query', 'type' => 'integer', 'required' => false];
        }

        if ($depth >= 2) {
            return;
        }

        // 门面转调：大文件拆分后，主类只剩一行 `return AccountOAuthLogic::authUrl($params, ...)`。
        // 不顺着这一跳走下去，契约会退化成「无参数」——接口还在，但文档里什么都看不到。
        $facade = Source::isFacade($body);

        foreach ($vars as $var) {
            preg_match_all('/self::(\w+)\s*\(\s*[$]' . preg_quote($var, '/') . '\s*[,)]/', $body, $m);
            foreach (array_unique($m[1]) as $next) {
                self::collect($class, $next, $found, $depth + 1);
            }

            if (!$facade) {
                continue;
            }

            if (preg_match('/([A-Z]\w*)::(\w+)\s*\(\s*[$]' . preg_quote($var, '/') . '\s*[,)]/', $body, $m2)) {
                $target = Source::resolveRefClass($class, $m2[1]);
                if ($target !== null && $target !== $class) {
                    self::collect($target, $m2[2], $found, $depth + 1);
                }
            }
        }
    }

    /**
     * 合并参数列表（同名同位置只保留先出现的）。
     *
     * @param  array<int, array<string, mixed>> $base
     * @param  array<int, array<string, mixed>> $extra
     * @return array<int, array<string, mixed>>
     */
    public static function merge(array $base, array $extra): array
    {
        $seen = [];
        foreach ($base as $param) {
            $seen[$param['in'] . ':' . $param['name']] = true;
        }
        foreach ($extra as $param) {
            $key = $param['in'] . ':' . $param['name'];
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $base[]     = $param;
        }

        return $base;
    }

    /**
     * 给参数补枚举值 / 说明。
     *
     * 优先用「该接口主表」的同名列；拿不到主表时退回跨表口径一致的列
     * （`status` / `type` 各表不同，`SchemaMeta::sharedEnum()` 会返回空，不写错的值域）。
     *
     * @param  array{name:string,in:string,type:string,required:bool,items?:array<string,mixed>,enum?:array<int,array<string,mixed>>} $param
     * @return array<string,mixed>
     */
    public static function enrich(array $param, ?string $table): array
    {
        $column = $table !== null ? (SchemaMeta::table($table)[$param['name']] ?? null) : null;

        if ($column === null) {
            $enum = SchemaMeta::sharedEnum($param['name']);
            if ($enum !== []) {
                $param['enum'] = $enum;
            }

            return $param;
        }

        if ($column['comment'] !== '') {
            $param['description'] = $column['comment'];
        }
        if ($column['enum'] !== []) {
            $param['enum'] = $column['enum'];
        }
        // 方法体里没有强转可读时（Logic 透传参数），用列类型兜底
        if ($param['type'] === 'string' && $column['type'] !== 'string') {
            $param['type'] = $column['type'];
        }

        return $param;
    }

    /** InputField 取值方法 → OpenAPI 基础类型 */
    private static function inputType(string $accessor): string
    {
        return match ($accessor) {
            'int', 'enumInt', 'idFromRequest' => 'integer',
            'intList', 'stringList'           => 'array',
            'bool'                            => 'boolean',
            'json'                            => 'object',
            default                           => 'string',
        };
    }

    /**
     * 读值对象里的类常量（`InputField::enumInt($raw, 'status', self::STATUS)` → [0, 1]）。
     *
     * @return list<mixed>
     */
    private static function constValue(string $class, string $expression): array
    {
        if (preg_match('/self::(\w+)/', $expression, $matched) !== 1) {
            return [];
        }

        try {
            $value = (new ReflectionClass($class))->getConstant($matched[1]);
        } catch (Throwable) {
            return [];
        }

        return is_array($value) ? array_values($value) : [];
    }
}
