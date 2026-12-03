<?php

declare(strict_types=1);

namespace plugin\cccms\app\logic;

use plugin\cccms\support\ErrorCode;
use plugin\cccms\app\model\Category;
use plugin\cccms\app\model\File;
use plugin\cccms\support\ApiException;
use plugin\cccms\support\Degradation;
use plugin\cccms\support\FileStorage;
use plugin\cccms\support\FilterInput;
use plugin\cccms\support\I18n;
use plugin\cccms\support\PageQuery;
use plugin\cccms\support\SortInput;
use plugin\cccms\support\Media\MediaProcessor;
use support\Log;
use support\Redis;
use Throwable;
use Webman\Http\UploadFile;

/**
 * 附件管理逻辑。
 *
 * 查询统一走 `File` 模型：附件表**参与**数据权限（见 `app/model/File.php`），
 *   - 「仅本人」= 我上传的附件（create_by）；
 *   - 「本部门及以下」= 可见部门成员上传的附件。
 *
 * 因此越权附件在列表、移动、删除上自然不可见 / 不可动，这里不需要额外判定。
 */
final class FileLogic
{
    /**
     * 列头可排序列：前端 prop => 真实列名。
     *
     * `category_name` / `preview` / `size_text` 等展示字段不在表里（或由前端派生），不登记。
     */
    private const SORTABLE = [
        // 附件只关心「大小」和「上传时间」；文件名/扩展名排序没有实际用途
        'size'        => 'size',
        'create_time' => 'create_time',
    ];

    /** 批量操作（移动 / 回收站恢复 / 彻底删除）的单次上限 */
    public const MAX_BATCH = 500;

    /**
     * @param array<string, mixed> $params
     * @return array{list: list<array<string, mixed>>, total: int}
     */
    public static function paginate(array $params): array
    {
        // trashed=1 → 回收站视图（只看已删除），与正常列表共用同一套列
        $query = !empty($params['trashed']) ? File::onlyTrashed() : File::newScopedQuery();
        // 文件名走**前缀**匹配：`name%` 能用上 idx_original_name，
        // 而 `%name%` 对索引无效，等于每敲一个字扫一遍整张附件表
        $nameKeyword = FilterInput::likePrefix($params['original_name'] ?? null);
        if ($nameKeyword !== '') {
            $query->where('original_name', 'like', $nameKeyword);
        }
        // 扩展名是枚举而不是自由文本：精确匹配即可（LIKE 会把 jpg 与 jpeg 混在一起）
        $ext = strtolower(trim((string)($params['ext'] ?? '')));
        if ($ext !== '') {
            $query->where('ext', $ext);
        }
        // 分类筛选：-1 未分类，>0 该分类及其下级（见 CategoryLogic::scopeIds）
        $categoryIds = CategoryLogic::scopeIds($params['category_id'] ?? null);
        if ($categoryIds !== null) {
            $query->whereIn('category_id', $categoryIds);
        }
        // 上传时间范围（列头时间筛选，值已归一化为 Y-m-d H:i:s）
        [$start, $end] = FilterInput::range($params['start'] ?? null, $params['end'] ?? null);
        if ($start !== '') {
            $query->where('create_time', '>=', $start);
        }
        if ($end !== '') {
            $query->where('create_time', '<=', $end);
        }

        SortInput::apply($query, $params, self::SORTABLE);
        $result = PageQuery::paginate($query, $params);
        $list   = $result['list'];

        // 分类是公共基础数据（模型声明不参与数据权限），这里用模型统一查询入口
        $categories = Category::withoutGlobalScope()->column('name', 'id');

        // URL 按当前 url_prefix 实时生成（切 CDN/OSS 后历史数据无需迁移）、
        // is_image / is_video / is_pdf / cover_url 也都在 decorate() 里一处补齐，
        // 列表与上传回显必须同口径 —— 两处各写一份，迟早有一处漏字段
        foreach ($list as &$row) {
            $row = self::decorate($row);
            $row['category_name'] = $categories[(int)$row['category_id']] ?? '';
        }
        unset($row);

        return ['total' => $result['total'], 'list' => $list];
    }

