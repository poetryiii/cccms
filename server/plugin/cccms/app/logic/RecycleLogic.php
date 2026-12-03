<?php

declare(strict_types=1);

namespace plugin\cccms\app\logic;

use plugin\cccms\support\ErrorCode;
use plugin\cccms\app\model\Crontab;
use plugin\cccms\app\model\Dept;
use plugin\cccms\app\model\File;
use plugin\cccms\app\model\FileRelation;
use plugin\cccms\app\model\Menu;
use plugin\cccms\app\model\RoleNode;
use plugin\cccms\app\model\User;
use plugin\cccms\support\ApiException;
use plugin\cccms\support\DictCache;
use plugin\cccms\support\FileStorage;
use plugin\cccms\support\I18n;
use plugin\cccms\support\PermissionCache;
use plugin\cccms\support\SoftDelete;
use support\Log;
use think\facade\Db;
use Throwable;
use think\db\BaseQuery;

/**
 * 回收站：统一管理各模块「软删除」数据的**恢复 / 彻底删除**。
 *
 * 列表刻意不在这里做：各模块页面点「回收站」按钮后，用的是**自己的列表接口 + `trashed=1`**
 * （见 `SoftDelete::listQuery`），所以同一张表、同一套列，只是换了数据源。
 * 这里只负责两个写操作：按 `type` 找到表，并做恢复前的约束校验。
 *
 * 恢复约束：
 *   - 带唯一键的表（user.username / role.code / post.code / dict_type.type）
 *     若唯一值已被新数据占用，恢复会失败，这里提前给出可读提示；
 *   - 部门 / 分类这类树结构，上级还在回收站时不允许恢复，避免出现「挂在已删节点下」的孤儿。
 */
final class RecycleLogic
{
    /** 类型 => [表名, 中文名, 名称列, 次要列(可为空)] */
    private const TYPES = [
        'user'      => ['table' => 'user',      'label' => '用户',        'name' => 'username',      'sub' => 'nickname'],
        'role'      => ['table' => 'role',      'label' => '角色',        'name' => 'name',          'sub' => 'code'],
        'dept'      => ['table' => 'dept',      'label' => '部门',        'name' => 'name',          'sub' => ''],
        'post'      => ['table' => 'post',      'label' => '岗位',        'name' => 'name',          'sub' => 'code'],
        'dict_type' => ['table' => 'dict_type', 'label' => '字典类型',    'name' => 'name',          'sub' => 'type'],
        'dict_data' => ['table' => 'dict_data', 'label' => '字典数据',    'name' => 'label',         'sub' => 'value'],
        'category'  => ['table' => 'category',  'label' => '分类',        'name' => 'name',          'sub' => 'module'],
        'crontab'   => ['table' => 'crontab',   'label' => '定时任务',    'name' => 'name',          'sub' => 'expression'],
        'data_rule' => ['table' => 'data_rule', 'label' => '数据权限规则', 'name' => 'name',         'sub' => 'field'],
        'file'      => ['table' => 'file',      'label' => '附件',        'name' => 'original_name', 'sub' => 'ext'],
        'menu'      => ['table' => 'menu',      'label' => '菜单/权限节点', 'name' => 'title',        'sub' => 'node'],
        'notice'    => ['table' => 'notice',    'label' => '通知公告',    'name' => 'title',         'sub' => 'type'],
    ];

    /** 带唯一键的表：恢复前要检查唯一值是否已被占用 */
    private const UNIQUE_COLUMN = [
        'user'      => 'username',
        'role'      => 'code',
        'post'      => 'code',
        'dict_type' => 'type',
        'menu'      => 'node',
    ];

    /** 有上级的类型：恢复前要检查上级是否还在回收站，避免出现「挂在已删节点下」的孤儿 */
    private const PARENTS = [
        'dept'      => ['column' => 'parent_id', 'table' => 'dept'],
        'category'  => ['column' => 'parent_id', 'table' => 'category'],
        'dict_data' => ['column' => 'type_id',   'table' => 'dict_type'],
        'menu'      => ['column' => 'parent_id', 'table' => 'menu'],
    ];

