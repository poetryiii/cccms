<?php

declare(strict_types=1);

namespace plugin\cccms\app\middleware;

use plugin\cccms\app\controller\AuthController;
use plugin\cccms\app\controller\ProfileController;
use plugin\cccms\support\ApiKey;
use plugin\cccms\support\ErrorCode;
use plugin\cccms\support\ApiException;
use plugin\cccms\support\AuthService;
use plugin\cccms\support\ClientIp;
use plugin\cccms\support\CookieAuth;
use plugin\cccms\support\I18n;
use plugin\cccms\support\OnlineSession;
use plugin\cccms\support\PermissionMeta;
use plugin\cccms\support\SessionGuard;
use plugin\cccms\support\SysConfig;
use plugin\cccms\support\TokenBlacklist;
use plugin\cccms\support\TokenService;
use plugin\cccms\support\UserContext;
use support\Log;
use Webman\Http\Request;
use Webman\Http\Response;
use Webman\MiddlewareInterface;

/** 认证：解析 token → 从 DB 构建 $request->user（权限实时加载）；#[NoLogin] 跳过。 */
class CheckLogin implements MiddlewareInterface
{
    /**
     * 强制改密期间仍放行的接口（controller => 允许的 action）。
     *
     * 放行清单刻意只有"读自己 + 改密 + 登出"：
     * 多放一个 `/auth/tenants`，就等于允许带着默认口令去探别的租户。
     *
     * @var array<class-string, array<int,string>>
     */
    private const PASSWORD_CHANGE_ALLOWED = [
        AuthController::class    => ['me', 'logout', 'session'],
        ProfileController::class => ['index', 'password'],
    ];

    public function process(Request $request, callable $handler): Response
    {
        $controller = $request->controller;
        if (!is_string($controller) || $controller === '') {
            return $handler($request);
        }

        $meta = PermissionMeta::of($controller, (string)$request->action);
        $renewed = null;

        if (!$meta['noLogin']) {
            // 机器身份优先：带 `X-Api-Key` 的请求不走 JWT / Cookie 那套（也没有会话可续期）
            $apiUser = ApiKey::authenticate($request);
            if ($apiUser !== null) {
                $request->user = $apiUser;
                $request->jti  = '';

                if ($apiUser->mustChangePassword() && !self::passwordChangeAllowed($request)) {
                    throw new ApiException(
                        I18n::t('auth.password_change_required'),
                        ErrorCode::PASSWORD_CHANGE_REQUIRED
                    );
                }
                if (SysConfig::getBool('system.maintenance', false) && !$apiUser->isSuperAdmin()) {
                    throw new ApiException(self::reauthMessage(), ErrorCode::UNAUTHORIZED);
                }

                return $handler($request);
            }

            $token = TokenService::fromRequest($request);
            if ($token === null) {
                throw new ApiException(I18n::t('common.not_logged_in'), ErrorCode::UNAUTHORIZED);
            }

            // Cookie 通路的写请求必须过 CSRF 双提交：Cookie 由浏览器自动附带，
            // 不校验的话「诱导点击」就能以受害者身份执行任意写操作
            if (!CookieAuth::hasBearer($request) && !CookieAuth::verifyWrite($request)) {
                throw new ApiException(I18n::t('common.csrf_invalid'), ErrorCode::CSRF_INVALID);
            }

            $claims = TokenService::verify($token);

            // 只接受**后台会话令牌**：
            //   - `aud=member` 的跨账号体系重放已由 TokenService::verify() 统一拦下
            //     （那里能覆盖 SSE / WebSocket 等所有入口，不必每个入口各写一遍）；
            //   - 带 `scope` 的是实时通道票据（120 秒、只为握手实时通道），不能拿来调 REST。
            if (($claims['scope'] ?? '') !== '') {
                throw new ApiException(I18n::t('common.invalid_credentials'), ErrorCode::UNAUTHORIZED);
            }

            // 失效名单：登出写入的单令牌黑名单 + 「强制下线」写入的用户级时间分界线
            if (TokenBlacklist::claimsRevoked($claims)) {
                // 现场难复现：黑名单键的存活期只到令牌过期，事后翻 Redis 大概率已经没了。
                // 这里留一行，能直接区分「单令牌被作废」还是「被用户级分界线挡住」。
                $revokedUser = (int)($claims['sub'] ?? 0);
                $cutoff      = TokenBlacklist::userCutoff($revokedUser);
                Log::warning(sprintf(
                    '[auth] token revoked: user=%d jti=%s iat=%s cutoff=%s path=%s ua=%s',
                    $revokedUser,
                    (string)($claims['jti'] ?? ''),
                    date('Y-m-d H:i:s', (int)($claims['iat'] ?? 0)),
                    $cutoff > 0 ? date('Y-m-d H:i:s', $cutoff) : 'none',
                    $request->path(),
                    mb_substr((string)$request->header('user-agent', ''), 0, 40)
                ));

                throw new ApiException(I18n::t('common.session_expired'), ErrorCode::UNAUTHORIZED);
            }

            $userId = (int)($claims['sub'] ?? 0);

            // 权限集合实时加载（Redis 缓存 + 版本号失效见 AuthService::buildContext）
            $user = $userId > 0 ? AuthService::buildContext($userId) : null;
            if ($user === null) {
                throw new ApiException(I18n::t('common.invalid_credentials'), ErrorCode::UNAUTHORIZED);
            }
            $request->user = $user;

            // 首登 / 管理员重置密码后的强制改密闸门。
            //
            // 拦在鉴权链里而不是靠前端弹窗：默认口令 admin123 一旦能用，攻击者根本不会
            // 打开我们的前端。这里只放行"看自己是谁 + 改密 + 登出"三条路径，其余返回
            // 403/20008，前端据此直接跳改密页。
            if ($user->mustChangePassword() && !self::passwordChangeAllowed($request)) {
                throw new ApiException(
                    I18n::t('auth.password_change_required'),
                    ErrorCode::PASSWORD_CHANGE_REQUIRED
                );
            }

            // 挂上当前会话 ID：登出（精确作废）与「在线用户」（禁止踢自己）都要用
            $request->jti = (string)($claims['jti'] ?? '');

            // 只刷新登录时已登记会话的活跃时间（60 秒节流）；未登记就跳过，不补建
            OnlineSession::touch((string)($claims['jti'] ?? ''));

            // 维护模式：把「此前签发的令牌全部失效」这条分界线推上去（幂等，只需一次）。
            // 服务端发 401 而不是 503，是为了让前端走既有的 401 逻辑：
            // 清 token → 提示 → 回登录页；登录页会展示维护公告，非超管也登不进来。
            if (SysConfig::getBool('system.maintenance', false) && SessionGuard::cutoff() === 0) {
                SessionGuard::cut();
            }

            // 超管豁免，否则维护期间没人能进系统
            if (!$user->isSuperAdmin() && SessionGuard::isStale((int)($claims['iat'] ?? 0))) {
                throw new ApiException(self::reauthMessage(), ErrorCode::UNAUTHORIZED);
            }

            // 滑动续期放在最后：只有全部校验通过（未被拉黑、不在维护闸门内）才换新令牌
            $renewed = self::renew($claims, $user);
        }

        $response = $handler($request);

        if ($renewed === null) {
            return $response;
        }

        // 续期令牌同步写 Cookie：浏览器下次携带的就是新会话（刷新页面也不丢）
        $response = CookieAuth::reissue(
            $response,
            $request,
            $renewed['token'],
            $renewed['expires_at']
        );

        // 响应头同一份令牌：前端更新内存副本（续期排期 / 踢人比对需要载荷）
        return $response->withHeaders(['X-Refresh-Token' => $renewed['token']]);
    }