    /**
     * 批量移动到分类（category_id <= 0 表示移出分类，落到「未分类」）。
     *
     * @param array<int, int> $ids
     */
    public static function move(array $ids, int $categoryId): int
    {
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if (!$ids) {
            throw new ApiException(I18n::t('file.move_select_required'), ErrorCode::PARAM_INVALID);
        }

        // 批量上限：不设限时一次请求能构造上万条 IN，外加上面的分类校验，
        // 单条 SQL 就能把连接占满（前端本来就是分页勾选，500 足够）
        if (count($ids) > self::MAX_BATCH) {
            throw new ApiException(
                I18n::t('common.batch_limit', ['max' => self::MAX_BATCH]),
                ErrorCode::PARAM_INVALID
            );
        }

        if ($categoryId > 0) {
            $exists = Category::withoutGlobalScope()
                ->where('id', $categoryId)
                ->where('module', 'file')
                ->find();
            if (!$exists) {
                throw new ApiException(I18n::t('file.category_not_found'), ErrorCode::NOT_FOUND);
            }
        } else {
            $categoryId = 0;
        }

        // 带作用域：范围外的附件不会被移动（更新不到任何行）
        return File::newScopedQuery()
            ->whereIn('id', $ids)
            ->update(['category_id' => $categoryId]);
    }

    /**
     * 秒传：内容（`hash` + `size`）完全相同且**在当前数据范围内可见**时，直接复用该记录。
     *
     * 与 `upload()` 的去重同一口径 —— 都走带作用域的查询。否则等于把别人上传的
     * 附件路径告诉当前用户：命中即返回，连字节都不用传。
     *
     * @return array<string,mixed>|null
     */
    public static function findReusable(string $hash, int $size): ?array
    {
        if ($hash === '' || $size <= 0) {
            return null;
        }

        $exist = File::newScopedQuery()->where('hash', $hash)->where('size', $size)->find();

        return $exist ? self::decorate($exist->toArray()) : null;
    }

    /**
     * @param int|null $maxBytes 本次允许的最大字节数；null = 用 `upload.max_size`
     *                           （分片上传合并出的文件可超过单请求上限，由调用方传入）
     *
     * @return array<string, mixed>
     */
    public static function upload(UploadFile $file, int $userId, int $categoryId = 0, ?int $maxBytes = null): array
    {
        // 视频元数据 / 封面必须在上传**之前**取：驱动会把临时文件 move 走（本地）
        // 或读完即丢（云），之后既探不到时长也截不了帧。详见 analyzeMedia()。
        $media = self::analyzeMedia($file);

        $info = FileStorage::upload($file, $maxBytes);

        // 去重：相同内容已存在则复用记录，丢弃新文件（回收站里的不算，避免「复活」已删附件）。
        // 刻意走**带作用域**的查询：范围外的同 hash 文件不该被「复用」——
        // 那等于把别人上传的附件路径告诉当前用户；查不到就正常新建一条记录。
        //
        // 「先查后写」在并发下会插出两条指向同一物理路径的记录，之后任一条被彻底删除
        // 就会让另一条变成死链。用短锁串行化同一 (租户, hash, size) 的上传：
        // 抢不到锁时短暂等待再查一次，仍查不到才继续插入（最坏退化成老行为，绝不拒绝上传）。
        $lockKey = sprintf(
            'cccms:upload:dedup:%d:%s:%d',
            0,
            $info['hash'],
            (int)$info['size']
        );
        $ownLock = self::acquireDedupLock($lockKey);
        if (!$ownLock) {
            usleep(50000);  // 让持锁者完成插入，随后重新查一次
        }

        try {
            $exist = File::newScopedQuery()->where('hash', $info['hash'])->find();
            if ($exist) {
                FileStorage::delete($info['path']);

                return self::decorate($exist->toArray());
            }

            $data = self::uploadData($info, $userId, $categoryId) + [
                'duration' => $media['duration'],
                'width'    => $media['width'],
                'height'   => $media['height'],
            ];
            // 新增的归属由 create_by 指定，插入语句不需要数据权限条件
            $id = (int)File::withoutGlobalScope()->insertGetId($data);

            // 派生对象（封面 / 缩略图）在**主文件确实落库之后**才写：秒传命中时上面已经 return，
            // 提前写会留下没有任何记录指向的孤儿对象
            $data += self::applyDerived($id, (string)$info['path'], $media);

            // 直接用刚写入的数据回显，不再按 id 回查：「本部门」档且未分配部门时作用域是
            // fail-closed 的，回查会查不到自己刚上传的记录
            return self::decorate($data + ['id' => $id]);
        } finally {
            if ($ownLock) {
                try {
                    Redis::del($lockKey);
                } catch (Throwable) {
                    // 释放失败由 30s TTL 兜底
                }
            }
        }
    }

