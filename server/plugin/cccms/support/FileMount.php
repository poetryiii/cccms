<?php

declare(strict_types=1);

namespace plugin\cccms\support;

use plugin\cccms\app\logic\FileLogic;
use plugin\cccms\app\model\File;
use plugin\cccms\app\model\FileRelation;
use think\facade\Db;

/**
 * 附件挂载：把「附件」与「业务对象」解耦（序号 45）。
 *
 * 此前业务侧只能自己在业务表里存一个 `file_id`（或一串 JSON），带来三个必然问题：
 *   - 一个业务对象要多个附件时，字段形状各写各的（`file_id` / `files` / `images`…）；
 *   - 附件被替换后旧 file_id 没人清理，回收站里看不出它还被谁引用；
 *   - 同一个附件被两个业务复用时，删一个业务会把另一边的附件解挂。
 *
 * 统一成一张关联表后：
 *   - 业务对象 = `owner_type`（`插件:模块`，如 `cccms:user`）+ `owner_id`；
 *   - 同一对象可以有多组附件，用 `field` 区分（`avatar` / `contract` / 空 = 默认组）；
 *   - 挂载只校验附件**可见性**（数据范围 + 租户），不改附件归属；
 *   - 解挂只删关联行，不删附件、不删物理文件。
 *
 * 所有写入都要求附件对当前用户可见：否则「知道 file_id 就能挂到自己的业务对象上」，
 * 等于绕过附件的下载鉴权把别人的私有文件变成自己的。
 */
final class FileMount
{
    /** 业务对象类型：`插件:模块`（全小写，允许数字与下划线） */
    private const OWNER_TYPE = '/^[a-z0-9_]{1,32}:[a-z0-9_]{1,32}$/';

    /** 附件分组名：允许空（默认组） */
    private const FIELD = '/^[a-z0-9_]{0,64}$/';

    /** 单次挂载上限：与批量操作上限一致，避免一次请求挂上万个关联行 */
    public const MAX_FILES = 200;

    /**
     * 挂载（幂等：已挂载的不会重复插入，只更新顺序）。
     *
     * @param  array<int,mixed> $fileIds
     * @return array{attached:int,skipped:int} attached=新增关联数，skipped=已存在数
     */
    public static function mount(string $ownerType, int $ownerId, array $fileIds, string $field = ''): array
    {
        [$ownerType, $ownerId, $field] = self::normalizeOwner($ownerType, $ownerId, $field);
        $fileIds = self::normalizeFiles($fileIds);

        self::assertVisible($fileIds);

        return Db::transaction(static function () use ($ownerType, $ownerId, $field, $fileIds): array {
            $existing = array_map(
                'intval',
                FileRelation::newScopedQuery()
                    ->where('owner_type', $ownerType)
                    ->where('owner_id', $ownerId)
                    ->where('field', $field)
                    ->whereIn('file_id', $fileIds)
                    ->column('file_id')
            );

            $rows = [];
            $sort = self::nextSort($ownerType, $ownerId, $field);
            foreach ($fileIds as $fileId) {
                if (in_array($fileId, $existing, true)) {
                    continue;
                }
                $rows[] = [
                    'owner_type'  => $ownerType,
                    'owner_id'    => $ownerId,
                    'field'       => $field,
                    'file_id'     => $fileId,
                    'sort'        => $sort++,
                    'create_by'   => (int)(DataScope::currentUser()?->id ?? 0),
                    'create_time' => date('Y-m-d H:i:s'),
                ];
            }

            if ($rows !== []) {
                FileRelation::newScopedQuery()->insertAll($rows);
            }

            return ['attached' => count($rows), 'skipped' => count($existing)];
        });
    }

    /**
     * 用给定集合**整体替换**某组挂载（表单提交最常用：传当前全部附件即可）。
     *
     * @param  array<int,mixed> $fileIds
     * @return array{attached:int,detached:int}
     */
    public static function sync(string $ownerType, int $ownerId, array $fileIds, string $field = ''): array
    {
        [$ownerType, $ownerId, $field] = self::normalizeOwner($ownerType, $ownerId, $field);
        $fileIds = self::normalizeFiles($fileIds, true);

        return Db::transaction(static function () use ($ownerType, $ownerId, $field, $fileIds): array {
            $current = array_map(
                'intval',
                FileRelation::newScopedQuery()
                    ->where('owner_type', $ownerType)
                    ->where('owner_id', $ownerId)
                    ->where('field', $field)
                    ->column('file_id')
            );

            $remove = array_values(array_diff($current, $fileIds));
            if ($remove !== []) {
                FileRelation::newScopedQuery()
                    ->where('owner_type', $ownerType)
                    ->where('owner_id', $ownerId)
                    ->where('field', $field)
                    ->whereIn('file_id', $remove)
                    ->delete();
            }

            $result = self::mount($ownerType, $ownerId, $fileIds, $field);

            return ['attached' => $result['attached'], 'detached' => count($remove)];
        });
    }

    /**
     * 解挂指定附件（`$fileIds` 为空 = 解挂该对象该组的全部附件）。
     *
     * @param  array<int,mixed> $fileIds
     * @return int 删除的关联行数
     */
    public static function unmount(string $ownerType, int $ownerId, array $fileIds = [], string $field = ''): int
    {
        [$ownerType, $ownerId, $field] = self::normalizeOwner($ownerType, $ownerId, $field);

        $query = FileRelation::newScopedQuery()
            ->where('owner_type', $ownerType)
            ->where('owner_id', $ownerId)
            ->where('field', $field);

        if ($fileIds !== []) {
            $query->whereIn('file_id', self::normalizeFiles($fileIds, true));
        }

        return (int)$query->delete();
    }

