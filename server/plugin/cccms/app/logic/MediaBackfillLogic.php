<?php

declare(strict_types=1);

namespace plugin\cccms\app\logic;

use plugin\cccms\app\model\File;
use plugin\cccms\support\FileStorage;
use plugin\cccms\support\Media\MediaProcessor;
use think\db\BaseQuery;
use Throwable;

/**
 * 存量附件回填：给入库时还没有媒体元数据的老附件补上时长 / 宽高 / 封面 / 缩略图。
 *
 * ## 为什么需要它
 *
 * 媒体能力是后加的：`sys_file` 的 `duration / width / height / cover_path / thumb_path`
 * 全部 `DEFAULT 0 / ''`，所以**新上传**才有封面和缩略图，历史附件永远是空 ——
 * 附件库里几千条老视频没有封面、老图片还在拉原图，功能等于只对新数据生效。
 *
 * ## 为什么要读回对象
 *
 * 回填发生在入库之后，源文件早就不在本地（本地驱动 move 走了、云驱动读完即丢），
 * 因此必须 `FileStorage::downloadTo()` 把对象读回临时文件。本地驱动直接拿盘上路径，
 * 不重复下载。
 *
 * ## 边界
 *
 * - 只处理「缺东西」的行：四列都有值的直接跳过，重复跑不产生额外写入；
 * - 单轮有上限（`--limit`）：几千条附件一次性跑完会占满 CPU，分轮更可控；
 * - 逐行独立失败：某一条下载失败 / 探帧失败只记一条，不中断整轮；
 * - `--dry-run` 只统计不写库，用于先看量级。
 *
 * ## 「待处理」只有一处口径
 *
 * 「该补哪些行」由 `applyBackfillScope()` 统一给出，`pending()`（要处理的）与
 * `remaining()`（还剩多少）都走它。两处各写一份的直接后果是
 * 「跳过 14 条」与「还有 14 行待处理」同时出现 —— 判定能补的和判定该补的
 * 不是同一个条件，于是永远收敛不了。
 *
 * 这个条件必须**按产出能力**写，不能简单写成「任一列为空」：
 * 视频只产封面（`FileLogic::analyzeFile()` 不给视频出缩略图，`thumb_path` 恒空），
 * 图片只产缩略图、且源宽不超过 `thumbnail.max_width` 时刻意不生成（只缩不放）。
 * 这两类行留在条件里就是「补不上 + 消不掉」。
 */
final class MediaBackfillLogic
{
    /** 单轮默认扫描行数 */
    public const DEFAULT_LIMIT = 100;

    /**
     * 跑一轮回填。
     *
     * @param string $type `all` / `video` / `image`
     * @return array{scanned:int,covers:int,thumbs:int,meta:int,skipped:int,failed:int,last_id:int,messages:array<int,string>}
     */
    public static function run(
        bool $dryRun = false,
        int $limit = self::DEFAULT_LIMIT,
        int $afterId = 0,
        string $type = 'all'
    ): array {
        $result = [
            'scanned' => 0, 'covers' => 0, 'thumbs' => 0, 'meta' => 0,
            'skipped' => 0, 'failed' => 0, 'last_id' => $afterId, 'messages' => [],
        ];

        if (!MediaProcessor::available()) {
            $result['messages'][] = '媒体能力不可用（ffmpeg/ffprobe 缺失或被禁用），先跑 `cccms:doctor --only=media`';

            return $result;
        }

        $limit = $limit > 0 ? $limit : self::DEFAULT_LIMIT;
        $rows  = self::pending($afterId, $limit, $type);

        foreach ($rows as $row) {
            $result['scanned']++;
            $result['last_id'] = (int)$row['id'];

            $ext     = strtolower((string)($row['ext'] ?? ''));
            $isVideo = MediaProcessor::isVideo($ext);
            $isImage = !$isVideo && FileStorage::isImage($ext);

            // 类型过滤已下推到 SQL，这里只是防御：筛选条件与 process() 的能力判定必须一致
            if (!$isVideo && !$isImage) {
                $result['skipped']++;
                continue;
            }

            try {
                $outcome = self::process($row, $isVideo, $dryRun);
            } catch (Throwable $e) {
                $result['failed']++;
                $result['messages'][] = '#' . $row['id'] . ' ' . $e->getMessage();
                continue;
            }

            // 写派生对象失败不能算「跳过」：跳过意味着这行本来就不缺东西。
            // 混在一起的表现是「跳过 14 / 待处理 14」—— 数量对得上，问题却看不见
            if ($outcome['errors'] !== []) {
                $result['failed']++;
                foreach ($outcome['errors'] as $error) {
                    $result['messages'][] = '#' . $row['id'] . ' ' . $error;
                }
            }

            $columns = $outcome['columns'];

            if ($columns === []) {
                if ($outcome['errors'] === []) {
                    $result['skipped']++;
                }
                continue;
            }

            $result['meta']   += isset($columns['width']) ? 1 : 0;
            $result['covers'] += isset($columns['cover_path']) ? 1 : 0;
            $result['thumbs'] += isset($columns['thumb_path']) ? 1 : 0;
        }

        return $result;
    }

