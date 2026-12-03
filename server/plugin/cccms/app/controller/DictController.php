<?php

declare(strict_types=1);

namespace plugin\cccms\app\controller;

use plugin\cccms\app\controller\concern\CategoryCrud;
use plugin\cccms\app\logic\DictLogic;
use plugin\cccms\basic\BaseController;
use plugin\cccms\support\attribute\Permission;
use plugin\cccms\support\attribute\Restrict;
use plugin\cccms\support\I18n;
use plugin\cccms\support\input\DictTypeSaveInput;
use plugin\cccms\support\input\DictTypeUpdateInput;
use plugin\cccms\support\Rest;
use Webman\Http\Request;
use Webman\Http\Response;

/**
 * 字典管理（REST 语义，规则见 server/README.md 的「接口约定」）。
 *
 * 字典类型：集合 `/dict`、条目 `/dict/{id}`、动作 `/dict/actions/{verb}`；
 * 字典数据与分类是它的子资源：`/dict/data/{id}`、`/dict/category/{id}`。
 * 行标识统一走 `Rest::id()`（路径优先、请求体兜底），删/改不再从 body 里取 id。
 */
class DictController extends BaseController
{
    use CategoryCrud;

    /** 字典类型的可写列（与 DictLogic::TYPE_FIELDS 同一份口径） */
    private const TYPE_WRITABLE = ['category_id', 'name', 'type', 'status', 'remark'];

    /** 字典类型更新用：可写列 + 行标识 id */
    private const TYPE_WRITABLE_UPDATE = ['category_id', 'name', 'type', 'status', 'remark', 'id'];

    /** 字典数据的可写列（与 DictLogic::DATA_FIELDS 同一份口径） */
    private const DATA_WRITABLE = ['type_id', 'label', 'value', 'sort', 'status', 'remark'];

    /** 字典数据更新用：可写列 + 行标识 id（更新入口的 id 也在请求体里） */
    private const DATA_WRITABLE_UPDATE = ['type_id', 'label', 'value', 'sort', 'status', 'remark', 'id'];

    /** 分类的可写列（与 CategoryLogic::FIELDS 同一份口径） */
    private const CATEGORY_WRITABLE = ['parent_id', 'name', 'sort', 'status', 'remark'];

    /** 分类更新用：可写列 + 行标识 id */
    private const CATEGORY_WRITABLE_UPDATE = ['parent_id', 'name', 'sort', 'status', 'remark', 'id'];

    #[Permission(slug: 'cccms:dict:index', title: '字典类型列表')]
    public function index(Request $request): Response
    {
        return $this->ok(DictLogic::typePaginate($request->get()));
    }

    #[Permission(slug: 'cccms:dict:save', title: '新增字典类型')]
    #[Restrict(methods: ['POST'], fields: self::TYPE_WRITABLE)]
    public function save(Request $request): Response
    {
        $input = DictTypeSaveInput::fromRequest($request);

        return $this->ok(['id' => DictLogic::typeCreate($input->toArray())], I18n::t('common.created'));
    }

    #[Permission(slug: 'cccms:dict:update', title: '更新字典类型')]
    #[Restrict(methods: ['PUT', 'PATCH'], fields: self::TYPE_WRITABLE_UPDATE)]
    public function update(Request $request): Response
    {
        $input = DictTypeUpdateInput::fromRequest($request);
        DictLogic::typeUpdate($input->id, $input->toArray());

        return $this->ok(null, I18n::t('common.updated'));
    }

    #[Permission(slug: 'cccms:dict:delete', title: '删除字典类型')]
    #[Restrict(methods: ['DELETE'], fields: ['id'])]
    public function delete(Request $request): Response
    {
        DictLogic::typeDelete(Rest::id($request));
        return $this->ok(null, I18n::t('common.deleted'));
    }

    #[Permission(slug: 'cccms:dict:data', title: '字典数据列表')]
    public function data(Request $request): Response
    {
        // trashed=1 → 回收站视图（只看该类型下已删的数据）
        return $this->ok(DictLogic::dataList(
            (int)$request->input('type_id', 0),
            (bool)$request->input('trashed', false)
        ));
    }

