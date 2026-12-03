<?php

declare(strict_types=1);

namespace plugin\cccms\support;

use support\Redis;
use think\facade\Db;
use Throwable;
use WeakMap;

/**
 * 系统配置读取（sys_config）。
 *
 * 取数顺序：请求级 memo（同一次请求内只取一次）→ Redis（跨进程共享）→ MySQL。
 *
 * 这里**刻意不做进程内缓存**：webman 的 worker 是长驻进程，静态属性会跨请求存活，
 * 一旦缓存住就会让「后台改了配置却不生效」，直到 TTL 过期或重启。
 * 但「同一次请求内」是一致的：`RateLimiter` / `Maintenance` / `OperationLog` / `CheckLogin`
 * 一个请求里会把同一个 key 读 8~10 次，全部走 Redis 往返属实浪费。
 * 所以用 `WeakMap<Request, array>` 做**请求级** memo —— 请求对象释放即回收，
 * 语义恰好等于「本次请求内一致」，跨请求仍然每次都问 Redis，改配置立即生效不受影响。
 *
 * **缓存击穿防护（R-08）**：整表缓存的 key 过期（或 Redis 冷启动）的一瞬间，
 * 并发请求会同时查库回填。虽然配置表很小，但它是**所有业务读取的前置依赖**，
 * 长驻 worker 下每个请求都要走这条链路，因此回填前加一把短锁（SET NX EX）：
 * 只有抢到锁的请求查库并回填，其余请求**短暂等待后二次读缓存**，仍拿不到就直读库兜底
 * （fail-open，绝不把业务阻塞在锁上）。Redis 不可用时与加锁前完全一致地降级读库。
 *
 * 读取异常一律降级（返回默认值），不能让「配置」把业务打挂。
 */
final class SysConfig
{
    /** 整表缓存键（保持原名：外部监控与既有用例都认这个 key） */
    private const CACHE_KEY = 'cccms:config:all';

    private const CACHE_TTL = 300;

    /** 回填互斥锁（仅用于防击穿，业务语义上不占任何资源） */
    private const LOCK_KEY = 'cccms:config:lock';

    /** 本进程持有的锁凭证（释放时用它判断「还是不是我的锁」） */
    private static ?string $lockToken = null;
    /** 锁 TTL：比一次回填（一条小表 SELECT）长得多，又能在持锁进程崩溃时自动释放 */
    private const LOCK_TTL = 5;
    /** 抢不到锁时的等待时长（微秒）：等一次回填 + 二次读缓存，之后立即兜底 */
    private const LOCK_WAIT_US = 20000;

    /**
     * 请求级 memo：键是 Request 对象，请求结束即被 GC 回收。
     *
     * @var WeakMap<object,array<string,string>>|null
     */
    private static ?WeakMap $memo = null;

    /** 整表缓存键（单租户部署没有按租户分键的问题） */
    private static function cacheKey(): string
    {
        return self::CACHE_KEY;
    }

    /** @return array<string,string> 当前生效的全部配置（name => value） */
    public static function all(): array
    {
        $request = self::currentRequest();
        if ($request === null) {
            // CLI / 队列进程没有请求上下文：每次都取最新（这些进程本来也不高频）
            return self::load();
        }

        self::$memo ??= new WeakMap();
        if (isset(self::$memo[$request])) {
            return self::$memo[$request];
        }

        return self::$memo[$request] = self::load();
    }

    /**
     * 走「Redis → MySQL」真正取一次全量配置。
     *
     * @return array<string,string>
     */
    private static function load(): array
    {
        $cached = self::fromCache();
        if ($cached !== null) {
            return $cached;
        }

        $lock = self::acquireLock();

        // Redis 不可用：与加锁前行为一致 —— 直接读库，不写缓存（避免把故障固化 5 分钟）
        if ($lock === null) {
            return self::fromDatabase() ?? [];
        }

        // 锁被别的请求持有：等它回填完再读一次缓存，仍无则直读库兜底（fail-open）
        if ($lock === false) {
            return self::waitForRefill();
        }

        try {
            $map = self::fromDatabase();
            if ($map === null) {
                return [];
            }

            self::toCache($map);
            return $map;
        } finally {
            self::releaseLock();
        }
    }

    public static function get(string $name, mixed $default = null): mixed
    {
        $value = self::all()[$name] ?? null;
        return ($value === null || $value === '') ? $default : $value;
    }

    public static function getString(string $name, string $default = ''): string
    {
        return (string)self::get($name, $default);
    }

    public static function getInt(string $name, int $default = 0): int
    {
        $value = self::get($name, $default);
        return is_numeric($value) ? (int)$value : $default;
    }

    public static function getBool(string $name, bool $default = false): bool
    {
        $value = (string)self::get($name, $default ? '1' : '0');
        return in_array(strtolower($value), ['1', 'true', 'on', 'yes'], true);
    }

    /**
     * 逗号分隔的扩展名白名单（upload.ext_allow / upload.image_ext）：去前导点并转小写归一
     *
     * @return list<string>
     */
    public static function getList(string $name): array
    {
        $raw = self::getString($name);
        if ($raw === '') {
            return [];
        }
        $items = array_map(static fn (string $v): string => strtolower(ltrim(trim($v), '.')), explode(',', $raw));
        return array_values(array_filter($items, static fn (string $v): bool => $v !== ''));
    }

