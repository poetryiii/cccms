<?php

declare(strict_types=1);

namespace plugin\cccms\support\storage;

use plugin\cccms\support\ErrorCode;
use plugin\cccms\support\ApiException;
use plugin\cccms\support\SysConfig;
use support\Log;
use Webman\Http\UploadFile;

/** 存储驱动基类：统一校验与结果结构。 */
abstract class StorageDriver
{
    /**
     * 一律拒绝的扩展名（**硬编码，不受后台白名单影响**）。
     *
     * 本地驱动落盘 `public/storage` 且与后台同域直出，浏览器会按响应头的 Content-Type
     * 内联渲染。这些类型可携带并执行脚本（SVG 内嵌 `<script>`、HTML 直接执行），
     * 一旦被访问就形成存储型 XSS，可读取 `localStorage` 中的 token 接管后台。
     * 因此即便管理员把它们配进白名单，也必须拒绝。
     */
    public const DANGEROUS_EXT = ['svg', 'svgz', 'html', 'htm', 'xhtml', 'shtml', 'xml', 'xsl', 'htc', 'mhtml'];

    /**
     * 单请求上传的**硬上限**（32MB）：超过它的文件必须走分片上传（`ChunkUpload`）。
     *
     * `upload.max_size` 是可配的「单文件上限」，运维为传大附件把它调到几百 MB 时，
     * 整个请求体都会读进 worker 内存（x 并发后直接 OOM 边缘）。
     * 大文件本来就有分片通道，且分片上传在 `complete` 时显式传 `$maxBytes`，
     * 不受这里影响 —— 所以单请求这条路直接卡死 32MB，报错里明确提示改走分片。
     */
    public const SINGLE_REQUEST_MAX_BYTES = 32 * 1024 * 1024;

