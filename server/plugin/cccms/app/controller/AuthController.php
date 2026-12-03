<?php

declare(strict_types=1);

namespace plugin\cccms\app\controller;

use plugin\cccms\app\logic\AuthLogic;
use plugin\cccms\basic\BaseController;
use plugin\cccms\support\attribute\NoAuth;
use plugin\cccms\support\attribute\NoLogin;
use plugin\cccms\support\attribute\Restrict;
use plugin\cccms\support\Captcha;
use plugin\cccms\support\ClientIp;
use plugin\cccms\support\CookieAuth;
use plugin\cccms\support\I18n;
use plugin\cccms\support\PasswordReset;
use plugin\cccms\support\SysConfig;
use plugin\cccms\support\TokenService;
use Throwable;
use Webman\Http\Request;
use Webman\Http\Response;

class AuthController extends BaseController
{
    #[NoLogin]
    public function ping(Request $request): Response
    {
        return $this->ok(['pong' => true, 'time' => date('Y-m-d H:i:s')]);
    }

    // title 是操作名：登录不是权限点（不产生按钮节点），但操作日志要显示「登录」
    #[NoLogin(title: '登录')]
    #[Restrict(methods: ['POST'], fields: ['username', 'password', 'captcha', 'captcha_id', 'totp_code'])]
    public function login(Request $request): Response
    {
        $result = AuthLogic::login(
            (string)$request->post('username', ''),
            (string)$request->post('password', ''),
            (string)$request->post('captcha', ''),
            (string)$request->post('captcha_id', ''),
            // 第二因子：未开启 2FA 的账号传了也无影响
            (string)$request->post('totp_code', ''),
        );

        // 会话令牌走 HttpOnly Cookie：JS 永远读不到，XSS 带不走凭证（见 CookieAuth 类注释）
        return CookieAuth::issue(
            $this->ok($result, I18n::t('auth.login_success')),
            $request,
            (string)$result['token']['token'],
            (int)$result['token']['expires_at']
        );
    }

    /**
     * 图形验证码。
     *
     * 未开启（security.login_captcha=0）时返回 null，
     * 前端据此隐藏验证码输入框，不需要额外接口告知。
     */
    #[NoLogin]
    public function captcha(Request $request): Response
    {
        if (!SysConfig::getBool('security.login_captcha', false)) {
            return $this->ok(null);
        }

        $captcha = Captcha::make();
        return $this->ok(['captcha_id' => $captcha['id'], 'image' => $captcha['image']]);
    }

    /**
     * 找回密码：发送验证码。
     *
     * 无论账号是否存在都返回同一句提示（不泄露账号存在性）；
     * 渠道未开启时才明确报错（与账号无关）。
     */
    #[NoLogin(title: '发送找回验证码')]
    #[Restrict(methods: ['POST'], fields: ['account', 'channel'])]
    public function sendResetCode(Request $request): Response
    {
        PasswordReset::sendCode(
            (string)$request->post('account', ''),
            (string)$request->post('channel', ''),
            ClientIp::resolve($request)
        );

        return $this->ok(null, I18n::t('auth.reset_code_sent'));
    }

    /** 找回密码：用验证码重置口令（成功后作废该用户全部旧令牌） */
    #[NoLogin(title: '重置密码')]
    #[Restrict(methods: ['POST'], fields: ['account', 'channel', 'code', 'password'])]
    public function resetPassword(Request $request): Response
    {
        PasswordReset::reset(
            (string)$request->post('account', ''),
            (string)$request->post('channel', ''),
            (string)$request->post('code', ''),
            (string)$request->post('password', '')
        );

        return $this->ok(null, I18n::t('auth.reset_success'));
    }

    /**
     * 当前登录用户（含租户、权限集合、只读标记）—— 前端每次刷新都要读。
     *
     * 用 `#[NoAuth]` 的理由：它只返回**请求者本人**的身份，没有任何跨用户读接口；
     * 挂节点会让「没有某个业务权限」的角色连顶栏都渲染不出来。
     */
    #[NoAuth]
    public function me(Request $request): Response
    {
        return $this->ok(AuthLogic::profile($request->user));
    }

    /**
     * 实时通道（SSE / WebSocket）握手票据。
     *
     * 为什么需要：`EventSource` 与浏览器 `WebSocket` 都**不能带自定义请求头**，
     * 令牌只能拼进 query —— 会话令牌一旦进 URL，就会同时落到反代 access log、
     * 浏览器历史、以及任何能看日志的人手里。这里的票据：
     *   - 有效期只有 120 秒（`TokenService::REALTIME_TTL`），且握手后不再使用；
     *   - 带 `scope=realtime`，**不能**用来调 REST（`CheckLogin` 拒绝任何带 scope 的令牌）。
     * 前端在每次（重）连接前取一张，用完即弃。
     */
    #[NoAuth(title: '实时通道票据')]
    #[Restrict(methods: ['GET'])]
    public function realtimeTicket(Request $request): Response
    {
        $user = $request->user;
        $token = TokenService::issueRealtimeTicket((int)($user->id ?? 0));

        return $this->ok([
            'token'      => $token['token'],
            'expires_in' => $token['expires_in'],
        ]);
    }

    /**
     * 注销（作废当前令牌）。
     *
     * 用 `#[NoAuth]` 的理由：登出是**身份自身**的操作，只作废请求里这一枚令牌；
     * 若要求权限节点，被收回权限的账号连「主动退出」都做不到 —— 反而逼着他留着一个
     * 尚未过期的会话。
     */
    #[NoAuth(title: '注销')]
    #[Restrict(methods: ['POST'])]
    public function logout(Request $request): Response
    {
        // 登出要拿到 jti / exp 才能精确作废令牌，因此这里再解析一次请求里的 token
        // （Cookie 或 Authorization 头）。令牌已损坏 / 已过期时按「登出成功」处理
        // （本来就是无效令牌），保证登出接口幂等。
        $claims = [];
        $token  = TokenService::fromRequest($request);
        if ($token !== null) {
            try {
                $claims = TokenService::verify($token);
            } catch (Throwable) {
                $claims = [];
            }
        }

        AuthLogic::logout($request->user, $claims);

        return CookieAuth::expire($this->ok(null, I18n::t('common.logged_out')), $request);
    }

    /**
     * 会话恢复：页面刷新后用 HttpOnly Cookie 换回一份**内存令牌**。
     *
     * 令牌本体永远不下落 JS 可读的存储，但滑动续期的排期（前端按 exp 定时心跳）
     * 与实时通道踢人比对（jti）需要载荷信息 —— 刷新后内存是空的，这里补发一份，
     * 只存在于内存变量里，标签页关闭即消失。
     */
    // 必须是 NoLogin（匿名）：本接口的用途就是「手里还没有内存令牌」时用 Cookie 换回一份，
    // 标 NoAuth 的话 CheckLogin 会先因为无令牌抛 401，永远走不到方法体
    #[NoLogin(title: '会话恢复')]
    public function session(Request $request): Response
    {
        $token = (string)(TokenService::fromRequest($request) ?? '');
        if ($token === '') {
            return $this->ok(null);
        }

        try {
            $claims    = TokenService::verify($token);
            $expiresIn = max(0, (int)($claims['exp'] ?? 0) - time());
        } catch (Throwable) {
            return $this->ok(null);
        }

        return $this->ok([
            'token'      => $token,
            'expires_in' => $expiresIn,
        ]);
    }
}