    /**
     * 某业务对象的附件（已补 url / 缩略图 / 类型标记等展示字段）。
     *
     * 关联行先按挂载顺序取，再按 id 批量取附件：附件被删（进回收站）时**跳过**该行，
     * 不返回 `null` 占位 —— 前端拿到空文件卡片只会当成加载失败。
     *
     * @return array<int,array<string,mixed>>
     */
    public static function files(string $ownerType, int $ownerId, string $field = ''): array
    {
        [$ownerType, $ownerId, $field] = self::normalizeOwner($ownerType, $ownerId, $field);

        $relations = FileRelation::newScopedQuery()
            ->where('owner_type', $ownerType)
            ->where('owner_id', $ownerId)
            ->where('field', $field)
            ->order('sort', 'asc')
            ->order('id', 'asc')
            ->select()->toArray();
        if ($relations === []) {
            return [];
        }

        $ids = array_values(array_unique(array_map(static fn (array $row): int => (int)$row['file_id'], $relations)));
        $files = [];
        foreach (File::newScopedQuery()->whereIn('id', $ids)->select()->toArray() as $file) {
            $files[(int)$file['id']] = $file;
        }

        $out = [];
        foreach ($relations as $relation) {
            $file = $files[(int)$relation['file_id']] ?? null;
            if ($file === null) {
                continue;
            }
            $file['field']   = (string)$relation['field'];
            $file['sort']    = (int)$relation['sort'];
            $file['attached_at'] = (string)($relation['create_time'] ?? '');
            $out[] = $file;
        }

        return FileLogic::present($out);
    }

    /**
     * 附件被彻底删除时的清理：删掉所有指向它的关联行。
     *
     * 软删（进回收站）**不清理**：恢复附件后关联应原样回来，否则「恢复」只是恢复了文件，
     * 业务页面里依然是空白。
     *
     * @param array<int,mixed> $fileIds
     */
    public static function detachFiles(array $fileIds): int
    {
        $fileIds = array_values(array_unique(array_filter(
            array_map('intval', $fileIds),
            static fn (int $id): bool => $id > 0
        )));
        if ($fileIds === []) {
            return 0;
        }

        return (int)FileRelation::withoutGlobalScope()->whereIn('file_id', $fileIds)->delete();
    }

    /**
     * 业务对象被删除时的清理（业务模块在自己删除主数据时显式调用）。
     */
    public static function purgeOwner(string $ownerType, int $ownerId, string $field = ''): int
    {
        [$ownerType, $ownerId, $field] = self::normalizeOwner($ownerType, $ownerId, $field);

        $query = FileRelation::newScopedQuery()
            ->where('owner_type', $ownerType)
            ->where('owner_id', $ownerId);
        if ($field !== '') {
            $query->where('field', $field);
        }

        return (int)$query->delete();
    }

    // ------------------------------------------------------------------
    // 内部
    // ------------------------------------------------------------------

    /**
     * @param  array<int,mixed> $fileIds
     * @return int[]
     */
    private static function normalizeFiles(array $fileIds, bool $allowEmpty = false): array
    {
        $fileIds = array_values(array_unique(array_filter(
            array_map('intval', $fileIds),
            static fn (int $id): bool => $id > 0
        )));

        if ($fileIds === [] && !$allowEmpty) {
            throw new ApiException(I18n::t('common.select_required'), ErrorCode::PARAM_INVALID);
        }
        if (count($fileIds) > self::MAX_FILES) {
            throw new ApiException(I18n::t('common.batch_limit', ['max' => self::MAX_FILES]), ErrorCode::PARAM_INVALID);
        }

        return $fileIds;
    }

    /**
     * @return array{0:string,1:int,2:string}
     */
    private static function normalizeOwner(string $ownerType, int $ownerId, string $field): array
    {
        $ownerType = strtolower(trim($ownerType));
        $field     = strtolower(trim($field));

        if (preg_match(self::OWNER_TYPE, $ownerType) !== 1) {
            throw new ApiException(I18n::t('file.owner_invalid'), ErrorCode::PARAM_INVALID);
        }
        if ($ownerId <= 0) {
            throw new ApiException(I18n::t('file.owner_invalid'), ErrorCode::PARAM_INVALID);
        }
        if (preg_match(self::FIELD, $field) !== 1) {
            throw new ApiException(I18n::t('file.owner_invalid'), ErrorCode::PARAM_INVALID);
        }

        return [$ownerType, $ownerId, $field];
    }

    /**
     * 附件必须对当前用户可见（租户 + 数据范围）。
     *
     * @param array<int,int> $fileIds
     */
    private static function assertVisible(array $fileIds): void
    {
        $visible = array_map('intval', File::newScopedQuery()->whereIn('id', $fileIds)->column('id'));
        $missing = array_values(array_diff($fileIds, $visible));
        if ($missing === []) {
            return;
        }

        // 区分「不存在」与「越权」：提示不同，但都不泄露附件内容
        if (File::withoutGlobalScope()->whereIn('id', $missing)->count() > 0) {
            throw new ApiException(I18n::t('file.no_permission'), ErrorCode::NO_PERMISSION);
        }

        throw new ApiException(I18n::t('file.not_found'), ErrorCode::NOT_FOUND);
    }

    /** 新挂载项排在已有项之后 */
    private static function nextSort(string $ownerType, int $ownerId, string $field): int
    {
        return (int)FileRelation::newScopedQuery()
            ->where('owner_type', $ownerType)
            ->where('owner_id', $ownerId)
            ->where('field', $field)
            ->max('sort') + 1;
    }
}