    /**
     * 待回填的行（游标式分轮：`id > $afterId`）。
     *
     * `withoutAllScopes` 的理由必须写明：这是平台级维护任务，按派生列全量扫描，
     * 但只写回该行自己的数据 —— 加租户/数据权限反而会漏掉别人的历史附件。
     *
     * @return array<int,array<string,mixed>>
     */
    private static function pending(int $afterId, int $limit, string $type): array
    {
        $query = File::withoutAllScopes('存量回填是平台级维护：按缺失的派生列全量扫描，逐行写回自身归属，不能叠加操作者的数据权限')
            ->where('id', '>', $afterId)
            ->order('id', 'asc')
            ->limit($limit);

        self::applyBackfillScope($query, $type);

        return $query->select()->toArray();
    }

    /**
     * 「需要回填」的唯一口径：`pending()`（要处理的）与 `remaining()`（还剩多少）共用。
     *
     * 条件按**产出能力**分类型写，不能图省事写成「任一列为空」——
     * 视频只产封面（`thumb_path` 恒空）、小图刻意不产缩略图（只缩不放），
     * 这类行一律不该进结果，否则就是「跳过 N 条」和「还剩 N 条」同时出现、
     * 每轮都跑但计数永不下降。
     *
     * @param BaseQuery $query
     * @param string    $type  `all` / `video` / `image`（与命令的 `--type` 同口径）
     */
    private static function applyBackfillScope(BaseQuery $query, string $type): void
    {
        $videoExt = MediaProcessor::VIDEO_EXT;
        $imageExt = array_values(array_unique(array_map('strtolower', FileStorage::imageExtensions())));

        // 缩略图开关直接决定「图片还缺不缺东西」：关掉时永远不生成，这类行留在结果里没有意义
        $thumbEnabled = (bool)config('plugin.cccms.media.thumbnail.enabled', true);
        $thumbMax     = (int)config('plugin.cccms.media.thumbnail.max_width', 320);

        $query->whereNull('delete_time');

        // 只扫能处理的类型：pdf/zip 这类既没有封面也没有缩略图
        if ($type === 'video') {
            $query->whereIn('ext', $videoExt);
        } elseif ($type === 'image') {
            $query->whereIn('ext', $imageExt);
        } else {
            $query->whereIn('ext', array_values(array_unique(array_merge($videoExt, $imageExt))));
        }

        $query->where(static function ($q) use ($videoExt, $imageExt, $thumbEnabled, $thumbMax): void {
            // 视频：缺封面，或缺元数据（宽为 0 时封面也还没试过）
            $q->where(static function ($v) use ($videoExt): void {
                $v->whereIn('ext', $videoExt)
                    ->where(static function ($m): void {
                        $m->where('cover_path', '')->whereOr('width', 0);
                    });
            })
            // 图片：缺元数据，或「宽度超过阈值却没有缩略图」
            ->whereOr(static function ($i) use ($imageExt, $thumbEnabled, $thumbMax): void {
                $i->whereIn('ext', $imageExt)
                    ->where(static function ($m) use ($thumbEnabled, $thumbMax): void {
                        // width = 0 时还不知道该不该生成缩略图，先纳入：补完元数据后自然出队
                        $m->where('width', 0);

                        if ($thumbEnabled && $thumbMax > 0) {
                            $m->whereOr(static function ($t) use ($thumbMax): void {
                                $t->where('thumb_path', '')->where('width', '>', $thumbMax);
                            });
                        }
                    });
            });
        });
    }

