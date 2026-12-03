<?php

declare(strict_types=1);

namespace plugin\cccms\app\controller;

use plugin\cccms\app\logic\DataRuleLogic;
use plugin\cccms\basic\BaseController;
use plugin\cccms\support\attribute\Permission;
use plugin\cccms\support\attribute\Restrict;
use plugin\cccms\support\I18n;
use plugin\cccms\support\Rest;
use Webman\Http\Request;
use Webman\Http\Response;

class DataRuleController extends BaseController
{
    /** 可写列（与 DataRuleLogic::FIELDS 同一份口径） */
    private const WRITABLE = [
        'name', 'user_id', 'post_id', 'dept_ids', 'role_id', 'bind_mode',
        'table_name', 'field', 'action', 'operator', 'value', 'value_type', 'remark',
    ];

    /** 更新用：可写列 + 行标识 id（更新入口的 id 也在请求体里） */
    private const WRITABLE_UPDATE = [
        'name', 'user_id', 'post_id', 'dept_ids', 'role_id', 'bind_mode',
        'table_name', 'field', 'action', 'operator', 'value', 'value_type', 'remark', 'id',
    ];

    #[Permission(slug: 'cccms:data_rule:index', title: '数据权限列表')]
    public function index(Request $request): Response
    {
        return $this->ok(DataRuleLogic::paginate($request->get()));
    }

    #[Permission(slug: 'cccms:data_rule:options', title: '数据权限候选项')]
    public function options(): Response
    {
        return $this->ok(DataRuleLogic::options());
    }

    #[Permission(slug: 'cccms:data_rule:users', title: '数据权限-用户搜索')]
    public function users(Request $request): Response
    {
        $ids = $request->get('ids', []);
        $ids = is_array($ids) ? $ids : explode(',', (string)$ids);

        return $this->ok(DataRuleLogic::searchUsers((string)$request->get('keyword', ''), $ids));
    }

    #[Permission(slug: 'cccms:data_rule:save', title: '新增数据权限')]
    #[Restrict(methods: ['POST'], fields: self::WRITABLE)]
    public function save(Request $request): Response
    {
        return $this->ok(['id' => DataRuleLogic::create($request->post())], I18n::t('common.created'));
    }

    #[Permission(slug: 'cccms:data_rule:update', title: '更新数据权限')]
    #[Restrict(methods: ['PUT', 'PATCH'], fields: self::WRITABLE_UPDATE)]
    public function update(Request $request): Response
    {
        DataRuleLogic::update(Rest::id($request), $request->post());
        return $this->ok(null, I18n::t('common.updated'));
    }

    #[Permission(slug: 'cccms:data_rule:delete', title: '删除数据权限')]
    #[Restrict(methods: ['DELETE'], fields: ['id'])]
    public function delete(Request $request): Response
    {
        DataRuleLogic::delete(Rest::id($request));
        return $this->ok(null, I18n::t('common.deleted'));
    }
}
