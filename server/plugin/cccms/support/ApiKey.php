<?php

declare(strict_types=1);

namespace plugin\cccms\support;

use plugin\cccms\app\model\ApiKey as ApiKeyModel;
use support\Redis;
use Throwable;
use Webman\Http\Request;

/**
 * 机器身份（API Key）。
 *
 * ## 凭证形态
 *
 * `ck_<key_id>_<secret>`：`key_id` 是公开标识（可索引、可写日志），`secret` 只在创建时
 * 返回一次，库里只留 `sha256(secret)`。这样即使整库泄露，也换不回可用的凭证。
 *
 * ## 与 JWT 的区别
 *
 * | | JWT | API Key |
 * |---|---|---|
 * | 载体 | HttpOnly Cookie / Bearer | `X-Api-Key` 头 |
 * | 生命周期 | 2 小时 + 滑动续期 | 由创建者指定，可不过期 |
 * | 撤销 | 黑名单 / 用户分界线 | 删行 / 停用（缓存 60 秒内生效） |
 * | 权限 | 账号全部权限 | `scopes` 与账号权限的**交集** |
 * | CSRF | Cookie 通路必须校验 | 不适用（非浏览器自动附带） |
 *
 * 两个安全要点：
 *   1. **scopes 非空时强制降级为非超管**：否则给超管账号发一个只含 `cccms:log:index`
 *      的 key，`hasPermission()` 会因为 `superAdmin` 直接放行一切；
 *   2. 校验用 `hash_equals`，避免逐字节比较的时间侧信道。
 */
final class ApiKey
{
    private const PREFIX = 'ck_';

    private const CACHE_PREFIX = 'cccms:apikey:';

    private const CACHE_TTL = 60;

    /** 单账号最多持有的 key 数，防止「脚本每次跑都建一个」把表撑爆 */
    public const MAX_PER_USER = 10;

    /**
     * 创建 key；返回值里的 `key` 只出现这一次。
     *
     * @param array<int,string> $scopes 权限白名单（空数组 = 继承账号全部权限）
     * @return array{id:int,key:string,key_id:string}
     */
    public static function issue(UserContext $owner, string $name, array $scopes = [], ?string $expireAt = null): array
    {
        $name = trim($name);
        if ($name === '') {
            throw new ApiException(I18n::t('apikey.name_required'), ErrorCode::PARAM_INVALID);
        }

        $existing = (int)ApiKeyModel::newScopedQuery()->where('user_id', $owner->id)->count();
        if ($existing >= self::MAX_PER_USER) {
            throw new ApiException(
                I18n::t('apikey.too_many', ['max' => self::MAX_PER_USER]),
                ErrorCode::CONFLICT
            );
        }

        $scopes  = self::normalizeScopes($scopes, $owner);
        $keyId   = bin2hex(random_bytes(8));
        $secret  = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');

        $id = (int)ApiKeyModel::withoutGlobalScope()->insertGetId([
            'user_id'     => $owner->id,
            'name'        => mb_substr($name, 0, 64),
            'key_id'      => $keyId,
            'secret_hash' => hash('sha256', $secret),
            'scopes'      => (string)json_encode(array_values($scopes), JSON_UNESCAPED_UNICODE),
            'status'      => 1,
            'expire_at'   => $expireAt !== null && $expireAt !== '' ? $expireAt : null,
            'create_time' => date('Y-m-d H:i:s'),
            'update_time' => date('Y-m-d H:i:s'),
        ]);

        return [
            'id'     => $id,
            'key'    => self::PREFIX . $keyId . '_' . $secret,
            'key_id' => $keyId,
        ];
    }

    /**
     * 解析请求头里的 key。
     *
     * @return UserContext|null null = 请求未携带 key（交给 JWT 路径）；非法直接抛 401
     */
    public static function authenticate(Request $request): ?UserContext
    {
        $raw = trim((string)$request->header('x-api-key', ''));
        if ($raw === '') {
            return null;
        }

        if (preg_match('/^ck_([0-9a-f]{16})_([A-Za-z0-9_-]{20,})$/', $raw, $matched) !== 1) {
            throw new ApiException(I18n::t('apikey.invalid'), ErrorCode::UNAUTHORIZED);
        }

        [$keyId, $secret] = [$matched[1], $matched[2]];
        $row = self::row($keyId);

        if ($row === null || !hash_equals((string)$row['secret_hash'], hash('sha256', $secret))) {
            throw new ApiException(I18n::t('apikey.invalid'), ErrorCode::UNAUTHORIZED);
        }
        if ((int)$row['status'] !== 1) {
            throw new ApiException(I18n::t('apikey.disabled'), ErrorCode::UNAUTHORIZED);
        }
        if (!empty($row['expire_at']) && strtotime((string)$row['expire_at']) < time()) {
            throw new ApiException(I18n::t('apikey.expired'), ErrorCode::UNAUTHORIZED);
        }

        // 权限上限由归属账号决定；账号被停用 / 删除时 buildContext 返回 null
        $user = AuthService::buildContext((int)$row['user_id']);
        if ($user === null) {
            throw new ApiException(I18n::t('apikey.owner_inactive'), ErrorCode::UNAUTHORIZED);
        }

        $scopes = json_decode((string)($row['scopes'] ?? '[]'), true);
        $scopes = is_array($scopes) ? array_values(array_filter($scopes, 'is_string')) : [];

        if ($scopes !== []) {
            // 关键：scopes 非空就**不能**保留 superAdmin —— 否则 hasPermission 会放行一切
            $user = new UserContext(
                $user->id,
                $user->username,
                $user->nickname,
                false,
                $user->roles,
                array_values(array_intersect($user->permissions, $scopes)),
                $user->avatar,
                $user->mustChangePassword
            );
        }

        self::touch((int)$row['id'], (string)$row['key_id'], ClientIp::resolve($request));

        return $user;
    }