    /**
     * 处理一行：解析本地文件 → 探测/生成 → 写回。
     *
     * 返回值刻意把「写成功的列」与「失败原因」分开：只返回列的话，派生对象写入失败
     * （存储驱动 5xx、证书、桶权限）和「本来就没什么可写」长得一模一样，
     * 调用方只能记成一条「跳过」，问题就被吞了。
     *
     * @param  array<string,mixed> $row
     * @return array{columns:array<string,mixed>,errors:array<int,string>}
     *         columns 为空 = 没有可写的列；errors 非空 = 试过但没写成
     */
    private static function process(array $row, bool $isVideo, bool $dryRun): array
    {
        $id   = (int)$row['id'];
        $path = (string)$row['path'];
        $ext  = strtolower((string)($row['ext'] ?? ''));

        $local     = FileStorage::localPath($path);
        $temporary = false;

        if ($local === null) {
            $tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cccms_backfill_' . bin2hex(random_bytes(6)) . '.' . ($ext !== '' ? $ext : 'bin');
            try {
                if (!FileStorage::downloadTo($path, $tmp)) {
                    throw new \RuntimeException('对象读取失败（文件可能已被手工删除）：' . $path);
                }
            } catch (Throwable $e) {
                @unlink($tmp);
                throw $e;
            }
            $local     = $tmp;
            $temporary = true;
        }

        try {
            $media = FileLogic::analyzeFile($local, $ext);
        } finally {
            if ($temporary) {
                @unlink($local);
            }
        }

        $updates = [];

        // 元数据：只补 0 值，不覆盖已有数据（可能有业务侧手工修正过）
        if ((int)($row['width'] ?? 0) === 0 && $media['width'] > 0) {
            $updates['width']    = $media['width'];
            $updates['height']   = $media['height'];
            $updates['duration'] = $media['duration'];
        }

        if ($dryRun) {
            // 与真实路径同口径：视频只算封面、图片只算缩略图，否则 dry-run 会虚报数量
            if ($isVideo && (string)($row['cover_path'] ?? '') === '' && $media['cover_body'] !== null) {
                $updates['cover_path'] = '(dry-run)';
            }
            if (!$isVideo && (string)($row['thumb_path'] ?? '') === '' && $media['thumb_body'] !== null) {
                $updates['thumb_path'] = '(dry-run)';
            }

            return ['columns' => $updates, 'errors' => []];
        }

        $errors = [];

        // 探不到宽高 = 这个文件解不开（源文件损坏 / 格式不支持）。
        // 宽为 0 的行下一轮还会被选中，不给原因就又是一轮「跳过但待处理」
        if ($media['width'] <= 0) {
            $errors[] = '解析失败：探不到宽高（源文件可能损坏或格式不支持）';
        }

        // 派生对象：只补缺的。已有封面/缩略图的保留 —— 重生成会让同一附件换一次 URL，
        // 前端缓存与外部引用（业务插件、外部系统）都会失效。
        // 按类型只取用得上的那份：视频没有缩略图，图片没有封面（见 analyzeFile()）
        $derived = [];
        if ($isVideo && (string)($row['cover_path'] ?? '') === '') {
            $derived['cover_body'] = $media['cover_body'];
        }
        if (!$isVideo && (string)($row['thumb_path'] ?? '') === '') {
            $derived['thumb_body'] = $media['thumb_body'];
            $derived['thumb_ext']  = $media['thumb_ext'];
        }

        // 该生成却没生成出来：只有「确实该有」（视频要封面、超过阈值的图要缩略图）才算失败。
        // 小图本来就不生成缩略图，那是设计如此，不能报错
        $thumbMax = (int)config('plugin.cccms.media.thumbnail.max_width', 320);
        if (isset($derived['cover_body']) && $derived['cover_body'] === null) {
            $errors[] = '封面生成失败（截帧无输出，源文件可能损坏或格式不支持）';
        }
        if (isset($derived['thumb_body']) && $derived['thumb_body'] === null && $media['width'] > $thumbMax) {
            $errors[] = '缩略图生成失败（解码无输出，源文件可能损坏或格式不支持）';
        }

        $written = $derived !== [] ? FileLogic::applyDerived($id, $path, $derived, $errors) : [];

        $columns = $updates + $written;

        if ($columns !== []) {
            try {
                // 只更新这一行的派生列：这一行的归属已确定，再套数据权限可能命中 0 行
                File::withoutGlobalScope()->where('id', $id)->update($columns);
            } catch (Throwable $e) {
                $errors[] = '写回数据库失败：' . $e->getMessage();
            }
        }

        return ['columns' => $columns, 'errors' => $errors];
    }

    /**
     * 还有多少行没补（用于命令行提示"再来一轮"）。
     *
     * `$type` 必须与命令的 `--type` 一致：只补视频时却按全类型统计，
     * 提示里的数字就会永远不降，等于告诉用户可以继续跑。
     */
    public static function remaining(string $type = 'all'): int
    {
        $query = File::withoutAllScopes('存量回填是平台级维护：统计待补行数，不读业务数据');

        self::applyBackfillScope($query, $type);

        return (int)$query->count();
    }
}