    /**
     * 内容（魔数）校验规则：扩展名 => 允许的 MIME 列表。
     *
     * 只收录**能被 libmagic 稳定识别**的类型。`txt` / `csv` / `md` 无魔数，
     * `doc` / `xls` / `ppt` 等旧二进制格式识别结果因平台而异，都不在此列——
     * 对它们做校验只会误伤正常文件，而它们本身不是脚本执行载体。
     */
    private const MAGIC_RULES = [
        'jpg'  => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png'  => ['image/png'],
        'gif'  => ['image/gif'],
        'webp' => ['image/webp'],
        'bmp'  => ['image/bmp', 'image/x-ms-bmp'],
        'pdf'  => ['application/pdf'],
        'zip'  => ['application/zip', 'application/x-zip', 'application/x-zip-compressed', 'application/gzip'],
        'docx' => ['application/zip', 'application/x-zip', 'application/x-zip-compressed', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
        'xlsx' => ['application/zip', 'application/x-zip', 'application/x-zip-compressed', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        'pptx' => ['application/zip', 'application/x-zip', 'application/x-zip-compressed', 'application/vnd.openxmlformats-officedocument.presentationml.presentation'],
        '7z'   => ['application/x-7z-compressed'],
        'rar'  => ['application/vnd.rar', 'application/x-rar', 'application/x-rar-compressed'],
    ];

    /**
     * 视频容器 => 头部特征类型（`assertContainer()` 用）。
     *
     * 为什么不把视频塞进 `MAGIC_RULES`（finfo 路线）：
     * libmagic 对 mkv / flv 的识别随版本和编译选项漂移，常见结果是
     * `application/octet-stream` —— 既纠不了偏、也拒绝不了，校验会退化成"只看后缀"。
     * 容器头是固定的字节序列，读 16 字节即可判定，比 finfo 更可靠也更便宜。
     *
     * 键集合必须与 `MediaProcessor::VIDEO_EXT` 一致：两边漂了就会出现
     * 「能探帧却不校验」或者反过来。用例 `FileMediaMetaTest` 锁住这条。
     */
    private const CONTAINER_RULES = [
        'mp4'  => 'isobmff',
        'mov'  => 'isobmff',
        'm4v'  => 'isobmff',
        'webm' => 'ebml',
        'mkv'  => 'ebml',
        'flv'  => 'flv',
        'avi'  => 'riff',
    ];

    /**
     * 内容 MIME => 首选扩展名（`MAGIC_RULES` 的反查表，用于「按内容纠偏」）。
     *
     * 为什么需要它：后缀与内容不符的**正常文件**极常见 —— 网页另存得到 `图片.jpg.webp`
     * （CDN 返回 JPEG 内容）、工具把 JPEG 存成 `.png`、Office 文档被改名成 `.zip`。
     * 直接 422 只会逼用户手工改名，改为「内容为准，后缀跟着内容走」。
     *
     * 安全性不因此降级：这里**只收录安全类型**，危险类型探测出 `text/html` 之类
     * 根本查不到映射，仍然走拒绝分支；纠偏后的扩展名还要再过一次 `assertExtAllowed()`
     * （白名单 + `DANGEROUS_EXT`），管理员没开的类型照样进不来。
     */
    private const EXT_BY_MIME = [
        'image/jpeg'                   => 'jpg',
        'image/png'                    => 'png',
        'image/gif'                    => 'gif',
        'image/webp'                   => 'webp',
        'image/bmp'                    => 'bmp',
        'image/x-ms-bmp'               => 'bmp',
        'application/pdf'              => 'pdf',
        'application/zip'              => 'zip',
        'application/x-zip'            => 'zip',
        'application/x-zip-compressed' => 'zip',
        'application/gzip'             => 'zip',
        'application/x-7z-compressed'  => '7z',
        'application/vnd.rar'          => 'rar',
        'application/x-rar'            => 'rar',
        'application/x-rar-compressed' => 'rar',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document'   => 'docx',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'         => 'xlsx',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
    ];

    /**
     * 上传一个完整文件。
     *
     * `$maxBytes` 是**本次允许的最大字节数**，`null` 表示用配置里的 `upload.max_size`。
     * 之所以把它做成显式参数而不是可变的成员 / 静态属性：驱动实例由
     * `StorageManager` **静态缓存**（多请求共用一个对象），任何可变状态都会被
     * 并发请求互相污染 —— 分片上传合并出的文件上限远高于单请求上传，
     * 一旦串味就会出现「这次放行了 2GB、下个请求也跟着放行」。
     *
     * @return array{path:string,name:string,original_name:string,url:string,size:int,mime:string,ext:string,hash:string}
     */
    abstract public function upload(UploadFile $file, ?int $maxBytes = null): array;

    /**
     * 把一段内容写入**指定对象路径**（附件上传之外的第二条入口）。
     *
     * upload() 会自动生成随机对象名，适合附件；日志归档需要稳定、可追溯的路径
     * （log-archive/2026/09/log-20260918-040000-1.jsonl.gz），所以单独开这个口子。
     * 不做扩展名白名单校验（内容由调用方负责），路径统一过 objectPath() 防穿越。
     *
     * @return array{path:string,size:int,hash:string}
     */
    abstract public function put(string $content, string $path): array;

    /**
     * 把对象**流式下载**到本地文件（不经过内存）。
     *
     * 为什么需要它：所有离线处理（存量附件回填、转码）都发生在**上传之后**，
     * 此时源文件早已不在本地 —— 本地驱动 `move()` 走了临时文件，云驱动读完即丢。
     * 没有回读能力，这些功能只能对"新上传"生效。
     *
     * 默认抛错而不是返回 false：不支持的驱动必须**显式失败**，
     * 否则上层会写出一堆 0 字节文件，还以为是源文件坏了。
     */
    public function downloadTo(string $path, string $localPath): bool
    {
        throw new ApiException(
            '当前存储驱动不支持回读对象：' . static::class,
            ErrorCode::INTERNAL_ERROR
        );
    }

    abstract public function delete(string $path): void;

    abstract public function url(string $path): string;

    /**
     * 规范化并校验调用方给出的对象路径：拒绝空值 / 目录穿越。
     *
     * 与 upload() 的 objectName() 不同，这里的路径来自调用方（通常取自 `sys_file.path`，
     * 而库表可能被导入 / 越权写入污染），必须显式设防。
     *
     * 公开静态版本供 `FileStorage` 门面在**进入任何驱动之前**统一校验一次：
     * 之前只有各驱动的 `put()` 调了 `objectPath()`，`delete()` / `url()` 直接拼 URL，
     * 于是被污染的 path 可以删掉桶里任意对象、或生成越界直链。
     */
    public static function assertPath(string $path): string
    {
        $path = ltrim(str_replace('\\', '/', trim($path)), '/');
        if ($path === '' || str_contains($path, '..') || str_contains($path, "\0")) {
            throw new ApiException('非法的存储路径：' . $path, ErrorCode::PARAM_INVALID);
        }

        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                throw new ApiException('非法的存储路径：' . $path, ErrorCode::PARAM_INVALID);
            }
        }

        return $path;
    }