    /**
     * 媒体元数据 + 派生对象（**必须在 `FileStorage::upload()` 之前调用**）。
     *
     * 视频：探时长/宽高 + 截首帧封面。
     * 图片：探宽高 + 生成列表缩略图（只缩不放，源宽不超阈值就不生成）。
     *
     * ## 为什么是同步处理，而不是投异步作业
     *
     * 异步作业要拿到源文件才能截帧，但上传完成后源文件已经不在本地了：
     *   - 本地驱动 `move()` 走了临时文件；
     *   - 云驱动读完即丢，而 `StorageDriver` 只有 `put/url/delete`，**没有"把对象读回来"**。
     * 也就是说"异步补封面"在当前存储抽象下对云存储根本不成立，真要做得先给 5 个驱动加流式下载。
     * 实测同步成本是 ffprobe 一次 + 一次解码（百毫秒级），比"永远没有封面/缩略图"划算。
     *
     * 失败一律降级：探不到返回全 0、截不到返回 null，绝不阻断上传。
     *
     * @return array{duration:int,width:int,height:int,cover_body:?string,thumb_body:?string,thumb_ext:string}
     */
    private static function analyzeMedia(UploadFile $file): array
    {
        return self::analyzeFile((string)$file->getRealPath(), (string)$file->getUploadExtension());
    }

    /**
     * 同 `analyzeMedia()`，但入参是**本地文件路径 + 扩展名** —— 供存量回填复用
     * （`MediaBackfillLogic` 拿到的是盘上的文件或临时下载副本，没有 `UploadFile`）。
     *
     * @return array{duration:int,width:int,height:int,cover_body:?string,thumb_body:?string,thumb_ext:string}
     */
    public static function analyzeFile(string $realPath, string $ext): array
    {
        $empty = [
            'duration' => 0, 'width' => 0, 'height' => 0,
            'cover_body' => null, 'thumb_body' => null, 'thumb_ext' => '',
        ];

        $ext     = strtolower(trim($ext));
        $isVideo = MediaProcessor::isVideo($ext);
        // 与前端 `is_image` 同口径（upload.image_ext），避免"列表认它是图片、后端不给缩略图"
        $isImage = !$isVideo && FileStorage::isImage($ext);
        if (!$isVideo && !$isImage) {
            return $empty;
        }
        if (!MediaProcessor::available()) {
            return $empty;
        }

        if (!is_file($realPath)) {
            return $empty;
        }

        $probe = MediaProcessor::probe($realPath);

        $coverBody = $isVideo ? self::renderDerived(
            static fn (string $tmp): bool => MediaProcessor::captureCover($realPath, $tmp),
            'jpg'
        ) : null;

        $thumbBody = null;
        $thumbExt  = '';
        if ($isImage && (bool)config('plugin.cccms.media.thumbnail.enabled', true)) {
            $limit = (int)config('plugin.cccms.media.thumbnail.max_width', 320);
            // 只缩不放：小于阈值的图直接返回原图 URL 更清晰，也省一次解码
            if ($limit > 0 && $probe['width'] > $limit) {
                // 透明通道：转 jpg 会把透明区压成黑块，png/gif/webp 源统一输出 png
                $thumbExt  = in_array($ext, ['jpg', 'jpeg'], true) ? 'jpg' : 'png';
                $thumbBody = self::renderDerived(
                    static fn (string $tmp): bool => MediaProcessor::thumbnail($realPath, $tmp),
                    $thumbExt
                );
            }
        }

        return [
            'duration'   => $probe['duration'],
            'width'      => $probe['width'],
            'height'     => $probe['height'],
            'cover_body' => $coverBody,
            'thumb_body' => $thumbBody,
            'thumb_ext'  => $thumbBody !== null ? $thumbExt : '',
        ];
    }