    public static function paginate(UserContext $owner, array $params): array
    {
        $query = ApiKeyModel::newScopedQuery()->where('user_id', $owner->id);
        $page  = PageInput::of($params);

        $total = (int)(clone $query)->count();
        $list  = $query->order('id', 'desc')
            ->limit($page['limit'])->page($page['page'])
            ->select()->toArray();

        foreach ($list as &$row) {
            $row['scopes'] = json_decode((string)($row['scopes'] ?? '[]'), true) ?: [];
            $row['key']    = self::PREFIX . $row['key_id'] . '_****';   // 明文不可再取回
        }
        unset($row);

        return ['list' => $list, 'total' => $total];
    }

    public static function revoke(UserContext $owner, int $id): void
    {
        $row = ApiKeyModel::newScopedQuery()->where('id', $id)->where('user_id', $owner->id)->find();
        if (!$row) {
            throw new ApiException(I18n::t('apikey.not_found'), ErrorCode::NOT_FOUND);
        }

        ApiKeyModel::newScopedQuery()->where('id', $id)->update([
            'delete_time' => date('Y-m-d H:i:s'),
            'status'      => 0,
        ]);
        self::flush((string)$row['key_id']);
    }

    public static function toggle(UserContext $owner, int $id, int $status): void
    {
        $row = ApiKeyModel::newScopedQuery()->where('id', $id)->where('user_id', $owner->id)->find();
        if (!$row) {
            throw new ApiException(I18n::t('apikey.not_found'), ErrorCode::NOT_FOUND);
        }

        ApiKeyModel::newScopedQuery()->where('id', $id)->update(['status' => $status === 1 ? 1 : 0]);
        self::flush((string)$row['key_id']);
    }

    /** 只允许申请自己已有的权限；申请越权直接拒绝而不是静默裁剪 */
    private static function normalizeScopes(array $scopes, UserContext $owner): array
    {
        $requested = [];
        foreach ($scopes as $scope) {
            $scope = trim((string)$scope);
            if ($scope !== '') {
                $requested[] = $scope;
            }
        }
        $requested = array_values(array_unique($requested));

        if ($requested === [] || $owner->isSuperAdmin()) {
            return $requested;
        }

        $denied = array_values(array_diff($requested, $owner->permissions));
        if ($denied !== []) {
            throw new ApiException(
                I18n::t('apikey.scope_denied', ['scopes' => implode(', ', array_slice($denied, 0, 5))]),
                ErrorCode::NO_PERMISSION
            );
        }

        return $requested;
    }

    /** @return array<string,mixed>|null */
    private static function row(string $keyId): ?array
    {
        $cacheKey = self::CACHE_PREFIX . $keyId;

        try {
            $cached = Redis::get($cacheKey);
            if (is_string($cached) && $cached !== '') {
                $decoded = json_decode($cached, true);

                return is_array($decoded) ? $decoded : null;
            }
        } catch (Throwable $e) {
            Degradation::mark('apikey', 'cache read: ' . $e->getMessage());
        }

        // 已删除的 key 也要能读到（用于返回「已失效」而不是「不存在」），故带 withTrashed
        $row = ApiKeyModel::withoutAllScopes('API Key 校验发生在登录之前，此时没有用户/租户上下文')
            ->withTrashed()
            ->where('key_id', $keyId)
            ->find();

        if ($row === null) {
            return null;
        }

        $data = $row->toArray();
        try {
            Redis::setex($cacheKey, self::CACHE_TTL, (string)json_encode($data));
        } catch (Throwable $e) {
            Degradation::mark('apikey', 'cache write: ' . $e->getMessage());
        }

        return $data;
    }

    private static function flush(string $keyId): void
    {
        try {
            Redis::del(self::CACHE_PREFIX . $keyId);
        } catch (Throwable $e) {
            Degradation::mark('apikey', 'cache flush: ' . $e->getMessage());
        }
    }

    /** 最后使用时间 60 秒节流：每次请求都 UPDATE 会把库打满 */
    private static function touch(int $id, string $keyId, string $ip): void
    {
        try {
            if (!(bool)Redis::set('cccms:apikey:touch:' . $id, '1', 'EX', 60, 'NX')) {
                return;
            }
        } catch (Throwable) {
            return;
        }

        try {
            ApiKeyModel::withoutAllScopes('API Key 使用痕迹由平台直接回写，与当前请求的数据权限无关')
                ->where('id', $id)
                ->update(['last_used_at' => date('Y-m-d H:i:s'), 'last_used_ip' => $ip]);
            self::flush($keyId);
        } catch (Throwable $e) {
            Degradation::mark('apikey', 'touch: ' . $e->getMessage());
        }
    }
}
