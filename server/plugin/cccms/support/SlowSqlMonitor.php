<?php

declare(strict_types=1);

namespace plugin\cccms\support;

use support\Log;
use think\facade\Db;
use Throwable;
use Webman\Bootstrap;
use Workerman\Worker;

/**
 * 慢 SQL 埋点：耗时超过 `log.slow_threshold` 的语句写 `slow` channel。
 *
 * ## 为什么需要
 *
 * 原来只能看到「接口慢」（`OperationLog::alertSlow`）与 MySQL 全局累计的
 * `Slow_queries`，定位不到**哪条 SQL**慢 —— 尤其是一个接口里十几条查询的场景。
 * 这里在进程启动时注册 `Db::listen`，把超阈值的语句连同请求路径一起落到 `slow.log`，
 * 与慢接口告警同一个 channel / 同一个阈值，`tail` 与采集都只有一处。
 *
 * ## 关键取舍
 *
 * 1. **阈值不是每条 SQL 都取一次**：`SysConfig` 在 HTTP 请求里有请求级 memo（一次请求一次 Redis），
 *    但队列 / crontab 进程没有请求对象，每次调用都会真的问一次 Redis —— 监听器挂在**每条 SQL** 上，
 *    那样等于给每条语句加一次往返。因此这里再加一层进程内 memo（`THRESHOLD_TTL`），
 *    代价是改阈值最多 `THRESHOLD_TTL` 秒后生效；日志阈值不是业务语义，这个延迟可以接受。
 * 2. **防递归**：`SysConfig` 缓存未命中时要查库，那条 SELECT 又会触发监听 → 再读配置。
 *    用 `$busy` 重入标记直接把监听器自己触发的查询放过去。
 * 3. **监听器绝不能影响业务**：整段 try/catch 吞掉，日志写失败也只是少一条告警。
 * 4. **只记 SQL 本身**：`CONNECT:` 这类取数不是语句，跳过；SQL 截断到 2000 字符，
 *    避免一条多值 INSERT 把日志文件撑大。
 */
final class SlowSqlMonitor implements Bootstrap
{
    /** 单条 SQL 在日志里的最大长度（字符） */
    private const SQL_MAX_LENGTH = 2000;

    /** 阈值进程内 memo 秒数：让队列进程不必每条 SQL 都问一次 Redis，改配置最多迟这么久生效 */
    private const THRESHOLD_TTL = 30;

    /**
     * 「是否正在监听器内部」的执行上下文键（防 SysConfig 查库 → 又触发监听 → 无限递归）。
     *
     * 用协程上下文而不是进程级静态 bool：协程 A 进入监听器后让出，协程 B 的 SQL
     * 会被误判为「重入」而整段跳过，慢查询日志随机丢失。
     */
    private const BUSY_KEY = 'cccms.slow_sql_busy';

    /** 阈值 memo（毫秒，0 = 关闭） */
    private static ?int $threshold = null;
    private static int $thresholdAt = 0;

    /** 当前进程名：没有请求上下文时用它区分是队列 / 定时任务 / CLI */
    private static string $process = 'cli';

    public static function start($worker): void
    {
        // 队列 / 定时任务进程也有 DB 访问，日志里要能区分来源（HTTP 进程则用请求路径）
        self::$process = $worker instanceof Worker ? (string)$worker->name : 'cli';

        Db::listen(static function ($sql, $runtime, $master = null): void {
            if (ExecutionContext::get(self::BUSY_KEY, false)) {
                return;
            }

            $sql = (string)$sql;
            if ($sql === '' || str_starts_with($sql, 'CONNECT:')) {
                return;
            }

            ExecutionContext::set(self::BUSY_KEY, true);

            try {
                $threshold = self::threshold();
                if ($threshold <= 0) {
                    return;
                }

                $cost = (int)round((float)$runtime * 1000);
                if ($cost < $threshold) {
                    return;
                }

                Log::channel('slow')->warning(sprintf(
                    'slow sql %dms%s %s',
                    $cost,
                    self::context(),
                    mb_substr($sql, 0, self::SQL_MAX_LENGTH)
                ));
            } catch (Throwable) {
                // 埋点失败不影响业务（写日志本身也可能因为磁盘满失败）
            } finally {
                ExecutionContext::remove(self::BUSY_KEY);
            }
        });
    }

    /** 当前阈值（毫秒，0 = 关闭）：进程内最多每 `THRESHOLD_TTL` 秒问一次 Redis */
    private static function threshold(): int
    {
        $now = time();
        if (self::$threshold !== null && $now - self::$thresholdAt < self::THRESHOLD_TTL) {
            return self::$threshold;
        }

        self::$threshold   = SysConfig::getInt('log.slow_threshold', 0);
        self::$thresholdAt = $now;

        return self::$threshold;
    }

    /**
     * 当前执行上下文（请求路径 / 队列进程）：队列与定时任务里没有请求对象，只保留进程名。
     */
    private static function context(): string
    {
        try {
            $request = request();
            if (is_object($request) && method_exists($request, 'path')) {
                return '[' . (string)$request->method() . ' ' . (string)$request->path() . ']';
            }
        } catch (Throwable) {
            // 没有请求上下文（CLI / 队列）：落到下面的兜底
        }

        return '[' . self::$process . ']';
    }
}