    /**
     * 参与数据权限的类型 => 模型类。
     *
     * 恢复 / 彻底删除是**写操作**，必须与列表同一口径：数据档位（仅本人 / 本部门 /
     * 自定义规则）在回收站同样生效，否则持有回收站权限、但范围被收窄的账号可以枚举
     * id 去恢复 / 彻底删除同租户内自己看不见的数据（越权写）。
     *
     * 其余类型在各自模型里声明 `$dataScope = false`（组织架构 / 基础数据只按权限节点
     * 控制，不按人收窄），因此不需要额外过滤 —— 租户边界已由 `self::query()` 保证。
     */
    private const SCOPED_MODEL = [
        'user'    => User::class,
        'dept'    => Dept::class,
        'file'    => File::class,
        'crontab' => Crontab::class,
    ];

    /**
     * 各类型的「恢复 / 彻底删除」权限挂在**哪张菜单**下。
     *
     * 按菜单而不是按表授权：回收站入口在各列表页，权限也该跟着页面走 ——
     * 「能管用户回收站」就在「用户管理」下勾，而不是给一个跨模块的通用回收站权限。
     * 节点名 = `{菜单 slug}:restore` / `{菜单 slug}:force_delete`（见 `permNodes()`），
     * 由 `PermScanner` 按这张表生成按钮节点。
     *
     * `category` 是字典分类 / 附件分类共用的同一张表（按 `module` 列区分），两个页面都得能用，
     * 所以给了两个归属、命中任一即可 —— 请求里只有 `type`，看不出是哪个页面发起的。
     */
    private const PERM_MENUS = [
        'user'      => ['cccms:user'],
        'role'      => ['cccms:role'],
        'dept'      => ['cccms:dept'],
        'post'      => ['cccms:post'],
        'dict_type' => ['cccms:dict'],
        'dict_data' => ['cccms:dict'],
        'category'  => ['cccms:file', 'cccms:dict'],
        'crontab'   => ['cccms:crontab'],
        'data_rule' => ['cccms:data_rule'],
        'file'      => ['cccms:file'],
        'menu'      => ['cccms:menu'],
        'notice'    => ['cccms:notice'],
    ];

    /**
     * 业务插件声明的回收站类型缓存（plugin/{插件}/db/recycle.php）
     *
     * @var array<string, array{table: string, label: string, name: string, sub: string, full: bool, perm: string}>|null
     */
    private static ?array $pluginTypes = null;

    /**
     * 业务插件声明的回收站类型。
     *
     * 与 `db/menu.php` 同一约定：插件在 `db/recycle.php` 里声明
     * `['ks_subject' => ['table' => 'ks_subject', 'label' => '主体', 'name' => 'name', 'sub' => 'credit_code']]`。
     *
     * 这类表的表名是**完整表名**（如 `ks_*`，不走全局 `sys_` 前缀），
     * 因此取查询构造器时走 `Db::table()` 而非 `Db::name()`。
     *
     * @return array<string,array{table:string,label:string,name:string,sub:string,full:bool}>
     */
    private static function pluginTypes(): array
    {
        if (self::$pluginTypes !== null) {
            return self::$pluginTypes;
        }

        $types = [];
        foreach (glob(base_path() . '/plugin/*/db/recycle.php') ?: [] as $file) {
            $declared = (array)(include $file);
            foreach ($declared as $type => $meta) {
                if (!is_array($meta) || empty($meta['table'])) {
                    continue;
                }
                $types[(string)$type] = [
                    'table' => (string)$meta['table'],
                    'label' => (string)($meta['label'] ?? $type),
                    'name'  => (string)($meta['name'] ?? 'name'),
                    'sub'   => (string)($meta['sub'] ?? ''),
                    'full'  => true,
                    // 归属菜单（`{插件}:{模块}`）：插件类型没有默认值，必须显式声明，
                    // 否则「这个按钮归谁」无从判断 —— 见 permNodes() 的 fail-closed
                    'perm'  => (string)($meta['perm'] ?? ''),
                ];
            }
        }

        return self::$pluginTypes = $types;
    }

    /**
     * 按类型取查询构造器：内置表走前缀（Db::name），插件表走完整表名（Db::table）
     *
     * @param array<string, mixed> $meta
     */
    private static function query(array $meta): BaseQuery
    {
        return self::rawQuery($meta);
    }

    /** @param array<string, mixed> $meta */
    private static function rawQuery(array $meta): BaseQuery
    {
        return !empty($meta['full']) ? Db::table($meta['table']) : Db::name($meta['table']);
    }

