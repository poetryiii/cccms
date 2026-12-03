<?php

declare(strict_types=1);

namespace plugin\cccms\app\logic;

use plugin\cccms\support\ErrorCode;
use plugin\cccms\app\model\DictType;
use plugin\cccms\support\ApiException;
use plugin\cccms\support\ChangeLog;
use plugin\cccms\support\DictCache;
use plugin\cccms\support\FilterInput;
use plugin\cccms\support\I18n;
use plugin\cccms\support\PageQuery;
use plugin\cccms\support\SoftDelete;
use plugin\cccms\support\Tree;
use think\facade\Db;

/** 数据字典逻辑。 */
final class DictLogic
{
    /**
     * 可写字段白名单（防 Mass Assignment）。
     *
     * 类型与数据是两张表，各一份；刻意不含 `id` / `tenant_id` / `create_time` / `delete_time`，
     * `type_id` 属于字典数据（归属校验由 `assertTypeInTenant` 承担）。
     */
    private const TYPE_FIELDS = ['category_id', 'name', 'type', 'status', 'remark'];
    private const DATA_FIELDS = ['type_id', 'label', 'value', 'sort', 'status', 'remark'];

    // ---- 类型 ----
    /**
     * @param array<string, mixed> $params
     * @return array{list: list<array<string, mixed>>, total: int}
     */
    public static function typePaginate(array $params): array
    {
        $query = SoftDelete::listQuery('dict_type', $params);
        if (!empty($params['name'])) {
            $query->where('name', 'like', '%' . $params['name'] . '%');
        }
        // 标识列头筛选
        if (!empty($params['type'])) {
            $query->where('type', 'like', '%' . $params['type'] . '%');
        }
        // 分类筛选：-1 未分类，>0 该分类及其下级（见 CategoryLogic::scopeIds）
        $categoryIds = CategoryLogic::scopeIds($params['category_id'] ?? null);
        if ($categoryIds !== null) {
            $query->whereIn('category_id', $categoryIds);
        }

        // 字典类型是低频基础数据，按创建时间倒序即可（不提供列头排序）
        $query->order('id', 'desc');
        $result = PageQuery::paginate($query, $params);
        $list   = $result['list'];

        $categories = SoftDelete::apply(Db::name('category'))->column('name', 'id');
        foreach ($list as &$row) {
            $row['category_name'] = $categories[(int)$row['category_id']] ?? '';
        }
        unset($row);

        return ['total' => $result['total'], 'list' => $list];
    }

    /** @param array<string, mixed> $data */
    public static function typeCreate(array $data): int
    {
        $data = FilterInput::only($data, self::TYPE_FIELDS);

        // 唯一索引不做软删特例：回收站里的字典类型仍占用标识（`uk_type`）。
        // 查重必须包含软删行，否则新建时才会在 INSERT 上撞 1062。
        $type = (string)($data['type'] ?? '');
        if ($type !== '') {
            $exist = Db::name('dict_type')->where('type', $type)->find();
            if ($exist) {
                throw new ApiException(
                    SoftDelete::isTrashed($exist)
                        ? I18n::t('dict.type_id_trashed', ['type' => $type])
                        : I18n::t('dict.type_id_exists'),
                    ErrorCode::PARAM_INVALID
                );
            }
        }

        $id = (int)Db::name('dict_type')->insertGetId($data);
        DictCache::bump();

        return $id;
    }

    /** @param array<string, mixed> $data */
    public static function typeUpdate(int $id, array $data): void
    {
        $data = FilterInput::only($data, self::TYPE_FIELDS);

        self::assertTypeInTenant($id);
        Db::name('dict_type')->where('id', $id)->update($data);
        DictCache::bump();
    }

    public static function typeDelete(int $id): void
    {
        self::assertTypeInTenant($id);
        // 软删除：类型与其下数据一起进回收站（两条语句必须同成败，否则会留下孤儿数据）
        Db::transaction(static function () use ($id): void {
            $dataIds = SoftDelete::apply(Db::name('dict_data'))->where('type_id', $id)->column('id');
            if ($dataIds !== []) {
                SoftDelete::remove(Db::name('dict_data'), $dataIds);
            }
            SoftDelete::remove(Db::name('dict_type'), $id);
        });
        DictCache::bump();
    }

