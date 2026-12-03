<?php

declare(strict_types=1);

namespace plugin\cccms\app\logic;

use plugin\cccms\support\ErrorCode;
use plugin\cccms\support\ApiException;
use plugin\cccms\support\FilterInput;
use plugin\cccms\support\I18n;
use plugin\cccms\support\SoftDelete;
use plugin\cccms\support\Tree;
use think\facade\Db;

/**
 * 通用分类逻辑（sys_category，按 module 隔离）。
 *
 * 服务两个模块：字典类型分类（dict）、附件分类（file）。
 *
 * 权限为什么按模块拆成两套 slug（cccms:dict:category_* / cccms:file:category_*）？
 * 因为「按钮节点必须先挂到一个 status=1 的菜单上」——若共用一个 cccms:category:*，
 * 挂任何一个菜单都会让另一个模块的授权互相牵连。拆开后各模块自洽，实现仍然只有这一份。
 *
 * 本表是**查询构造器直查**（尚未模型化）。删除前的占用校验读的是同模块的业务表，
 * 只判「有没有数据挂着」，与操作者能看哪些行无关（`@data-scope-ignore`）。
 */
final class CategoryLogic
{
    /** 允许的模块（白名单，避免前端传任意值污染数据） */
    private const MODULES = ['dict', 'file'];

    /** 模块 → [业务表, 外键列]，用于删除前的占用校验 */
    private const REF_TABLES = [
        'dict' => ['dict_type', 'category_id'],
        'file' => ['file', 'category_id'],
    ];

    /**
     * 允许写入的字段（白名单，避免前端塞入 id / module 之类的列）。
     *
     * 对外可见：`FileController` 的 `#[Restrict]` 必须与这里同一份口径 ——
     * 两处各写一遍的结果是「属性路由放行的列」和「逻辑层接受的列」慢慢漂移，
     * 表现成「提交了但没生效」，且没有任何报错。
     */
    public const FIELDS = ['parent_id', 'name', 'sort', 'status', 'remark'];

    /** 同上，外加更新入口用的行标识（更新接口的 id 也在请求体里） */
    public const FIELDS_WITH_ID = [...self::FIELDS, 'id'];

    /**
     * 分类树（按模块）。
     *
     * `$trashed=true` 时返回**平铺**的已删分类：回收站里的节点，其父节点可能还活着，
     * 拼树会漏掉「父未删、子已删」的节点。
     *
     * @return list<array<string, mixed>>
     */
    public static function tree(string $module, bool $trashed = false): array
    {
        self::assertModule($module);
        $all = SoftDelete::scope(Db::name('category'), $trashed)
            ->where('module', $module)
            ->order('sort', 'asc')
            ->order('id', 'asc')
            ->select()->toArray();

        return $trashed ? $all : Tree::buildTree($all, 0);
    }

    /**
     * 把前端传来的 category_id 解析成查询条件。
     *
     * 约定：不传 / 0 = 不筛选（全部）；-1 = 未分类（category_id = 0）；>0 = 该分类及其所有下级。
     *
     * @param  mixed      $categoryId
     * @return int[]|null null 表示不加条件
     */
    public static function scopeIds(mixed $categoryId): ?array
    {
        if ($categoryId === null || $categoryId === '') {
            return null;
        }

        $id = (int)$categoryId;
        if ($id === 0) {
            return null;
        }

        return $id < 0 ? [0] : self::subtreeIds($id);
    }

    /**
     * 分类自身 + 所有后代 id（选中父分类时同时统计子分类的数据）。
     *
     * @return array<int, int|string>
     */
    public static function subtreeIds(int $id): array
    {
        return Tree::subtreeIds(
            SoftDelete::apply(Db::name('category'))->column('parent_id', 'id'),
            [$id]
        );
    }

    /** @param array<string, mixed> $data */
    public static function create(string $module, array $data): int
    {
        self::assertModule($module);

        $data = self::pick($data);
        if (($data['name'] ?? '') === '') {
            throw new ApiException(I18n::t('category.name_required'), ErrorCode::PARAM_INVALID);
        }

        self::assertNameUnique($module, (int)($data['parent_id'] ?? 0), (string)$data['name']);

        $data['module']      = $module;
        $data['create_time'] = date('Y-m-d H:i:s');

        return (int)Db::name('category')->insertGetId($data);
    }

