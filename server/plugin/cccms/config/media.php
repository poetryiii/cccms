<?php

declare(strict_types=1);

/**
 * 媒体处理（ffmpeg / ffprobe）的**代码级默认值**。
 *
 * ## 为什么二进制路径在这里、而不在「系统设置 → 配置管理」
 *
 * 二进制路径属于**机器本地路径**：不同机器可能装在 PATH、可能用插件自带的那份。
 * 写进 `sys_config` 会随数据库备份漂到别的机器上，指向一个不存在的路径 ——
 * 这条规矩已写在 `plugin/cccms/db/config.php` 的「什么不放这里」清单里
 * （CA 包、ffmpeg/ffprobe、mysqldump、git 同一档）。
 *
 * 解析优先级（见 `support/Media/FfmpegBinary`）：
 *   1. `CCCMS_FFMPEG` / `CCCMS_FFPROBE`（env，运维覆盖）
 *   2. 本文件的 `ffmpeg` / `ffprobe`（默认 null = 不指定）
 *   3. `plugin/cccms/bin/{windows,linux}/`（本地缓存；缺失时从镜像下载一次，二进制不进 git）
 *   4. PATH 上的同名命令（系统装了就能跑，或镜像下载失败时兜底）
 *
 */

$env = static function (string $key): ?string {
    $value = getenv($key);
    if ($value === false || trim((string)$value) === '') {
        return null;
    }

    return trim((string)$value);
};

// 总开关：默认**开**。与 CCCMS_TERMINAL_ENABLE 反着来 —— 终端是提权入口，默认必须关；
// 媒体处理只是「关掉就降级」的增强能力，关掉的代价是没有封面、探不到时长。
$raw     = getenv('CCCMS_MEDIA_ENABLE');
$enabled = ($raw === false || trim((string)$raw) === '')
    ? true
    : (bool)filter_var($raw, FILTER_VALIDATE_BOOLEAN);

return [
    'enabled' => $enabled,

    // 显式路径；null = 用下面本地二进制（缺失时下载）/ PATH
    'ffmpeg'  => $env('CCCMS_FFMPEG'),
    'ffprobe' => $env('CCCMS_FFPROBE'),

    // 镜像下载：本地二进制缺失时拉一次，落盘到 bin/ 后长期复用（二进制不进 git）。
    // mirror 模板占位符：{name}=ffmpeg/ffprobe，{platform}=linux-x64/win32-x64/linux-arm64，{ext}=.exe。
    // 默认源是 npmmirror 同步的 ffmpeg-static b6.1.1：国内直连、单文件、无需解压。
    'download' => [
        'enabled'  => (bool)filter_var($env('CCCMS_FFMPEG_DOWNLOAD') ?? 'true', FILTER_VALIDATE_BOOLEAN),
        'mirror'   => $env('CCCMS_FFMPEG_MIRROR'),
        'timeout'  => (int)($env('CCCMS_FFMPEG_DOWNLOAD_TIMEOUT') ?? 300),
        'max_size' => 209715200, // 200MB；防止把错误页/超大包误当二进制落盘
        // Windows 上 PHP 常没配 curl.cainfo；不填则自动探测 Git 自带 CA 包（不关 TLS 校验）
        'ca_bundle' => $env('CCCMS_CA_BUNDLE'),
    ],

    // 单次执行超时（秒）：超时即杀进程。探帧/截帧正常在秒级内，
    // 留到 30s 是为了「首帧定位慢」的个别容器，而不是给转码用（转码届时单独给值）。
    'timeout' => 30,

    // 单次输出上限（字节）：ffprobe 的 JSON 正常几 KB；超了说明参数写坏或文件异常，
    // 截断而不是无限读，避免把 worker 内存吃满。
    'output_limit' => 65536,

    // 封面：截首帧。
    //   width = 0 保持原始尺寸（与下沉前的行为完全一致）；
    //   quality = ffmpeg 的 -q:v（2 = 视觉无损的 jpg）。
    'cover' => [
        'width'   => 0,
        'quality' => 2,
    ],

    // 缩略图（图片）：列表里加载原图，10MB 大图会把整页拖垮。
    //   max_width = 只缩不放：源图宽度不超过它就不生成（省一次 ffmpeg，也避免糊图）；
    //   quality   = 仅 jpg 输出使用（png 的无损压缩不吃这个参数）。
    'thumbnail' => [
        'enabled'   => true,
        'max_width' => 320,
        'quality'   => 3,
    ],
];