    #[Permission(slug: 'cccms:dict:save_data', title: '新增字典数据')]
    #[Restrict(methods: ['POST'], fields: self::DATA_WRITABLE)]
    public function saveData(Request $request): Response
    {
        return $this->ok(['id' => DictLogic::dataCreate($request->post())], I18n::t('common.created'));
    }

    #[Permission(slug: 'cccms:dict:update_data', title: '更新字典数据')]
    #[Restrict(methods: ['PUT', 'PATCH'], fields: self::DATA_WRITABLE_UPDATE)]
    public function updateData(Request $request): Response
    {
        DictLogic::dataUpdate(Rest::id($request), $request->post());
        return $this->ok(null, I18n::t('common.updated'));
    }

    #[Permission(slug: 'cccms:dict:delete_data', title: '删除字典数据')]
    #[Restrict(methods: ['DELETE'], fields: ['id'])]
    public function deleteData(Request $request): Response
    {
        DictLogic::dataDelete(Rest::id($request));
        return $this->ok(null, I18n::t('common.deleted'));
    }

    // ---- 批量操作（不可见 / 已删除的 id 自动跳过并回报） ----

    #[Permission(slug: 'cccms:dict:batch_status', title: '批量启停字典类型')]
    #[Restrict(methods: ['POST'], fields: ['ids', 'status'])]
    public function batchStatus(Request $request): Response
    {
        $result = DictLogic::typeBatchStatus((array)$request->post('ids', []), (int)$request->post('status', 1));

        return $this->ok($result, I18n::t('common.updated_count', ['count' => $result['affected']]));
    }

    #[Permission(slug: 'cccms:dict:batch_delete', title: '批量删除字典类型')]
    #[Restrict(methods: ['POST'], fields: ['ids'])]
    public function batchDelete(Request $request): Response
    {
        $result = DictLogic::typeBatchDelete((array)$request->post('ids', []));

        return $this->ok($result, I18n::t('common.deleted_count', ['count' => $result['affected']]));
    }

    #[Permission(slug: 'cccms:dict:batch_status_data', title: '批量启停字典数据')]
    #[Restrict(methods: ['POST'], fields: ['ids', 'status'])]
    public function batchStatusData(Request $request): Response
    {
        $result = DictLogic::dataBatchStatus((array)$request->post('ids', []), (int)$request->post('status', 1));

        return $this->ok($result, I18n::t('common.updated_count', ['count' => $result['affected']]));
    }

    #[Permission(slug: 'cccms:dict:batch_delete_data', title: '批量删除字典数据')]
    #[Restrict(methods: ['POST'], fields: ['ids'])]
    public function batchDeleteData(Request $request): Response
    {
        $result = DictLogic::dataBatchDelete((array)$request->post('ids', []));

        return $this->ok($result, I18n::t('common.deleted_count', ['count' => $result['affected']]));
    }

    // ---- 字典分类 ----
    // 与附件分类共用 sys_category 表与 CategoryLogic，但 slug 按模块拆开，
    // 这样「只有附件权限」的角色不会因为分类权限挂错菜单而被牵连。
    // 方法体在 CategoryCrud trait 里（与附件分类逐行同构），这里只保留权限注解。

    protected function categoryModule(): string
    {
        return 'dict';
    }

    #[Permission(slug: 'cccms:dict:category', title: '字典分类列表')]
    public function category(Request $request): Response
    {
        return $this->categoryTree($request);
    }

    #[Permission(slug: 'cccms:dict:category_save', title: '新增字典分类')]
    #[Restrict(methods: ['POST'], fields: self::CATEGORY_WRITABLE)]
    public function categorySave(Request $request): Response
    {
        return $this->categoryCreate($request);
    }

    #[Permission(slug: 'cccms:dict:category_update', title: '更新字典分类')]
    #[Restrict(methods: ['PUT', 'PATCH'], fields: self::CATEGORY_WRITABLE_UPDATE)]
    public function categoryUpdate(Request $request): Response
    {
        return $this->categoryModify($request);
    }

    #[Permission(slug: 'cccms:dict:category_delete', title: '删除字典分类')]
    #[Restrict(methods: ['DELETE'], fields: ['id'])]
    public function categoryDelete(Request $request): Response
    {
        return $this->categoryRemove($request);
    }
}
