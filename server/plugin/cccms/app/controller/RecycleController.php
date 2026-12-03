<?php

declare(strict_types=1);

namespace plugin\cccms\app\controller;

use plugin\cccms\support\ErrorCode;
use plugin\cccms\app\logic\RecycleLogic;
use plugin\cccms\basic\BaseController;
use plugin\cccms\support\ApiException;
use plugin\cccms\support\attribute\NoAuth;
use plugin\cccms\support\attribute\Restrict;
use plugin\cccms\support\I18n;
use Webman\Http\Request;
use Webman\Http\Response;

/**
 * 回收站（软删除数据的恢复 / 彻底删除）。
 *
 * 只有「写」操作：列表由各模块自己的接口 + `trashed=1` 提供（同一张表换数据源），
 * 所以这里不需要列表接口，也就不用「查看回收站」这个权限点 ——
 * 能看列表的人本来就受各模块 `xxx:index` 控制，能不能动这些数据才由下面两个权限决定。
 *
 * 【权限为什么是 #[NoAuth] + 手写校验】
 * 一个接口服务所有模块（`type` 决定操作哪张表），而权限要**按模块**授权 ——
 * 「用户管理」下有「恢复回收站数据/彻底删除」，「角色管理」下也是各自的一对，
 * 节点名见 `RecycleLogic::permNodes()`。`#[Permission]` 一个方法只能声明**一个**固定
 * slug，表达不了这种「按参数选权限」，所以这里只声明「登录即可」，真正的闸门在
 * `assertAllowed()` 里按 `type` 动态校验（与 TerminalController 的做法一致）。
 */
class RecycleController extends BaseController
{
    #[NoAuth('恢复回收站数据')]
    #[Restrict(methods: ['POST'], fields: ['type', 'ids'])]
    public function restore(Request $request): Response
    {
        $type = (string)$request->post('type', '');
        self::assertAllowed($request, $type, 'restore');

        $count = RecycleLogic::restore($type, (array)$request->post('ids', []));

        return $this->ok(['restored' => $count], I18n::t('common.restored_count', ['count' => $count]));
    }

    #[NoAuth('彻底删除回收站数据')]
    #[Restrict(methods: ['POST'], fields: ['type', 'ids'])]
    public function delete(Request $request): Response
    {
        $type = (string)$request->post('type', '');
        self::assertAllowed($request, $type, 'force_delete');

        $count = RecycleLogic::forceDelete($type, (array)$request->post('ids', []));

        return $this->ok(['deleted' => $count], I18n::t('common.purged_count', ['count' => $count]));
    }

    /**
     * 按 `type` 校验权限：命中该类型归属菜单下的任一节点即可（`category` 有两个归属页）。
     *
     * 未知 `type` 由 `RecycleLogic::permNodes()` 抛 422（与原来「先校验类型」口径一致）。
     */
    private static function assertAllowed(Request $request, string $type, string $action): void
    {
        $nodes = RecycleLogic::permNodes($type, $action);

        $user = $request->user;
        if ($user === null) {
            throw new ApiException(I18n::t('common.unauthorized'), ErrorCode::UNAUTHORIZED);
        }
        if ($user->isSuperAdmin()) {
            return;
        }

        foreach ($nodes as $node) {
            if ($user->hasPermission($node)) {
                return;
            }
        }

        throw new ApiException(I18n::t('common.no_permission', ['slug' => implode(' / ', $nodes)]), ErrorCode::NO_PERMISSION);
    }
}