    /**
     * 跑一次派生对象渲染，把结果读成字节（临时文件立即删掉）。
     *
     * 统一走临时文件而不是直接写存储：**秒传命中**时整条记录都不该产生，
     * 提前写会留下没有任何记录指向的孤儿对象。
     *
     * @param callable(string):bool $render 目标路径 → 是否成功落盘
     */
    private static function renderDerived(callable $render, string $ext): ?string
    {
        $tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cccms_derived_' . bin2hex(random_bytes(8)) . '.' . $ext;
        try {
            if (!$render($tmp)) {
                return null;
            }
            $body = (string)@file_get_contents($tmp);

            return $body === '' ? null : $body;
        } finally {
            @unlink($tmp);
        }
    }

    /**
     * 封面对象路径：`20261113/abc.mp4` → `20261113/abc.cover.jpg`。
     *
     * 由 `path` 派生而不是再随机一次：同一附件只有一个封面，重传/重试落在同一 key 上，
     * 不会越积越多；彻底删除时也能只凭 `path` 推出要删哪个对象。
     */
    private static function coverPathOf(string $path): string
    {
        return self::stemOf($path) . '.cover.jpg';
    }

    /**
     * 缩略图对象路径：`20261113/abc.png` → `20261113/abc.thumb.png`。
     *
     * 后缀跟**输出格式**走（可能由 png 源转成 png、jpg 源转成 jpg），不是源文件后缀 ——
     * 内容与后缀不符会被 StorageGuard 的直链白名单和浏览器 MIME 一起坑。
     */
    private static function thumbPathOf(string $path, string $thumbExt): string
    {
        return self::stemOf($path) . '.thumb.' . ($thumbExt !== '' ? $thumbExt : 'jpg');
    }

    /** 去掉最后一段扩展名（`a.b/c.mp4` → `a.b/c`），只剥一层 */
    private static function stemOf(string $path): string
    {
        $stem = preg_replace('/\.[A-Za-z0-9]{1,8}$/', '', $path);

        return $stem === null || $stem === '' ? $path : $stem;
    }

    /** @param array<string,mixed> $info @return array<string,mixed> */
    private static function uploadData(array $info, int $userId, int $categoryId): array
    {
        return [
            'name'          => $info['name'],
            'original_name' => $info['original_name'],
            'path'          => $info['path'],
            'url'           => $info['url'],
            'category_id'   => max(0, $categoryId),
            'ext'           => $info['ext'],
            'mime'          => $info['mime'],
            'size'          => $info['size'],
            'driver'        => FileStorage::driver(),
            'hash'          => $info['hash'],
            'create_by'     => $userId,
            'create_time'   => date('Y-m-d H:i:s'),
        ];
    }

