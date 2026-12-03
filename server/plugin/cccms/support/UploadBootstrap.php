<?php

declare(strict_types=1);

namespace plugin\cccms\support;

use Throwable;
use Webman\Bootstrap;
use Workerman\Protocols\Http;
use Workerman\Timer;
use Workerman\Worker;

/**
 * 启动时确保上传临时目录有效，并在运行期持续兜底。
 *
 * ## 为什么要这一层
 *
 * Workerman 解析 multipart 上传时用 `tempnam(HTTP::uploadTmpDir(), 'workerman.upload.')`
 * 给每个上传文件落临时文件；而 `HTTP::uploadTmpDir()` 默认取 `upload_tmp_dir` ini 配置，
 * 没有才回退 `sys_get_temp_dir()`。**如果那个目录不存在 / 不可写 / 写满**，
 * `tempnam()` 会回退到系统临时目录并抛一条 notice —— 而 webman 的全局错误处理器
 * （`support/bootstrap.php`）把任何 notice 都转成 `ErrorException`，于是上传直接 500：
 *
 *   `tempnam(): file created in the system's temporary directory`
 *
 * ## 为什么不能只检查一次
 *
 * 目录本身是运行期资产：清理脚本、手动 `rm -rf runtime`、磁盘重新挂载都会让它失效，
 * 而 `Http::$uploadTmpDir` 是**进程级静态属性**，一旦指过去就不会自己纠回来 ——
 * 表现就是「上传一直 500，重启进程才好」。所以这里两层：
 *
 *   1. 启动挑目录：逐个候选**真写**一次探针，第一个写成功的才采信；
 *   2. 运行期巡检：目录没了/写不进就重挑一次，自愈窗口 <= WATCH_INTERVAL 秒。
 */
class UploadBootstrap implements Bootstrap
{
    /** 巡检间隔（秒）：够短，让「目录被删」最多影响一分钟；够长，一分钟一次写探针可忽略 */
    private const WATCH_INTERVAL = 60;

    public static function start(?Worker $worker): void
    {
        self::apply();

        // CLI / 测试进程没有事件循环，挂不上定时器（也不需要）
        if ($worker === null) {
            return;
        }

        try {
            Timer::add(self::WATCH_INTERVAL, static function (): void {
                self::ensure();
            });
        } catch (Throwable) {
            // 没有可用事件循环时 Timer 会抛错，启动流程不该因此中断
        }
    }

    /**
     * 请求内兜底：当前目录不可用就立刻重挑一个。
     *
     * 单独拆出来是因为 multipart 的解析时机在**中间件**里（`Request` 对 body 是惰性的，
     * 第一次 `post()` / `file()` 才解析，见 {@see \plugin\cccms\app\middleware\UploadTmpGuard}）。
     * 那次请求等不了 60 秒的巡检周期，必须当场修好。
     */
    public static function ensure(): void
    {
        if (self::probe(Http::uploadTmpDir())) {
            return;
        }

        self::apply();
    }

    /**
     * 按候选顺序挑第一个**真能落盘**的目录并设为上传临时目录，返回选中的目录。
     *
     * 全部候选都不可用时不动现有设置（返回 workerman 当前值）—— 让真正的错误
     * 在第一次上传时如实暴露，而不是悄悄换到一个"看起来能用"的目录。
     *
     * @param list<string>|null $candidates 仅供用例注入；生产走 {@see self::candidates()}
     */
    public static function apply(?array $candidates = null): string
    {
        foreach ($candidates ?? self::candidates() as $dir) {
            if (self::probe($dir)) {
                Http::uploadTmpDir($dir);

                return $dir;
            }
        }

        return Http::uploadTmpDir();
    }

    /**
     * 候选目录：ini 配置 → 应用 runtime → 系统临时目录。
     *
     * 顺序有讲究：ini 是运维显式配置的意图，优先尊重；runtime 由应用自管、容量可控，
     * 所以排在系统临时目录（可能在小容量 tmpfs 上）之前。
     *
     * @return list<string>
     */
    private static function candidates(): array
    {
        $dirs = [
            (string)ini_get('upload_tmp_dir'),
            runtime_path() . DIRECTORY_SEPARATOR . 'upload-tmp',
            (string)sys_get_temp_dir(),
        ];

        return array_values(array_unique(array_filter(
            $dirs,
            static fn (string $dir): bool => $dir !== ''
        )));
    }

    /**
     * 试写一个临时文件再删掉，确认目录**真的**能落文件。
     *
     * 三个坑，缺一个就会误判：
     *   1. `is_writable()` 会撒谎 —— 只读挂载、ACL 收紧、磁盘写满都照样返回 true，
     *      要等 `tempnam()` 真正 open 失败才暴露；
     *   2. `tempnam()` 写不进目标目录时**不返回 false**，而是回退系统临时目录并返回
     *      那里的路径（顺手发一条 notice，正是上传 500 的源头）—— 所以必须核对落点；
     *   3. 目录不存在时要能自己建（runtime 被整个清掉的情况）。
     *
     * `@` 抑制是必须的：探针失败本身就是预期分支，不能让 webman 的错误处理器
     * 把它转成 ErrorException 把启动流程打断。
     */
    private static function probe(string $dir): bool
    {
        if ($dir === '') {
            return false;
        }
        if (!@is_dir($dir) && !@mkdir($dir, 0700, true) && !@is_dir($dir)) {
            return false;
        }

        $real = realpath($dir);
        if ($real === false) {
            return false;
        }

        $file = @tempnam($real, 'probe.');
        if ($file === false) {
            return false;
        }

        // 落点必须就在目标目录里；回退到系统临时目录的"假成功"要判掉
        $landed = realpath(dirname($file));
        @unlink($file);

        return $landed !== false && strcasecmp($landed, $real) === 0;
    }
}
