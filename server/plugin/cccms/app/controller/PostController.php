<?php

declare(strict_types=1);

namespace plugin\cccms\app\controller;

use plugin\cccms\app\logic\PostLogic;
use plugin\cccms\basic\BaseController;
use plugin\cccms\support\attribute\Permission;
use plugin\cccms\support\attribute\Restrict;
use plugin\cccms\support\I18n;
use plugin\cccms\support\input\PostSaveInput;
use plugin\cccms\support\Rest;
use Webman\Http\Request;
use Webman\Http\Response;

class PostController extends BaseController
{
    /** 可写列（与 PostLogic::FIELDS 同一份口径） */
    private const WRITABLE = ['code', 'name', 'sort', 'status'];

    /** 更新用：可写列 + 行标识 id（更新入口的 id 也在请求体里） */
    private const WRITABLE_UPDATE = ['code', 'name', 'sort', 'status', 'id'];

    #[Permission(slug: 'cccms:post:index', title: '岗位列表')]
    public function index(Request $request): Response
    {
        return $this->ok(PostLogic::paginate($request->get()));
    }

    #[Permission(slug: 'cccms:post:save', title: '新增岗位')]
    #[Restrict(methods: ['POST'], fields: self::WRITABLE)]
    public function save(Request $request): Response
    {
        $input = PostSaveInput::fromRequest($request);

        return $this->ok(['id' => PostLogic::create($input->toArray())], I18n::t('common.created'));
    }

    #[Permission(slug: 'cccms:post:update', title: '更新岗位')]
    #[Restrict(methods: ['PUT', 'PATCH'], fields: self::WRITABLE_UPDATE)]
    public function update(Request $request): Response
    {
        PostLogic::update(Rest::id($request), $request->post());
        return $this->ok(null, I18n::t('common.updated'));
    }

    #[Permission(slug: 'cccms:post:delete', title: '删除岗位')]
    #[Restrict(methods: ['DELETE'], fields: ['id'])]
    public function delete(Request $request): Response
    {
        PostLogic::delete(Rest::id($request));
        return $this->ok(null, I18n::t('common.deleted'));
    }

    // ---- 批量操作（越权行 / 下挂用户的岗位自动跳过并回报） ----

    #[Permission(slug: 'cccms:post:batch_status', title: '批量启停岗位')]
    #[Restrict(methods: ['POST'], fields: ['ids', 'status'])]
    public function batchStatus(Request $request): Response
    {
        $result = PostLogic::batchStatus((array)$request->post('ids', []), (int)$request->post('status', 1));

        return $this->ok($result, I18n::t('common.updated_count', ['count' => $result['affected']]));
    }

    #[Permission(slug: 'cccms:post:batch_delete', title: '批量删除岗位')]
    #[Restrict(methods: ['POST'], fields: ['ids'])]
    public function batchDelete(Request $request): Response
    {
        $result = PostLogic::batchDelete((array)$request->post('ids', []));

        return $this->ok($result, I18n::t('common.deleted_count', ['count' => $result['affected']]));
    }
}