    /**
     * 多行文本 → 字符串列表（一行一条，去掉空白与空行）。纯函数，便于单测。
     *
     * 与 getList 的区别：getList 按英文逗号拆（用于扩展名这类单行值），
     * 这里按换行拆（用于白名单这类「一行一条」的路径/地址）。不转小写 ——
     * 大小写归一由消费方决定（如 RateLimiter::matchesWhitelist 自行 strtolower）。
     *
     * @return list<string>
     */
    public static function splitLines(string $raw): array
    {
        $items = preg_split('/\r\n|\r|\n/', $raw) ?: [];
        $items = array_map(static fn (string $v): string => trim($v), $items);

        return array_values(array_filter($items, static fn (string $v): bool => $v !== ''));
    }

    /**
     * 多行配置（textarea，一行一条，如 security.rate_limit_whitelist）
     *
     * @return list<string>
     */
    public static function getLines(string $name): array
    {
        return self::splitLines(self::getString($name));
    }

    /**
     * 读取敏感配置（type=password）。
     *
     * 配置值以明文存储，读取即原样返回；为空时回退默认值。
     */
    public static function getSecret(string $name, string $default = ''): string
    {
        $value = (string)self::get($name, '');

        return $value === '' ? $default : $value;
    }

    /** 保存配置后调用：清掉 Redis 缓存，各进程下一个请求即拿到新值。 */
    public static function flush(): void
    {
        try {
            Redis::del(self::CACHE_KEY);
        } catch (Throwable) {
            // Redis 不可用时忽略：靠 TTL 自然过期
        }

        // 同一个请求里刚存完配置又立刻读回来（保存后回显）时必须看到新值，
        // 否则请求级 memo 会把保存前的旧值还回去
        $request = self::currentRequest();
        if ($request !== null && self::$memo !== null) {
            unset(self::$memo[$request]);
        }
    }

    /**
     * 当前请求对象（没有请求上下文时返回 null）。
     *
     * `request()` 在没有 worker / CLI 下可能未定义或抛错，这里统一吞掉：
     * 拿不到就当作「无请求上下文」，退化成每次都取最新的老行为。
     */
    private static function currentRequest(): ?object
    {
        if (!function_exists('request')) {
            return null;
        }

        try {
            $request = request();
        } catch (Throwable) {
            return null;
        }

        return is_object($request) ? $request : null;
    }

    /**
     * 抢回填锁。
     *
     * `SET NX EX` 是原子操作，跨 phpredis / predis 行为一致（与 RateLimiter 用 INCR 的取舍相同，
     * 不引入 Lua 脚本）。返回 true = 抢到；false = 被别人持有；null = Redis 不可用（调用方降级直读库）。
     */
    private static function acquireLock(): ?bool
    {
        $token = bin2hex(random_bytes(8));

        try {
            $ok = (bool)Redis::set(self::LOCK_KEY, $token, 'EX', self::LOCK_TTL, 'NX');
            if ($ok) {
                self::$lockToken = $token;
            }

            return $ok;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * 释放回填锁；释放失败不影响正确性（靠 LOCK_TTL 自然过期）。
     *
     * 必须比对凭证后删除：锁 TTL 只有 5 秒，回填慢一点就会过期，此时锁可能已被别的
     * 请求抢到 —— 无条件 DEL 会把**别人的锁**删掉，防击穿就失效了。
     */
    private static function releaseLock(): void
    {
        $token = self::$lockToken;
        self::$lockToken = null;
        if ($token === null) {
            return;
        }

        try {
            Redis::eval(
                "if redis.call('get', KEYS[1]) == ARGV[1] then return redis.call('del', KEYS[1]) else return 0 end",
                1,
                self::LOCK_KEY,
                $token
            );
        } catch (Throwable) {
            // 忽略：锁会自然过期
        }
    }

    /**
     * 没抢到锁时的兜底路径：等一小会儿（让持锁者写完缓存）→ 二次读缓存 → 直读库。
     *
     * 兜底直查可能与持锁者重复一次查库，但代价只是一条小表 SELECT，
     * 远小于「所有并发一起查库」，而且**不会长时间阻塞请求**。
     *
     * @return array<string, mixed>
     */
    private static function waitForRefill(): array
    {
        usleep(self::LOCK_WAIT_US);

        $cached = self::fromCache();
        if ($cached !== null) {
            return $cached;
        }

        return self::fromDatabase() ?? [];
    }

    /**
     * 直查库取全量启用配置；失败返回 null，由调用方决定是否写缓存
     *
     * @return array<string, mixed>
     */
    private static function fromDatabase(): ?array
    {
        try {
            $rows = Db::name('config')
                ->where('status', 1)
                ->field('name,value')
                ->select()
                ->toArray();

            $map = [];
            foreach ($rows as $row) {
                $map[(string)$row['name']] = (string)($row['value'] ?? '');
            }

            return $map;
        } catch (Throwable) {
            return null;
        }
    }

    /** @return array<string,string>|null */
    private static function fromCache(): ?array
    {
        try {
            $raw = Redis::get(self::cacheKey());
        } catch (Throwable) {
            return null;
        }
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return null;
        }

        // 统一成 string => string：配置值全部以字符串存储，
        // 但 JSON 里可能被写成数字/布尔（手工改缓存、旧版本写入），这里一次性归一，
        // 让 `all()` 的返回类型与 `fromDatabase()` 保持完全一致
        $out = [];
        foreach ($data as $name => $value) {
            $out[(string)$name] = is_scalar($value) ? (string)$value : '';
        }

        return $out;
    }

    /** @param array<string, mixed> $map */
    private static function toCache(array $map): void
    {
        try {
            $key = self::cacheKey();
            Redis::setex($key, self::CACHE_TTL, (string)json_encode($map, JSON_UNESCAPED_UNICODE));
        } catch (Throwable) {
            // 缓存写失败不影响本次读取
        }
    }
}
