<?php

declare(strict_types=1);

namespace plugin\cccms\app\controller;

use plugin\cccms\app\logic\MenuLogic;
use plugin\cccms\basic\BaseController;
use plugin\cccms\support\attribute\NoAuth;
use plugin\cccms\support\attribute\Permission;
use plugin\cccms\support\attribute\Restrict;
use plugin\cccms\support\I18n;
use plugin\cccms\support\MenuSyncer;
use plugin\cccms\support\Rest;
use Webman\Http\Request;
use Webman\Http\Response;

class MenuController extends BaseController
{
    /** 可写列（与 MenuLogic::FIELDS 同一份口径） */
    private const WRITABLE = [
        'parent_id', 'type', 'title', 'path', 'component', 'icon', 'sort',
        'node', 'status', 'keep_alive', 'remark',
    ];

    /** 更新用：可写列 + 行标识 id（更新入口的 id 也在请求体里） */
    private const WRITABLE_UPDATE = [
        'parent_id', 'type', 'title', 'path', 'component', 'icon', 'sort',
        'node', 'status', 'keep_alive', 'remark', 'id',
    ];

    #[Permission(slug: 'cccms:menu:tree', title: '菜单树')]
    public function tree(Request $request): Response
    {
        // trashed=1 → 回收站视图（平铺已删节点）；角色授权树走的是不带参的普通调用
        return $this->ok(MenuLogic::tree((bool)$request->get('trashed', false)));
    }

    /** 当前登录用户的菜单树（前端动态路由），登录即可。 */
    #[NoAuth]
    public function userTree(Request $request): Response
    {
        return $this->ok(MenuLogic::userTree($request->user));
    }

    #[Permission(slug: 'cccms:menu:save', title: '新增菜单')]
    #[Restrict(methods: ['POST'], fields: self::WRITABLE)]
    public function save(Request $request): Response
    {
        return $this->ok(['id' => MenuLogic::create($request->post())], I18n::t('common.created'));
    }

    #[Permission(slug: 'cccms:menu:update', title: '更新菜单')]
    #[Restrict(methods: ['PUT', 'PATCH'], fields: self::WRITABLE_UPDATE)]
    public function update(Request $request): Response
    {
        MenuLogic::update(Rest::id($request), $request->post());
        return $this->ok(null, I18n::t('common.updated'));
    }

    #[Permission(slug: 'cccms:menu:delete', title: '删除菜单')]
    #[Restrict(methods: ['DELETE'], fields: ['id'])]
    public function delete(Request $request): Response
    {
        MenuLogic::delete(Rest::id($request));
        return $this->ok(null, I18n::t('common.deleted'));
    }

    /**
     * 声明漂移（序号 9）：`db/menu.php` 与库里的菜单 / 按钮节点是否一致。
     *
     * 跑 `cccms:refresh --scope=menu` 之前先看这个接口：`missing` 是「声明了库里没有」，
     * `mismatch` 是「结构被界面改过、下次同步会被覆盖」，`buttons_missing` 是
     * 「注解加了但还没同步」—— 后者的表现是按钮不显示、接口却已开始校验。
     */
    #[Permission(slug: 'cccms:menu:drift', title: '菜单声明漂移检查')]
    public function drift(Request $request): Response
    {
        return $this->ok(MenuSyncer::drift());
    }
}
