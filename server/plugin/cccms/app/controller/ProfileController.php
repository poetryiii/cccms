<?php

declare(strict_types=1);

namespace plugin\cccms\app\controller;

use plugin\cccms\app\logic\ProfileLogic;
use plugin\cccms\app\logic\TotpLogic;
use plugin\cccms\basic\BaseController;
use plugin\cccms\support\attribute\NoAuth;
use plugin\cccms\support\attribute\Restrict;
use plugin\cccms\support\I18n;
use plugin\cccms\support\Rest;
use Webman\Http\Request;
use Webman\Http\Response;

/**
 * 个人中心。
 *
 * 用 `#[NoAuth]`（登录即可，不产生按钮节点）：每个登录用户都应该能看/改自己的资料，
 * 不挂在任何权限点上；页面本身是前端静态路由，因此也不会出现在左侧菜单里。
 *
 * REST 约定：「当前登录用户」是**单例资源**，路径里没有 id。
 *   `GET /profile`           读我的资料
 *   `PATCH /profile`         改我的资料（只提交表单里那几个字段，不是整体替换）
 *   `GET /profile/sessions`  我的登录设备
 *   `DELETE /profile/sessions/{jti}`  注销某台设备 = 删掉那条会话
 * 单例资源的好处是能把"改我自己"和"改某个 id 的用户"区分开，不会退化成 RPC 动词路径。
 *
 * 例外是改密码：走 `POST /profile/actions/change-password`。`password` 在门禁的
 * 动词表里（`POST /auth/actions/reset-password` 也是同一收口方式），而本控制器的
 * totp 三个动作已经是 `actions/{verb}` 形状，为一条路径另开豁免不划算。
 */
class ProfileController extends BaseController
{
    #[NoAuth]
    public function index(Request $request): Response
    {
        return $this->ok(ProfileLogic::read($request->user));
    }

    #[NoAuth(title: '修改个人资料')]
    #[Restrict(methods: ['PATCH'], fields: ['nickname', 'avatar', 'email', 'phone'])]
    public function update(Request $request): Response
    {
        ProfileLogic::update($request->user, $request->post());

        return $this->ok(null, I18n::t('common.saved'));
    }

    #[NoAuth(title: '修改密码')]
    #[Restrict(methods: ['POST'], fields: ['old_password', 'new_password'])]
    public function password(Request $request): Response
    {
        ProfileLogic::changePassword(
            $request->user,
            (string)$request->post('old_password', ''),
            (string)$request->post('new_password', ''),
            (string)($request->jti ?? '')
        );

        return $this->ok(null, I18n::t('common.password_changed'));
    }

    /** 我的登录设备（仅本人会话） */
    #[NoAuth]
    public function sessions(Request $request): Response
    {
        return $this->ok(ProfileLogic::sessions($request->user, (string)($request->jti ?? '')));
    }

    #[NoAuth(title: '注销登录设备')]
    #[Restrict(methods: ['DELETE'], fields: ['jti'])]
    public function revokeSession(Request $request): Response
    {
        ProfileLogic::revokeSession(
            $request->user,
            // 会话标识在路径里（`DELETE /profile/sessions/{jti}`）
            (string)Rest::pathParam($request, 'jti'),
            (string)($request->jti ?? '')
        );

        return $this->ok(null, I18n::t('common.device_offline'));
    }

    /** 双因子状态（是否开启 / 当前环境是否支持绑定） */
    #[NoAuth]
    public function totp(Request $request): Response
    {
        return $this->ok(TotpLogic::status($request->user));
    }

    /** 生成密钥（未启用，登录不受影响） */
    #[NoAuth(title: '生成双因子密钥')]
    #[Restrict(methods: ['POST'], fields: [])]
    public function totpSetup(Request $request): Response
    {
        return $this->ok(TotpLogic::setup($request->user), I18n::t('totp.setup_done'));
    }

    #[NoAuth(title: '开启双因子')]
    #[Restrict(methods: ['POST'], fields: ['code'])]
    public function totpEnable(Request $request): Response
    {
        TotpLogic::enable($request->user, (string)$request->post('code', ''));

        return $this->ok(null, I18n::t('totp.enabled'));
    }

    #[NoAuth(title: '关闭双因子')]
    #[Restrict(methods: ['POST'], fields: ['password', 'code'])]
    public function totpDisable(Request $request): Response
    {
        TotpLogic::disable(
            $request->user,
            (string)$request->post('password', ''),
            (string)$request->post('code', '')
        );

        return $this->ok(null, I18n::t('totp.disabled'));
    }
}