    /**
     * 令牌滑动续期：剩余有效期不足 TTL 的 1/3 时签发新令牌。
     *
     * 为什么缩短 TTL 还必须配续期：令牌存在 localStorage，7 天的 TTL 意味着
     * XSS 一旦发生，攻击者拿到的是长期有效凭证；缩短 TTL 后若没有续期，
     * 用户会周期性被强制登出。
     *
     * **刻意不把旧令牌写入黑名单**：同一页面常并发多个请求，先到的那个续期后，
     * 其余仍在途的请求带的是旧令牌，若立即拉黑会让它们被判 401 而跳登录。
     * 旧令牌继续有效到自然过期，前端收到新令牌后即不再使用它。
     *
     * @param array<string,mixed> $claims
     * @return array{token:string,expires_at:int}|null
     */
    private static function renew(array $claims, UserContext $user): ?array
    {
        if (!TokenService::shouldRenew($claims)) {
            return null;
        }

        $oldJti = (string)($claims['jti'] ?? '');

        // 同一旧 jti 只允许一个请求续期：并发续期会签发多个新 jti，浏览器最终只保存一个，
        // 其余会在 Redis 里变成该用户的重复在线记录。
        if (!OnlineSession::lockRenew($oldJti)) {
            return null;
        }

        try {
            $token = TokenService::issue($user->id);

            // 迁移失败说明旧会话已不存在（被别的请求迁走 / 已过期 / Redis 抖动丢键）。
            //
            // 早先这里直接 return null（不下发新令牌），代价是**续期链静默断掉**：
            // 用户只能等旧令牌过期被踢回登录页，而且在线列表里从此查不到这个人。
            // 这里补建一条会话，维持「手里有令牌 ⇔ 列表里有会话」这条不变量。
            if (!OnlineSession::rotate($oldJti, (string)$token['jti'], (int)$token['expires_at'])) {
                OnlineSession::register(
                    $user->id,
                    $user->username,
                    $user->nickname,
                    (string)$token['jti'],
                    ClientIp::resolve(request()),
                    (string)request()->header('user-agent', ''),
                );
            }

            return [
                'token'      => (string)$token['token'],
                'expires_at' => (int)$token['expires_at'],
            ];
        } finally {
            OnlineSession::unlockRenew($oldJti);
        }
    }

    /** 当前请求是否属于"改密期间仍放行"的白名单 */
    private static function passwordChangeAllowed(Request $request): bool
    {
        $controller = $request->controller;
        if (!is_string($controller) || $controller === '') {
            return false;
        }

        $allowed = self::PASSWORD_CHANGE_ALLOWED[$controller] ?? [];

        return in_array((string)$request->action, $allowed, true);
    }

    /** 被闸门作废时给用户的提示：维护期间说维护，平时说会话失效 */
    private static function reauthMessage(): string
    {
        if (SysConfig::getBool('system.maintenance', false)) {
            return SysConfig::getString('system.maintenance_notice', I18n::t('auth.maintenance'))
                ?: I18n::t('auth.maintenance');
        }

        return I18n::t('common.session_expired');
    }
}
