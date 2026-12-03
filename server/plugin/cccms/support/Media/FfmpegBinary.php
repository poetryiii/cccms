<?php

declare(strict_types=1);

namespace plugin\cccms\support\Media;

/**
 * ffmpeg / ffprobe 的**定位与可用性判定**（基座能力）。
 *
 * 为什么单独一层而不是塞进 `MediaProcessor`：
 *   - 定位逻辑（env → config → 自带二进制 → PATH）会被 `doctor` 的 `media` 分组直接复用，
 *     体检时不能连「探测一个视频」都跑一遍；
 *   - 「可用性」判定的坑最多（见 `binaryWorks()`），单独放一处，改的时候只改一处。
 *
 * 二进制不进 git：本地 `plugin/cccms/bin/{windows,linux}/` 有就直接用，
 * 缺失时从镜像拉一次并落盘缓存（见 `FfmpegDownloader`）。这样不依赖进程 PATH，
 * 也不会因为运维 upgrade 系统包而悄悄换版本。
 */

final class FfmpegBinary
{
    /** 测试注入（`MediaProcessor::setBinaries()` 转调这里） */
    private static ?string $ffmpegBin = null;

    private static ?string $ffprobeBin = null;

    /** 可用性缓存：一次请求内不重复 spawn 两个进程去跑 -version */
    private static ?bool $available = null;

    public static function setBinaries(?string $ffmpeg, ?string $ffprobe): void
    {
        self::$ffmpegBin = $ffmpeg;
        self::$ffprobeBin = $ffprobe;
        self::$available = null;
    }

    public static function ffmpeg(): string
    {
        return self::$ffmpegBin ?? self::resolve('ffmpeg');
    }

    public static function ffprobe(): string
    {
        return self::$ffprobeBin ?? self::resolve('ffprobe');
    }

    /**
     * 解析可执行文件路径：env/config 显式指定 → 自带二进制（缺失时下载）→ PATH。
     *
     * 显式指定但文件不存在时**不静默回退**：那是配置错误（`MediaChecker` 会报 error），
     * 悄悄改用自带二进制只会让「我明明配了为什么没生效」变成一个查不出来的问题。
     */
    private static function resolve(string $name): string
    {
        $configured = config('plugin.cccms.media.' . $name);
        if (is_string($configured) && trim($configured) !== '') {
            return trim($configured);
        }

        $bundled = self::bundledPath($name);

        // 本地缺失时从镜像拉一次（失败只告警）；仍然拿不到才回退 PATH
        if (!is_file($bundled) && FfmpegDownloader::ensure($name)) {
            clearstatcache(true, $bundled);
        }

        return is_file($bundled) ? $bundled : $name . (PHP_OS_FAMILY === 'Windows' ? '.exe' : '');
    }

    /**
     * 自带二进制的绝对路径（不判断存在性，`MediaChecker` 需要它来报「缺文件」）。
     *
     * 位置：`plugin/cccms/bin/{windows,linux}/{name}[.exe]`。
     */
    public static function bundledPath(string $name): string
    {
        $sub = PHP_OS_FAMILY === 'Windows' ? 'windows' : 'linux';
        $ext = PHP_OS_FAMILY === 'Windows' ? '.exe' : '';

        return dirname(__DIR__, 2) . '/bin/' . $sub . '/' . $name . $ext;
    }

    /**
     * 媒体能力是否可用：总开关 + `proc_open` 可用 + 两个二进制都真能执行。
     *
     * 一次请求内缓存：上传一批视频时不该每条都 spawn 两次 `-version`。
     * 缓存由 `setBinaries()` 失效（测试注入后必须重新判定）。
     */
    public static function available(): bool
    {
        if (self::$available !== null) {
            return self::$available;
        }

        if (!(bool)config('plugin.cccms.media.enabled', true)) {
            return self::$available = false;
        }

        // proc_open 可能被 disable_functions 禁用（托管环境常见）：不判定就调用会拿到
        // 「spawn 失败」，错误信息指向别处，排查成本极高
        if (!function_exists('proc_open')) {
            return self::$available = false;
        }

        foreach ([self::ffmpeg(), self::ffprobe()] as $bin) {
            if (!self::binaryWorks($bin)) {
                return self::$available = false;
            }
        }

        return self::$available = true;
    }

    /**
     * 二进制是否真能执行。
     *
     * 不能用 `is_executable()` 判定：它只查「给定路径」、不查 PATH，
     * 于是 ffmpeg 装在 PATH 里（Windows 最常见）时会误判为 false，
     * 导致已安装的 ffmpeg 被当成「不存在」从而静默跳过封面与探帧。
     * 这里以「实际执行 `-version`」为准：命令不存在时 shell 会输出
     * command not found / 不是内部或外部命令 等，据此判否。
     */
    private static function binaryWorks(string $bin): bool
    {
        if (is_executable($bin)) {
            return true;
        }

        // Linux 下项目自带二进制可能没 +x（git 不保留执行位 / 解包丢失），先尝试补上再判
        if (is_file($bin) && PHP_OS_FAMILY !== 'Windows' && @chmod($bin, 0755) && is_executable($bin)) {
            return true;
        }

        $result = MediaRunner::run([$bin, '-version'], 10, 4096);
        $out    = trim($result['stdout'] . "\n" . $result['stderr']);
        if ($out === '' || $result['exit_code'] !== 0) {
            return false;
        }

        // 中文 Windows 的坑：路径不存在时 cmd 输出「系统找不到指定的路径」「无法将…识别为…」，
        // 只匹配英文串会把不存在的二进制当成可用，后续调 ffprobe 才炸（且错误信息指向别处）
        $pattern = '/command not found|not recognized as an internal|not an internal|not recognized'
            . '|cannot find the path|cannot find the file'
            . '|不是内部|不是外部|系统找不到|找不到指定的路径|找不到指定的文件|无法将.+识别为'
            . '|no such file|could not be found/i';

        return preg_match($pattern, $out) !== 1;
    }
}