    final protected function objectPath(string $path): string
    {
        return self::assertPath($path);
    }

    public function name(): string
    {
        return static::class;
    }

    /**
     * 扩展名白名单 + 内容魔数 + 大小上限校验。
     *
     * 白名单优先取后台配置（upload.ext_allow），未配置时回退到 filesystem.php 的默认值；
     * 大小上限取 `upload.max_size`，也可由调用方用 `$maxBytes` 显式覆盖
     * （分片上传合并后的文件走这条）；`DANGEROUS_EXT` 为硬拒绝，不受配置影响。
     *
     * 一并返回**服务端探测到的 MIME**：本地驱动紧接着就会把临时文件 `move()` 走，
     * 之后再探测只能拿到失败值，所以探测必须发生在校验阶段。
     *
     * @param  int|null $maxBytes 本次允许的最大字节数；null = 用 `upload.max_size`
     * @return array{0:string,1:int,2:string} [扩展名, 字节数, 服务端 MIME]
     */
    final protected function validate(UploadFile $file, ?int $maxBytes = null): array
    {
        $ext = strtolower((string)$file->getUploadExtension());
        self::assertExtAllowed($ext);

        $size = (int)$file->getSize();
        if ($size <= 0) {
            throw new ApiException('文件为空', ErrorCode::PARAM_INVALID);
        }

        $maxMb = SysConfig::getInt('upload.max_size', 0);
        $max   = $maxBytes ?? ($maxMb > 0 ? $maxMb * 1048576 : (int)config('plugin.cccms.filesystem.max_size', 10 * 1024 * 1024));

        // 单请求这条路（$maxBytes 为 null）再压一道硬上限：配置可以被调大，worker 内存不会跟着变大
        $hardCapped = $maxBytes === null && $max > self::SINGLE_REQUEST_MAX_BYTES;
        if ($hardCapped) {
            $max = self::SINGLE_REQUEST_MAX_BYTES;
        }

        if ($size > $max) {
            throw new ApiException(
                $hardCapped
                    ? '单次上传上限 ' . (int)(self::SINGLE_REQUEST_MAX_BYTES / 1048576) . 'MB，更大的文件请使用分片上传'
                    : '文件超出大小限制（最大 ' . round($max / 1048576, 1) . 'MB）',
                ErrorCode::PARAM_INVALID
            );
        }

        // 视频另走容器头校验：finfo 对这些容器不稳定，见 CONTAINER_RULES 的说明。
        // 放在大小校验之后：读头 16 字节之前，先把「明显超限」的上传挡掉
        self::assertContainer($file, $ext);

        // 后缀与内容不符时按内容纠偏（`.png` 外壳的 JPEG → `.jpg`）；
        // 危险类型或无法识别的类型仍然拒绝，见 resolveExt()
        $mime      = self::finfoMime($file);
        $corrected = self::resolveExt($ext, $mime);
        if ($corrected !== null) {
            // 纠偏后的类型同样要过白名单：管理员没开 jpg 时不该被"内容纠偏"绕过去
            self::assertExtAllowed($corrected);

            Log::warning(sprintf(
                'upload ext corrected: .%s -> .%s (mime=%s, name=%s)',
                $ext,
                $corrected,
                (string)$mime,
                (string)$file->getUploadName()
            ));

            $ext = $corrected;
        }

        return [$ext, $size, self::probeMime($file)];
    }