    /**
     * 落地派生对象（封面 / 缩略图）并把路径写回记录。
     *
     * 上传链路（`upload()`）与存量回填（`MediaBackfillLogic`）共用这一处，
     * 避免「新传的有封面、回填的没有」这种两套规则。
     *
     * @param  array{cover_body?:?string,thumb_body?:?string,thumb_ext?:string} $media
     * @param  array<int,string>|null $errors 出参：写入失败的原因（上传链路传 null，失败只记日志）
     * @return array<string,string> 实际写入成功的列 => 对象路径（用于回显 / 更新）
     */
    public static function applyDerived(int $id, string $path, array $media, ?array &$errors = null): array
    {
        $changed = [];

        $cover = self::writeObject($id, 'cover_path', self::coverPathOf($path), $media['cover_body'] ?? null, $errors);
        if ($cover !== '') {
            $changed['cover_path'] = $cover;
        }

        $thumb = self::writeObject(
            $id,
            'thumb_path',
            self::thumbPathOf($path, (string)($media['thumb_ext'] ?? '')),
            $media['thumb_body'] ?? null,
            $errors
        );
        if ($thumb !== '') {
            $changed['thumb_path'] = $thumb;
        }

        return $changed;
    }

    /**
     * 把派生对象（封面 / 缩略图）写进当前存储驱动，并把对象路径回填到记录上。
     *
     * 派生对象是**增强项**：写失败只留一条日志，绝不把「文件已经传上去了」变成 500。
     * 不回填的结果就是这条记录没封面 / 没缩略图（前端退回文件图标或原图），可接受。
     *
     * @param string $column 只允许 `cover_path` / `thumb_path`（更新的是白名单列，不能接受任意入参）
     * @param array<int,string>|null $errors 出参：失败原因（上传链路不需要，存量回填要靠它区分「跳过」和「失败」）
     * @return string 成功返回对象路径，失败 / 无内容返回空串
     */
    private static function writeObject(int $id, string $column, string $objectPath, ?string $body, ?array &$errors = null): string
    {
        if ($body === null || $body === '' || !in_array($column, ['cover_path', 'thumb_path'], true)) {
            return '';
        }

        try {
            FileStorage::put($body, $objectPath);
            // 只更新派生列：走 withoutGlobalScope 是因为这一行刚插入、归属已确定，
            // 再套一次数据权限在「本部门」档下可能命中 0 行（用户无部门）
            File::withoutGlobalScope()->where('id', $id)->update([$column => $objectPath]);

            return $objectPath;
        } catch (Throwable $e) {
            Log::warning('[cccms.file] ' . $column . ' 写入失败：' . $objectPath . '：' . $e->getMessage());

            if ($errors !== null) {
                $errors[] = ($column === 'cover_path' ? '封面' : '缩略图') . '写入失败：' . $e->getMessage();
            }

            return '';
        }
    }

    /**
     * 抢同内容上传的短锁（30s TTL，进程崩了也能自动释放）。
     *
     * 为什么不直接用 `UNIQUE(tenant_id, hash, size)`：附件是**软删除**表，
     * 回收站里的行仍会占用唯一键，导致「删到回收站后重新上传同一文件」直接撞 1062；
     * 而 MySQL 的唯一索引又不认 NULL 去重（active 行 delete_time 全为 NULL）。
     * 用锁串行化「查重 + 插入」这一段，既能挡住并发重复，又保留回收站语义。
     * Redis 不可用时降级为不串行化（最坏是偶发重复行，不至于拒绝上传）。
     */
    private static function acquireDedupLock(string $key): bool
    {
        try {
            return (bool)Redis::set($key, '1', 'EX', 30, 'NX');
        } catch (Throwable $e) {
            Degradation::mark('file_dedup', 'Redis 不可用：' . $e->getMessage());

            return false;
        }
    }

    public static function delete(int $id): void
    {
        self::findVisible($id);

        // 软删除：只进回收站，**刻意不删物理文件**——否则回收站恢复出来的是坏链接。
        // 物理文件在「彻底删除」时才清理（见 RecycleLogic::forceDelete）。
        File::destroy($id);
    }