    /** @param array<int, int> $ids */
    public static function restore(string $type, array $ids): int
    {
        $meta = self::meta($type);
        $ids  = self::ids($ids);
        $ids  = self::visibleIds($type, $ids);
        if ($ids === []) {
            return 0;
        }

        self::assertRestorable($type, $meta, $ids);
        self::assertNoDuplicateValues($type, $meta, $ids);

        $affected = SoftDelete::restore(self::query($meta), $ids);

        // 恢复的可能是角色 / 菜单 / 用户：权限集合要立即重算
        PermissionCache::bump();
        // 恢复的可能是字典类型 / 字典数据：字典缓存要立即失效
        if ($type === 'dict_type' || $type === 'dict_data') {
            DictCache::bump();
        }

        return $affected;
    }

    /**
     * 字典数据恢复前的「值重复」校验。
     *
     * 场景：值 `1` 先进回收站，随后有人新建了同类型同值的 `1`；
     * 此时恢复旧行会出现两条 `type_id + value` 相同的记录 —— 下拉框同值多项、回显不确定。
     * 库上没有 `(type_id, value)` 唯一索引（软删 + 唯一键会让「删了再建」失败），
     * 因此把校验放在恢复入口。
     *
     * @param array<int, int> $ids
     * @param array<string, mixed> $meta
     */
    private static function assertNoDuplicateValues(string $type, array $meta, array $ids): void
    {
        if ($type !== 'dict_data') {
            return;
        }

        $rows = SoftDelete::onlyTrashed(self::query($meta))
            ->whereIn('id', $ids)
            ->field('id,type_id,value')
            ->select()
            ->toArray();

        // 待检查的 (type_id, value) 组合：逐行 find() 会变成 N 次往返，
        // 这里先做一次「超集查询」（两个 IN 的笛卡尔超集），再按组合精确命中。
        $pairs = [];
        foreach ($rows as $row) {
            $value = (string)($row['value'] ?? '');
            if ($value === '') {
                continue;
            }
            $pairs[(int)($row['type_id'] ?? 0) . "\0" . $value] = [(int)($row['type_id'] ?? 0), $value];
        }

        if ($pairs === []) {
            return;
        }

        $alive = SoftDelete::apply(self::query($meta))
            ->whereIn('type_id', array_values(array_unique(array_column($pairs, 0))))
            ->whereIn('value', array_values(array_unique(array_column($pairs, 1))))
            ->field('type_id,value')
            ->select()
            ->toArray();

        $taken = [];
        foreach ($alive as $row) {
            $taken[(int)$row['type_id'] . "\0" . (string)$row['value']] = true;
        }

        foreach ($pairs as $key => [$typeId, $value]) {
            if (isset($taken[$key])) {
                throw new ApiException(I18n::t('dict.data_value_exists', ['value' => $value]), ErrorCode::PARAM_INVALID);
            }
        }
    }