    /**
     * 服务端 MIME 探测（finfo，作用于**临时文件**）。
     *
     * 客户端上报的 `getUploadMimeType()` 可被任意伪造、且随浏览器 / 系统而变，
     * 因此**入库与展示**统一用服务端探测结果。探测不到时（finfo 不可用，或
     * 类型无魔数被识别为 `application/octet-stream`）回退客户端上报值，
     * 避免整列 MIME 变成 octet-stream。
     *
     * 公开为静态方法：分片上传（P2-9）合并出的临时文件同样需要按服务端探测值入库，
     * 单测也需要能直接验证「客户端上报值不会进库」。
     */
    public static function probeMime(UploadFile $file): string
    {
        $mime = self::finfoMime($file);
        if ($mime !== null && $mime !== 'application/octet-stream') {
            return $mime;
        }

        return (string)$file->getUploadMimeType();
    }

    /**
     * 原始 finfo 探测值（不做任何回退）；无法探测时返回 null。
     *
     * 魔数校验必须用这个**未经回退**的值 —— 一旦回退到客户端上报值，
     * 校验就形同虚设。
     */
    private static function finfoMime(UploadFile $file): ?string
    {
        if (!class_exists(\finfo::class)) {
            return null;
        }

        $path = (string)$file->getPathname();
        if ($path === '' || !is_file($path)) {
            return null;
        }

        $mime = (string)(new \finfo(FILEINFO_MIME_TYPE))->file($path);

        return $mime === '' ? null : $mime;
    }

    /**
     * 视频容器头校验：读前 16 字节，按容器特征判定，不把整个文件读进内存。
     *
     * 各容器的魔数位置不同：
     * - ISO BMFF（mp4 / mov / m4v）：offset 4 起是 `ftyp`（前 4 字节是 box 长度）
     * - Matroska / WebM：`1A 45 DF A3`（EBML）
     * - FLV：开头就是 `FLV`
     * - AVI：`RIFF` + offset 8 的 `AVI `（RIFF 是通用容器，不能只看前 4 字节）
     *
     * 非视频扩展名直接跳过，不产生任何 IO。
     */
    final protected function assertContainer(UploadFile $file, string $ext): void
    {
        if (!isset(self::CONTAINER_RULES[$ext])) {
            return;
        }

        $path   = (string)$file->getPathname();
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new ApiException('无法读取上传的文件', ErrorCode::PARAM_INVALID);
        }
        $head = (string)fread($handle, 16);
        fclose($handle);