    // ---- 数据 ----
    /**
     * 字典数据列表。
     *
     * 回收站视图（`$trashed = true`）直查库、不缓存 —— 低频管理动作无收益，
     * 且会与「恢复 / 彻底删除」产生额外失效点。
     *
     * @return array<string, mixed>
     */
    public static function dataList(int $typeId, bool $trashed = false): array
    {
        self::assertTypeInTenant($typeId);

        $query = static fn (): array => SoftDelete::scope(Db::name('dict_data'), $trashed)
            ->where('type_id', $typeId)
            ->order('sort', 'asc')
            ->order('id', 'asc')
            ->select()
            ->toArray();

        // 非回收站视图走缓存（回源带互斥，防 bump() 之后同类型并发一起查库）
        return $trashed ? $query() : DictCache::remember($typeId, $query);
    }

    /** @param array<string, mixed> $data */
    public static function dataCreate(array $data): int
    {
        $data = FilterInput::only($data, self::DATA_FIELDS);

        $typeId = (int)($data['type_id'] ?? 0);
        if ($typeId <= 0) {
            throw new ApiException(I18n::t('dict.type_not_found'), ErrorCode::PARAM_INVALID);
        }
        self::assertTypeInTenant($typeId);
        self::assertValueFree($typeId, (string)($data['value'] ?? ''));

        $id = (int)Db::name('dict_data')->insertGetId($data);
        DictCache::bump();

        // 字典项是「历史数据展示会跟着变」的配置类数据，改一次影响一片，留痕价值最高
        ChangeLog::record('cccms:dict_item', $id, ChangeLog::ACTION_CREATE, [], $data + ['id' => $id], [
            'key' => (string)($data['label'] ?? ''),
        ]);

        return $id;
    }

    /** @param array<string, mixed> $data */
    public static function dataUpdate(int $id, array $data): void
    {
        $data = FilterInput::only($data, self::DATA_FIELDS);

        // type_id 变更时校验新类型属于当前租户，避免把数据挂到别的租户的类型下
        if (array_key_exists('type_id', $data)) {
            $typeId = (int)$data['type_id'];
            if ($typeId <= 0) {
                throw new ApiException(I18n::t('dict.type_not_found'), ErrorCode::NOT_FOUND);
            }
            self::assertTypeInTenant($typeId);
        }

        $current = self::assertDataInTenant($id);

        // 局部更新：任一关联键变化都要按「更新后的值」重新查重
        if (array_key_exists('type_id', $data) || array_key_exists('value', $data)) {
            self::assertValueFree(
                (int)($data['type_id'] ?? $current['type_id']),
                (string)($data['value'] ?? $current['value']),
                $id
            );
        }

        $data = $data;
        Db::name('dict_data')->where('id', $id)->update($data);
        DictCache::bump();

        // 改前 + 改后一起给：日志只能答「谁改了什么参数」，答不出「原来是什么」
        ChangeLog::record('cccms:dict_item', $id, ChangeLog::ACTION_UPDATE, $current, array_merge($current, $data), [
            'key' => (string)($current['label'] ?? ''),
        ]);
    }

    public static function dataDelete(int $id): void
    {
        $current = self::assertDataInTenant($id);
        SoftDelete::remove(Db::name('dict_data'), $id);
        DictCache::bump();

        // 删除也要留改前值：进回收站后再恢复，中间这段时间里「原来是什么」只有这里能查到
        ChangeLog::record('cccms:dict_item', $id, ChangeLog::ACTION_DELETE, $current, [], [
            'key' => (string)($current['label'] ?? ''),
        ]);
    }

    /**
     * 字典类型必须属于当前租户。
     *
     * `dict_data` 只按 `type_id` 关联，没有自己的租户列可依赖：
     * 不校验就能拿别的租户的 type_id 读出 / 写入它的字典数据。
     *
     * `withoutGlobalScope()` 保留租户边界、只解除数据权限；`withTrashed()` 让
     * 「类型已进回收站、单独恢复其下字典数据」这种入口也能通过。
     */
    private static function assertTypeInTenant(int $typeId): void
    {
        if ($typeId <= 0 || DictType::withoutGlobalScope()->withTrashed()->where('id', $typeId)->count() === 0) {
            throw new ApiException(I18n::t('dict.type_not_found'), ErrorCode::NOT_FOUND);
        }
    }

    /**
     * 字典数据必须属于当前租户（不存在或越权统一 404，不泄露「存在但看不见」）。
     *
     * @return array<string,mixed> 当前行（局部更新时用于补全查重所需字段）
     */
    private static function assertDataInTenant(int $id): array
    {
        $row = SoftDelete::apply(Db::name('dict_data'))->where('id', $id)->find();
        if (!$row) {
            throw new ApiException(I18n::t('dict.data_not_found'), ErrorCode::NOT_FOUND);
        }

        return $row;
    }