    /**
     * 取数据范围内可见的附件；越权 403、不存在 404。
     *
     * 「可见性 + 两种失败语义」在删除 / 改公开 / 下载三处完全一致，
     * 收在这里避免新增读接口时再抄一遍（且容易漏掉 `withoutGlobalScope()` 那次查询）。
     */
    private static function findVisible(int $id): File
    {
        $file = File::newScopedQuery()->where('id', $id)->find();
        if ($file) {
            return $file;
        }

        // 区分「不存在」与「越权」
        if (File::withoutGlobalScope()->where('id', $id)->find()) {
            throw new ApiException(I18n::t('file.no_permission'), ErrorCode::NO_PERMISSION);
        }

        throw new ApiException(I18n::t('file.not_found'), ErrorCode::NOT_FOUND);
    }

    /**
     * 批量补展示字段（挂载读取 `FileMount::files()` 等外部入口用）。
     *
     * 与列表同一套 `decorate()`：换存储驱动 / CDN 后 url 实时重算，不依赖库里的旧值。
     *
     * @param  array<int,array<string,mixed>> $rows
     * @return array<int,array<string,mixed>>
     */
    public static function present(array $rows): array
    {
        return array_map([self::class, 'decorate'], $rows);
    }

    /**
     * 补全 url / is_image / is_video / cover_url 这类「按当前配置实时生成」的字段
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function decorate(array $row): array
    {
        $row['url']       = FileStorage::url((string)$row['path']);
        $row['is_image']  = FileStorage::isImage((string)$row['ext']);
        $row['is_video']  = MediaProcessor::isVideo((string)$row['ext']);
        $row['is_pdf']    = self::isPdf((string)$row['ext']);
        $row['is_public'] = (int)($row['is_public'] ?? 0);
        // 封面 / 缩略图同样按当前驱动实时生成 URL（换 CDN / 换桶后不用改库里的值）
        $row['cover_url'] = (string)($row['cover_path'] ?? '') !== ''
            ? FileStorage::url((string)$row['cover_path'])
            : '';
        // 空串 = 没有缩略图（小图不生成 / ffmpeg 不可用），前端回退到原图
        $row['thumb_url'] = (string)($row['thumb_path'] ?? '') !== ''
            ? FileStorage::url((string)$row['thumb_path'])
            : '';
        $row['duration']  = (int)($row['duration'] ?? 0);
        return $row;
    }

    /**
     * 切换单个附件的匿名可读状态。
     *
     * 私有附件（`is_public = 0`）的直链会被 `StorageGuard` 拒绝，只能登录后经
     * `GET /file/download` 读取 —— 静态直出没有登录态，做不到「按人可见」，
     * 所以用「公开 / 私有」这一档粒度把风险交还给上传者。
     */
    public static function setPublic(int $id, bool $public): void
    {
        self::findVisible($id);

        File::newScopedQuery()->where('id', $id)->update(['is_public' => $public ? 1 : 0]);
    }

    /**
     * 取要下载的附件（登录态 + 数据权限）：越权 403、不存在 404。
     *
     * @return array{row:array<string,mixed>,absolute:?string} absolute 仅本地驱动有值
     */
    public static function findForDownload(int $id): array
    {
        $row      = self::findVisible($id)->toArray();
        $absolute = FileStorage::driver() === 'local' ? FileStorage::localPath((string)$row['path']) : null;

        // 本地驱动且文件已不在盘上：不要回一个 200 空响应
        if (FileStorage::driver() === 'local' && $absolute === null) {
            throw new ApiException(I18n::t('file.not_found'), ErrorCode::NOT_FOUND);
        }

        return ['row' => $row, 'absolute' => $absolute];
    }

    /**
     * 是否 PDF（前端据此用 iframe 内嵌浏览器阅读器）。
     *
     * 只按扩展名判断，不走 MIME：本地上传时 `mime` 来自客户端上报，不可信；
     * 而扩展名是上传白名单校验过的，且对象存储也是按 key 扩展名推断 Content-Type。
     */
    private static function isPdf(string $ext): bool
    {
        return strtolower($ext) === 'pdf';
    }
}