        if (!self::containerMatches($head, $ext)) {
            throw new ApiException(
                '文件内容与扩展名不符（.' . $ext . '），请确认上传的是视频文件',
                ErrorCode::PARAM_INVALID
            );
        }
    }

    /**
     * 纯函数：16 字节文件头是否匹配该视频容器（便于单测，不读文件）。
     *
     * 未知扩展名返回 true —— 调用方已用 `CONTAINER_RULES` 过滤过；
     * 这里返回 false 的话，新增扩展名忘了配规则就会变成"静默全拒"。
     */
    public static function containerMatches(string $head, string $ext): bool
    {
        return match (self::CONTAINER_RULES[$ext] ?? '') {
            'isobmff' => substr($head, 4, 4) === 'ftyp',
            'ebml'    => str_starts_with($head, "\x1A\x45\xDF\xA3"),
            'flv'     => str_starts_with($head, 'FLV'),
            'riff'    => str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'AVI ',
            default   => true,
        };
    }

    /** 该扩展名是否走视频容器头校验（键集合与 `MediaProcessor::VIDEO_EXT` 对齐） */
    public static function isVideoContainer(string $ext): bool
    {
        return isset(self::CONTAINER_RULES[strtolower($ext)]);
    }

    /**
     * 仅校验扩展名白名单（不涉及文件本体）。
     *
     * 抽出来是给**分片上传的 init 阶段**用的：类型不合法要在只传了几百字节时就拒绝，
     * 而不是等用户传完 100MB 再报错。`validate()` 也调用它，保证只有一份判定逻辑。
     *
     * 硬拒绝优先于白名单：配置里残留 `svg` 也不能放行（见 `DANGEROUS_EXT` 说明）。
     */
    public static function assertExtAllowed(string $ext): void
    {
        $ext = strtolower($ext);
        if (in_array($ext, self::DANGEROUS_EXT, true)) {
            throw new ApiException('不支持的文件类型：' . $ext, ErrorCode::PARAM_INVALID);
        }

        $allow = SysConfig::getList('upload.ext_allow');
        if ($allow === []) {
            $allow = array_map('strtolower', (array)config('plugin.cccms.filesystem.allow_ext', []));
        }
        if ($ext === '' || !in_array($ext, $allow, true)) {
            throw new ApiException('不支持的文件类型：' . ($ext ?: '未知'), ErrorCode::PARAM_INVALID);
        }
    }

    /**
     * 按内容 MIME 决定最终扩展名：能纠偏就纠偏，纠不了才拒绝。
     *
     * 纯函数（不读文件、不读配置），便于单测；`$mime` 由调用方用 `finfoMime()` 探测后传入。
     *
     * 三种结果：
     *   - `null`：保持原扩展名（类型未收录 / 探测失败 / 内容与后缀本来就一致）；
     *   - `string`：内容与后缀不符，但真实类型安全且可识别 —— 返回按内容定下的扩展名；
     *   - 抛 `ApiException`：内容与后缀不符且**无法纠偏**（例如 `.png` 里其实是 HTML），维持原拒绝行为。
     *
     * 客户端上报的 MIME（`UploadFile::getUploadMimeType()`）完全不可信，这里只认服务端探测值。
     *
     * @return string|null 需要纠正时返回新扩展名
     */
    public static function resolveExt(string $ext, ?string $mime): ?string
    {
        $rules = self::MAGIC_RULES[$ext] ?? [];
        if ($rules === [] || $mime === null || in_array($mime, $rules, true)) {
            return null;
        }

        $corrected = self::EXT_BY_MIME[$mime] ?? '';
        if ($corrected === '' || $corrected === $ext) {
            // 报错里带上扩展名：否则用户看到「检测到 image/jpeg」会以为是白名单没配 jpg，
            // 实际原因是**后缀**不是 jpg/jpeg（常见于网页另存得到的 `xxx.jpg.webp`）
            throw new ApiException('文件内容与扩展名不符（.' . $ext . ' 实际检测为 ' . $mime . '）', ErrorCode::PARAM_INVALID);
        }

        return $corrected;
    }

    /** 对象名：20260912/103000ab12cd34ef.png（随机化，不使用原始文件名） */
    final protected function objectName(string $ext): string
    {
        return date('Ymd') . '/' . date('His') . bin2hex(random_bytes(8)) . '.' . $ext;
    }

    /**
     * 让展示名与最终扩展名保持一致（纠偏后原名可能还是错的）。
     *
     * 下载走 `Content-Disposition` 里的 `original_name`（`FileController::download`），
     * 只改存储后缀不改这里，用户下载下来仍是一个后缀错误的文件。
     *
     * 纯函数：`a.jpg.webp` + `jpg` → `a.jpg.jpg`（保留用户起的主体名，只换最后一段）
     */
    public static function alignOriginalName(string $original, string $ext): string
    {
        $current = strtolower((string)pathinfo($original, PATHINFO_EXTENSION));
        if ($current === $ext) {
            return $original;
        }
        if ($current === '') {
            return $original . '.' . $ext;
        }

        return substr($original, 0, strlen($original) - strlen($current)) . $ext;
    }

    /**
     * @return array{path:string,name:string,original_name:string,url:string,size:int,mime:string,ext:string,hash:string}
     */
    final protected function result(UploadFile $file, string $path, string $ext, int $size, string $hash, string $mime): array
    {
        return [
            'path'          => $path,
            'name'          => basename($path),
            'original_name' => self::alignOriginalName((string)$file->getUploadName(), $ext),
            'url'           => $this->url($path),
            'size'          => $size,
            'mime'          => $mime,
            'ext'           => $ext,
            'hash'          => $hash,
        ];
    }
}