    /**
     * 彻底删除（附件连同物理文件一起删）
     *
     * @param array<int, int> $ids
     */
    public static function forceDelete(string $type, array $ids): int
    {
        $meta = self::meta($type);
        $ids  = self::ids($ids);
        $ids  = self::visibleIds($type, $ids);
        if ($ids === []) {
            return 0;
        }

        // 软删阶段刻意保留物理文件，只有「彻底删除」才真正删除。
        // withTrashed()：要读的正是回收站里的行，模型默认会排除它们。
        // 附件有三个对象要删：源文件 `path` + 视频封面 `cover_path` + 图片缩略图 `thumb_path`
        // （派生对象，不删就成了永久孤儿 —— 库里已经没有记录能指向它，运维也无从知道它属于谁）
        $objects = [];
        if ($type === 'file') {
            foreach (File::withTrashed()->whereIn('id', $ids)->field('path,cover_path,thumb_path')->select()->toArray() as $row) {
                foreach (['path', 'cover_path', 'thumb_path'] as $column) {
                    $object = (string)($row[$column] ?? '');
                    if ($object !== '') {
                        // 以路径为键去重：异常数据里两列相同的话不能删两次
                        $objects[$object] = true;
                    }
                }
            }
        }
        $paths = array_keys($objects);

        // 「先删关联数据、再删主表」必须原子：中途失败会留下指向不存在主键的孤儿授权/已读记录。
        // 物理文件不参与事务（无法回滚），放到提交之后再删，避免「库回滚了、文件却没了」。
        $affected = Db::transaction(static function () use ($type, $ids, $meta): int {
            if ($type === 'menu') {
                // 软删阶段刻意保留 role_node 授权（便于恢复）；彻底删除时一并清掉，避免残留孤儿授权。
                // 一次 whereIn 删除：逐条 DELETE 在节点多时会产生上百次往返
                $nodes = array_values(array_filter(
                    array_map('strval', Menu::onlyTrashed()->whereIn('id', $ids)->column('node')),
                    static fn (string $node): bool => $node !== ''
                ));
                if ($nodes !== []) {
                    RoleNode::whereIn('node', $nodes)->delete();
                }
            }

            if ($type === 'notice') {
                // 彻底删除公告时一并清理定向投放目标与已读记录，避免残留孤儿
                Db::name('notice_target')->whereIn('notice_id', $ids)->delete();
                Db::name('notice_read')->whereIn('notice_id', $ids)->delete();
            }

            if ($type === 'file') {
                // 附件彻底删除时清掉业务挂载关系（软删阶段刻意保留，恢复后关联原样回来）；
                // 不清就会留下指向不存在 file_id 的关联行，业务页拿到的附件永远是空白。
                FileRelation::withoutGlobalScope()->whereIn('file_id', $ids)->delete();
            }

            if ($type === 'user') {
                // 软删阶段刻意保留三张关联表（恢复后角色/部门/岗位原样回来）；
                // 彻底删除时必须一起清掉，否则留下一堆指向不存在主键的授权行 ——
                // 下次同 id 被复用时（自增回绕 / 迁移导入）会凭空继承别人的权限。
                Db::name('user_role')->whereIn('user_id', $ids)->delete();
                Db::name('user_dept')->whereIn('user_id', $ids)->delete();
                Db::name('user_post')->whereIn('user_id', $ids)->delete();
            }

            return SoftDelete::force(self::query($meta), $ids);
        });

        // 提交后再删盘。云存储删除可能抛异常，但此时库里已经删干净了，
        // 不能因为清理文件失败就把「删除成功」变成 500；残留文件记日志由运维清理。
        foreach ($paths as $path) {
            if ($path === '') {
                continue;
            }
            try {
                FileStorage::delete($path);
            } catch (Throwable $e) {
                Log::warning('[cccms.recycle] 物理文件删除失败：' . $path . '：' . $e->getMessage());
            }
        }

        // 彻底删除可能清掉了 role_node 授权，或让「回收站里的同名角色」不再占用标识
        PermissionCache::bump();
        if ($type === 'dict_type' || $type === 'dict_data') {
            DictCache::bump();
        }

        return $affected;
    }

    /**
     * 恢复前的约束检查
     *
     * @param array<int, int> $ids
     * @param array<string, mixed> $meta
     */
    private static function assertRestorable(string $type, array $meta, array $ids): void
    {
        // ① 唯一值是否被新数据占用
        $unique = self::UNIQUE_COLUMN[$type] ?? null;
        if ($unique !== null) {
            $values = array_values(array_unique(array_filter(
                array_map('strval', SoftDelete::onlyTrashed(self::query($meta))->whereIn('id', $ids)->column($unique)),
                static fn (string $value): bool => $value !== ''
            )));

            if ($values !== []) {
                // 必须是「活着的行」里查重：待恢复的这行本身也在库里，
                // 不过滤已删数据的话会把自己算成「已被占用」，恢复永远失败。
                //
                // 一次查完：逐值 count() 是 N 次往返，批量恢复时最贵的就是这一串
                $taken = array_values(array_unique(array_map('strval', SoftDelete::apply(
                    self::rawQuery($meta)
                )->whereIn($unique, $values)->column($unique))));

                if ($taken !== []) {
                    throw new ApiException(
                        I18n::t('recycle.value_taken', ['value' => $taken[0]]),
                        ErrorCode::PARAM_INVALID
                    );
                }
            }
        }

        // ② 上级还在回收站时不允许恢复
        $parent = self::PARENTS[$type] ?? null;
        if ($parent !== null) {
            $parentIds = array_values(array_filter(array_map(
                'intval',
                SoftDelete::onlyTrashed(self::query($meta))->whereIn('id', $ids)->column($parent['column'])
            )));
            if ($parentIds !== []) {
                $trashed = SoftDelete::onlyTrashed(Db::name((string)$parent['table']))->whereIn('id', $parentIds)->count();
                if ($trashed > 0) {
                    throw new ApiException(I18n::t('recycle.parent_trashed'), ErrorCode::PARAM_INVALID);
                }
            }
        }
    }

