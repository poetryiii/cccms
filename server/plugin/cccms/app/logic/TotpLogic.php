<?php

declare(strict_types=1);

namespace plugin\cccms\app\logic;

use plugin\cccms\app\model\User;
use plugin\cccms\support\ApiException;
use plugin\cccms\support\Cipher;
use plugin\cccms\support\ErrorCode;
use plugin\cccms\support\I18n;
use plugin\cccms\support\SysConfig;
use plugin\cccms\support\Totp;
use plugin\cccms\support\UserContext;

/**
 * 双因子（TOTP）的绑定 / 解绑。
 *
 * 流程刻意分三步，避免「生成即生效」把用户锁在门外：
 *   `setup`  生成密钥并落库（`totp_enabled` 仍为 0，登录不受影响）
 *   `enable` 用户用验证器扫码并输入一次验证码 → 置 1
 *   `disable` 口令 + 当前验证码双确认 → 清空密钥
 *
 * 密钥本身用 `Cipher`（AES-256-GCM）加密；未配置 `DATA_ENCRYPT_KEY` 时**拒绝绑定**，
 * 而不是明文落库 —— 明文存等于「拿到数据库就读得到所有人的第二因子」。
 */
final class TotpLogic
{
    public static function status(UserContext $user): array
    {
        $row = User::withoutGlobalScope()->where('id', $user->id)->field('totp_enabled')->find();

        return [
            'enabled'     => (int)($row['totp_enabled'] ?? 0) === 1,
            'configured'  => Cipher::configured(),
        ];
    }

    /** 生成密钥并落库（未启用）；重复调用会覆盖尚未启用的旧密钥 */
    public static function setup(UserContext $user): array
    {
        if (!Cipher::configured()) {
            throw new ApiException(I18n::t('totp.cipher_unavailable'), ErrorCode::CONFIG_ERROR);
        }

        $row = User::withoutGlobalScope()->where('id', $user->id)->field('totp_enabled')->find();
        if ((int)($row['totp_enabled'] ?? 0) === 1) {
            throw new ApiException(I18n::t('totp.already_enabled'), ErrorCode::CONFLICT);
        }

        $secret = Totp::generateSecret();
        User::withoutGlobalScope()->where('id', $user->id)->update([
            'totp_secret'  => Cipher::encrypt($secret),
            'totp_enabled' => 0,
            'update_time'  => date('Y-m-d H:i:s'),
        ]);

        return [
            'secret' => $secret,
            'uri'    => Totp::uri($secret, $user->username, self::issuer()),
        ];
    }

    /** 用一次验证码确认「验证器确实配对成功」，然后正式启用 */
    public static function enable(UserContext $user, string $code): void
    {
        $row = User::withoutGlobalScope()
            ->where('id', $user->id)
            ->field('totp_secret,totp_enabled')
            ->find();

        if ((int)($row['totp_enabled'] ?? 0) === 1) {
            throw new ApiException(I18n::t('totp.already_enabled'), ErrorCode::CONFLICT);
        }
        if ((string)($row['totp_secret'] ?? '') === '') {
            throw new ApiException(I18n::t('totp.setup_required'), ErrorCode::CONFLICT);
        }

        if (!Totp::consume($user->id, Cipher::decrypt((string)$row['totp_secret']), $code)) {
            throw new ApiException(I18n::t('totp.code_invalid'), ErrorCode::TOTP_INVALID);
        }

        User::withoutGlobalScope()->where('id', $user->id)->update([
            'totp_enabled' => 1,
            'update_time'  => date('Y-m-d H:i:s'),
        ]);
    }

    /** 口令 + 当前验证码双确认后解绑 */
    public static function disable(UserContext $user, string $password, string $code): void
    {
        $row = User::withoutGlobalScope()
            ->where('id', $user->id)
            ->field('password,totp_secret,totp_enabled')
            ->find();

        if ((int)($row['totp_enabled'] ?? 0) !== 1) {
            throw new ApiException(I18n::t('totp.not_enabled'), ErrorCode::CONFLICT);
        }
        if (!password_verify($password, (string)($row['password'] ?? ''))) {
            throw new ApiException(I18n::t('profile.old_password_incorrect'), ErrorCode::PASSWORD_INVALID);
        }
        if (!Totp::consume($user->id, Cipher::decrypt((string)$row['totp_secret']), $code)) {
            throw new ApiException(I18n::t('totp.code_invalid'), ErrorCode::TOTP_INVALID);
        }

        User::withoutGlobalScope()->where('id', $user->id)->update([
            'totp_secret'  => '',
            'totp_enabled' => 0,
            'update_time'  => date('Y-m-d H:i:s'),
        ]);
    }

    /** 验证器里显示的服务名 */
    private static function issuer(): string
    {
        return (string)SysConfig::get('site.name', 'CCCMS');
    }
}