    /** @param array<string, mixed> $data */
    public static function update(int $id, array $data): void
    {
        $row = self::assertExists($id);
        $data = self::pick($data);

        if (array_key_exists('name', $data) && (string)$data['name'] === '') {
            throw new ApiException(I18n::t('category.name_required'), ErrorCode::PARAM_INVALID);
        }

        // 不允许把自己或自己的下级设为上级，否则树会成环
        if (array_key_exists('parent_id', $data)) {
            $parentId = (int)$data['parent_id'];
            if ($parentId === $id || in_array($parentId, self::subtreeIds($id), true)) {
                throw new ApiException(I18n::t('category.parent_invalid'), ErrorCode::PARAM_INVALID);
            }
        }

        if (!$data) {
            return;
        }

        // 重名校验取「改名后的最终值」：只改 parent_id 时用原名字一起判
        if (array_key_exists('name', $data) || array_key_exists('parent_id', $data)) {
            self::assertNameUnique(
                (string)$row['module'],
                (int)($data['parent_id'] ?? $row['parent_id']),
                (string)($data['name'] ?? $row['name']),
                $id
            );
        }

        $data['update_time'] = date('Y-m-d H:i:s');
        Db::name('category')->where('id', $id)->update($data);
    }

    public static function delete(int $id): void
    {
        $row = self::assertExists($id);

        // 「查占用 → 软删」必须在同一事务里：否则刚查完没有子分类 / 没有引用，
        // 另一个请求就把子分类或数据挂了进来，删完就成了一棵孤儿树
        Db::transaction(static function () use ($id, $row): void {
            if (SoftDelete::apply(Db::name('category'))->where('parent_id', $id)->count() > 0) {
                throw new ApiException(I18n::t('category.has_children'), ErrorCode::PARAM_INVALID);
            }

            $ref = self::REF_TABLES[$row['module']] ?? null;
            if ($ref !== null && SoftDelete::apply(Db::name($ref[0]))->where($ref[1], $id)->count() > 0) {
                throw new ApiException(I18n::t('category.has_data'), ErrorCode::PARAM_INVALID);
            }

            // 软删除：进回收站
            SoftDelete::remove(Db::name('category'), $id);
        });
    }

    /**
     * 同一模块、同一父节点下不允许重名。
     *
     * 此前没有这层校验，同一父节点下可以建无数同名分类，前端树里两个一模一样的名字，
     * 用户选哪个都像是 bug。数据库层也不好加唯一键（软删除行仍占着键），
     * 因此在写入口校验；纯前端拦截不算数 —— 接口照样能被直接调。
     */
    private static function assertNameUnique(string $module, int $parentId, string $name, int $exceptId = 0): void
    {
        if ($name === '') {
            return;
        }

        $query = SoftDelete::apply(Db::name('category'))
            ->where('module', $module)
            ->where('parent_id', $parentId)
            ->where('name', $name);
        if ($exceptId > 0) {
            $query->where('id', '<>', $exceptId);
        }

        if ($query->count() > 0) {
            throw new ApiException(I18n::t('category.name_duplicated'), ErrorCode::PARAM_INVALID);
        }
    }

    private static function assertModule(string $module): void
    {
        if (!in_array($module, self::MODULES, true)) {
            throw new ApiException(I18n::t('category.unknown_module', ['module' => $module]), ErrorCode::PARAM_INVALID);
        }
    }

    /**
     * @param array<string,mixed> $data
     *
     * @return array<string, mixed>
     */
    private static function pick(array $data): array
    {
        return FilterInput::only($data, self::FIELDS);
    }

    /** @return array<string, mixed> */
    private static function assertExists(int $id): array
    {
        $row = SoftDelete::apply(Db::name('category'))->where('id', $id)->find();
        if (!$row) {
            throw new ApiException(I18n::t('category.not_found'), ErrorCode::NOT_FOUND);
        }

        return $row;
    }

}