    /** @return array{table:string,label:string,name:string,sub:string,full:bool} */
    private static function meta(string $type): array
    {
        if (isset(self::TYPES[$type])) {
            return self::TYPES[$type] + ['full' => false];
        }

        $plugin = self::pluginTypes();
        if (isset($plugin[$type])) {
            return $plugin[$type];
        }

        throw new ApiException(I18n::t('recycle.unknown_type', ['type' => $type]), ErrorCode::PARAM_INVALID);
    }

    /**
     * 某类型「恢复 / 彻底删除」的权限节点（命中任一即可）。
     *
     * @param  string $action restore | force_delete
     * @return array<int,string>
     */
    public static function permNodes(string $type, string $action): array
    {
        $menus = self::permMenusOf($type);
        if ($menus === []) {
            // fail-closed：登记了回收站类型却没声明归属菜单，等于没人能授权，
            // 与其静默 403 让人以为「权限丢了」，不如把配置错误暴露出来
            throw new ApiException("回收站类型 '{$type}' 未声明权限归属菜单（内置类型见 PERM_MENUS，插件见 db/recycle.php 的 perm）", ErrorCode::INTERNAL_ERROR);
        }

        return array_map(static fn (string $menu): string => $menu . ':' . $action, $menus);
    }

    /**
     * 需要各自的「恢复 / 彻底删除」按钮的菜单（去重）。
     *
     * `PermScanner` 用它生成按钮节点：一棵菜单下只放一对按钮，
     * 所以 `dict_type` / `dict_data` 这类同属一张菜单的类型会自动合并。
     *
     * @return array<int,string>
     */
    public static function permMenus(): array
    {
        $menus = [];
        $types = array_merge(array_keys(self::TYPES), array_keys(self::pluginTypes()));
        foreach ($types as $type) {
            foreach (self::permMenusOf($type) as $menu) {
                $menus[$menu] = true;
            }
        }

        return array_keys($menus);
    }

    /** @return array<int,string> 该类型的归属菜单（插件类型取 db/recycle.php 的 perm） */
    private static function permMenusOf(string $type): array
    {
        $meta = self::meta($type);
        if (($meta['perm'] ?? '') !== '') {
            return [(string)$meta['perm']];
        }

        return self::PERM_MENUS[$type] ?? [];
    }

    /**
     * 收敛到「当前用户数据范围内可见」的已删 id（参与数据权限的类型）。
     *
     * 模型 `onlyTrashed()` 会带上租户 + 数据档位两个全局作用域，再叠加传入的 id 集合，
     * 因此返回的就是「当前用户既有回收站权限、又落在自己数据范围内」的已删行。
     * 未登记的 id 被静默丢弃 —— 与各模块批量删除的「范围外跳过」同口径。
     *
     * @param  int[] $ids
     * @return int[]
     */
    private static function visibleIds(string $type, array $ids): array
    {
        $model = self::SCOPED_MODEL[$type] ?? null;
        if ($model === null) {
            return $ids;
        }

        return array_map('intval', $model::onlyTrashed()->whereIn('id', $ids)->column('id'));
    }

    /**
     * @param array<int, int> $ids
     *
     * @return int[]
     */
    private static function ids(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn ($id) => $id > 0)));
        if ($ids === []) {
            throw new ApiException(I18n::t('common.select_required'), ErrorCode::PARAM_INVALID);
        }

        // 批量上限在**唯一的入参收敛点**上做：恢复与彻底删除都从这里过，
        // 免得两条路径各写一遍、以后新增路径又漏掉
        if (count($ids) > FileLogic::MAX_BATCH) {
            throw new ApiException(
                I18n::t('common.batch_limit', ['max' => FileLogic::MAX_BATCH]),
                ErrorCode::PARAM_INVALID
            );
        }

        return $ids;
    }
}
