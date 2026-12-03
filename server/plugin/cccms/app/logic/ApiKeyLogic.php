<?php

declare(strict_types=1);

namespace plugin\cccms\app\logic;

use plugin\cccms\app\model\User;
use plugin\cccms\support\ApiException;
use plugin\cccms\support\ApiKey;
use plugin\cccms\support\ErrorCode;
use plugin\cccms\support\I18n;
use plugin\cccms\support\UserContext;

/**
 * 自助式 API Key 管理。
 *
 * 刻意做成「个人中心」而不是「系统管理」下的模块：
 *   1. key 的权限上限就是创建者自己的权限，管理员没有理由替别人发；
 *   2. 不需要新菜单页与前端路由，避免为一个低频功能引入一整套 CRUD 页面。
 *
 * **签发要求重新输入当前口令**：会话被劫持时，攻击者能读能写但拿不到口令，
 * 于是无法给自己种一个不过期的长期凭证。
 */
final class ApiKeyLogic
{
    public static function paginate(UserContext $user, array $params): array
    {
        return ApiKey::paginate($user, $params);
    }

    /**
     * @param array<int,string> $scopes
     * @return array{id:int,key:string,key_id:string}
     */
    public static function create(UserContext $user, string $name, array $scopes, ?string $expireAt, string $password): array
    {
        self::assertPassword($user, $password);

        $expireAt = $expireAt !== null && trim($expireAt) !== '' ? trim($expireAt) : null;
        if ($expireAt !== null && strtotime($expireAt) === false) {
            throw new ApiException(I18n::t('apikey.expire_invalid'), ErrorCode::PARAM_INVALID);
        }

        return ApiKey::issue($user, $name, $scopes, $expireAt);
    }

    public static function revoke(UserContext $user, int $id): void
    {
        ApiKey::revoke($user, $id);
    }

    public static function toggle(UserContext $user, int $id, int $status): void
    {
        ApiKey::toggle($user, $id, $status);
    }

    private static function assertPassword(UserContext $user, string $password): void
    {
        if ($password === '') {
            throw new ApiException(I18n::t('apikey.password_required'), ErrorCode::PARAM_INVALID);
        }

        $row = User::withoutGlobalScope()->where('id', $user->id)->field('password')->find();
        if (!password_verify($password, (string)($row['password'] ?? ''))) {
            throw new ApiException(I18n::t('profile.old_password_incorrect'), ErrorCode::PASSWORD_INVALID);
        }
    }
}
