<?php

declare(strict_types=1);

namespace plugin\cccms\app\controller;

use plugin\cccms\app\logic\ApiKeyLogic;
use plugin\cccms\basic\BaseController;
use plugin\cccms\support\attribute\NoAuth;
use plugin\cccms\support\attribute\Restrict;
use plugin\cccms\support\I18n;
use plugin\cccms\support\Rest;
use Webman\Http\Request;
use Webman\Http\Response;

/**
 * 我的 API Key（个人中心，登录即可访问）。
 *
 * 用 `#[NoAuth]` 的理由：key 的权限上限就是创建者自己的权限，
 * 把它挂到某个管理节点上只会造成「有权限的人能给自己发、没权限的人不能给系统对接」
 * 的错位。真正的护栏在 `ApiKey::issue()`（scopes ⊆ 账号权限）与口令二次确认。
 */
class ApiKeyController extends BaseController
{
    #[NoAuth]
    public function index(Request $request): Response
    {
        return $this->ok(ApiKeyLogic::paginate($request->user, $request->get()));
    }

    #[NoAuth(title: '创建 API Key')]
    #[Restrict(methods: ['POST'], fields: ['name', 'scopes', 'expire_at', 'password'])]
    public function save(Request $request): Response
    {
        $scopes = $request->post('scopes', []);
        if (is_string($scopes)) {
            $decoded = json_decode($scopes, true);
            $scopes  = is_array($decoded) ? $decoded : explode(',', $scopes);
        }

        return $this->ok(
            ApiKeyLogic::create(
                $request->user,
                (string)$request->post('name', ''),
                is_array($scopes) ? $scopes : [],
                $request->post('expire_at') !== null ? (string)$request->post('expire_at') : null,
                (string)$request->post('password', '')
            ),
            I18n::t('apikey.created')
        );
    }

    #[NoAuth(title: '删除 API Key')]
    #[Restrict(methods: ['DELETE'], fields: [])]
    public function delete(Request $request): Response
    {
        ApiKeyLogic::revoke($request->user, Rest::id($request));

        return $this->ok(null, I18n::t('common.deleted'));
    }

    #[NoAuth(title: '启停 API Key')]
    #[Restrict(methods: ['POST'], fields: ['id', 'status'])]
    public function toggle(Request $request): Response
    {
        ApiKeyLogic::toggle(
            $request->user,
            (int)$request->post('id', 0),
            (int)$request->post('status', 1)
        );

        return $this->ok(null, I18n::t('common.updated'));
    }
}