    /**
     * 同一字典类型下「值」不允许重复（只看未删除的行）。
     *
     * 为什么不在库上加唯一索引：字典值支持软删与回收站恢复，
     * 唯一索引会把「删掉再建一个同值项」也挡住（`uk_type` 就是这个坑），
     * 而恢复时还会因为历史重复值直接失败。写入前查重 + 恢复前校验更可控。
     */
    private static function assertValueFree(int $typeId, string $value, int $exceptId = 0): void
    {
        if ($value === '') {
            return; // 空值不参与唯一性（历史数据里存在空值行）
        }

        $query = SoftDelete::apply(Db::name('dict_data'))
            ->where('type_id', $typeId)
            ->where('value', $value);
        if ($exceptId > 0) {
            $query->where('id', '<>', $exceptId);
        }

        if ($query->count() > 0) {
            throw new ApiException(I18n::t('dict.data_value_exists', ['value' => $value]), ErrorCode::PARAM_INVALID);
        }
    }

    // ---- 批量操作 ----
    // 字典表是**查询构造器直查**（尚未模型化），因此这里用 SoftDelete 显式过滤，
    // 语义与用户 / 岗位一致：只作用于可见行，不可见的 id 跳过并回报。

    /**
     * 批量启用 / 禁用字典类型。
     *
     * @param array<int, int> $ids
     * @return array{affected:int,skipped:int[]}
     */
    public static function typeBatchStatus(array $ids, int $status): array
    {
        $ids      = Tree::batchIds($ids);
        $existing = array_map('intval', SoftDelete::apply(Db::name('dict_type'))->whereIn('id', $ids)->column('id'));
        $affected = $existing === []
            ? 0
            : SoftDelete::apply(Db::name('dict_type'))
                ->whereIn('id', $existing)
                ->update(['status' => $status === 0 ? 0 : 1]);

        DictCache::bump();

        return ['affected' => $affected, 'skipped' => array_values(array_diff($ids, $existing))];
    }

    /**
     * 批量删除字典类型（连同其下数据一起进回收站）。
     *
     * @param array<int, int> $ids
     * @return array{affected:int,skipped:int[]}
     */
    public static function typeBatchDelete(array $ids): array
    {
        $ids      = Tree::batchIds($ids);
        $existing = array_map('intval', SoftDelete::apply(Db::name('dict_type'))->whereIn('id', $ids)->column('id'));

        if ($existing !== []) {
            // 整批一个事务：逐个 `typeDelete()` 会开 N 个事务、触发 N 次 `DictCache::bump()`，
            // 中途异常还会留下「删了一半」的中间态
            Db::transaction(static function () use ($existing): void {
                $dataIds = SoftDelete::apply(Db::name('dict_data'))
                    ->whereIn('type_id', $existing)
                    ->column('id');
                if ($dataIds !== []) {
                    SoftDelete::remove(Db::name('dict_data'), $dataIds);
                }
                SoftDelete::remove(Db::name('dict_type'), $existing);
            });
            DictCache::bump();
        }

        return ['affected' => count($existing), 'skipped' => array_values(array_diff($ids, $existing))];
    }

    /**
     * 批量启用 / 禁用字典数据。
     *
     * @param array<int, int> $ids
     * @return array{affected:int,skipped:int[]}
     */
    public static function dataBatchStatus(array $ids, int $status): array
    {
        $ids      = Tree::batchIds($ids);
        $existing = array_map('intval', SoftDelete::apply(Db::name('dict_data'))->whereIn('id', $ids)->column('id'));
        $affected = $existing === []
            ? 0
            : SoftDelete::apply(Db::name('dict_data'))
                ->whereIn('id', $existing)
                ->update(['status' => $status === 0 ? 0 : 1]);

        DictCache::bump();

        return ['affected' => $affected, 'skipped' => array_values(array_diff($ids, $existing))];
    }

    /**
     * 批量删除字典数据（软删）。
     *
     * @param array<int, int> $ids
     * @return array{affected:int,skipped:int[]}
     */
    public static function dataBatchDelete(array $ids): array
    {
        $ids      = Tree::batchIds($ids);
        $existing = array_map('intval', SoftDelete::apply(Db::name('dict_data'))->whereIn('id', $ids)->column('id'));

        $affected = $existing === [] ? 0 : SoftDelete::remove(Db::name('dict_data'), $existing);
        DictCache::bump();

        return ['affected' => $affected, 'skipped' => array_values(array_diff($ids, $existing))];
    }
}
