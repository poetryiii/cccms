<?php

declare(strict_types=1);

namespace plugin\cccms\support\Media;

/**
 * `cccms:doctor` 的 `media` 分组：媒体能力是否真的可用。
 *
 * 为什么必须有一条：ffmpeg 缺失时全部调用**静默降级**（探不到 0、截不到 false），
 * 这是设计上正确的姿态，但运维侧看到的现象是「视频都没封面」，然后去翻上传代码 ——
 * 错误信息指向的地方和真实原因（二进制没执行位 / proc_open 被禁用 / 环境变量写错）
 * 完全无关。体检把这条信息提前摆出来。
 *
 * 级别分配的依据：**能由代码/配置修的是 error，能由环境/部署修的是 warn**。
 * 门禁不该因为「这台机器没装 ffmpeg」而红 —— 那属于部署问题，doctor 报出来即可。
 */

final class MediaChecker
{
    /**
     * @return array<int,array{level:string,file:string,line:int,msg:string}>
     */
    public static function check(): array
    {
        return array_merge(
            self::checkBinaries(),
            self::checkAvailability()
        );
    }

    /**
     * 自带二进制与显式配置的路径。
     *
     * @return array<int,array{level:string,file:string,line:int,msg:string}>
     */
    private static function checkBinaries(): array
    {
        $findings = [];

        // ① 显式配置了路径但文件不存在 —— 配置错误，必须报 error
        foreach (['ffmpeg', 'ffprobe'] as $name) {
            $configured = config('plugin.cccms.media.' . $name);
            if (!is_string($configured) || trim($configured) === '') {
                continue;
            }
            $configured = trim($configured);
            // 不带分隔符的视为「命令名」，交给 PATH 解析（与 FfmpegBinary::resolve 同口径）
            if (!str_contains($configured, '/') && !str_contains($configured, '\\')) {
                continue;
            }
            if (!is_file($configured)) {
                $findings[] = [
                    'level' => 'error',
                    'file'  => 'plugin/cccms/config/media.php',
                    'line'  => 0,
                    'msg'   => "配置的 {$name} 路径不存在：{$configured}（env CCCMS_" . strtoupper($name) . ' / config/media.php）',
                ];
            }
        }

        // ② 当前平台的本地二进制是否在（缺失时下载器会拉一次，也可能靠 PATH 兜底，所以是 warn）
        foreach (['ffmpeg', 'ffprobe'] as $name) {
            $path = FfmpegBinary::bundledPath($name);
            if (!is_file($path)) {
                $findings[] = [
                    'level' => 'warn',
                    'file'  => self::relative($path),
                    'line'  => 0,
                    'msg'   => "本地没有 {$name}，首次使用时将从镜像下载一次；下载失败才回退 PATH",
                ];
                continue;
            }
            if (PHP_OS_FAMILY !== 'Windows' && !is_executable($path)) {
                $findings[] = [
                    'level' => 'warn',
                    'file'  => self::relative($path),
                    'line'  => 0,
                    'msg'   => "{$name} 没有执行位：git 不保留 +x，部署后需 chmod +x（运行时会尝试自动补）",
                ];
            }
        }

        return $findings;
    }

    /**
     * 总开关与真实可执行性。
     *
     * @return array<int,array{level:string,file:string,line:int,msg:string}>
     */
    private static function checkAvailability(): array
    {
        if (!(bool)config('plugin.cccms.media.enabled', true)) {
            return [[
                'level' => 'warn',
                'file'  => 'plugin/cccms/config/media.php',
                'line'  => 0,
                'msg'   => '媒体能力已被 CCCMS_MEDIA_ENABLE 关闭：视频封面与时长探测全部降级（不阻断上传）',
            ]];
        }

        if (!function_exists('proc_open')) {
            return [[
                'level' => 'warn',
                'file'  => 'plugin/cccms/config/media.php',
                'line'  => 0,
                'msg'   => 'proc_open 被 disable_functions 禁用：媒体能力不可用（封面/探帧降级）',
            ]];
        }

        if (FfmpegBinary::available()) {
            return [];
        }

        return [[
            'level' => 'warn',
            'file'  => 'plugin/cccms/support/Media/FfmpegBinary.php',
            'line'  => 0,
            'msg'   => 'ffmpeg/ffprobe 不可执行（尝试过：' . FfmpegBinary::ffmpeg() . ' / ' . FfmpegBinary::ffprobe()
                . '）：封面与时长探测将静默降级',
        ]];
    }

    /**
     * @return array<int,string>
     */
    private static function phpFiles(string $dir): array
    {
        if (!is_dir($dir)) {
            return [];
        }

        $files    = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            /** @var \SplFileInfo $file */
            if ($file->getExtension() === 'php') {
                $files[] = str_replace('\\', '/', $file->getPathname());
            }
        }

        return $files;
    }

    private static function relative(string $path): string
    {
        $root = str_replace('\\', '/', base_path());

        return ltrim(str_replace($root, '', str_replace('\\', '/', $path)), '/');
    }
}
