<?php

declare(strict_types=1);

/** 双因子（TOTP）相关文案。 */
return [
    'already_enabled'    => '已开启双因子验证，如需更换请先关闭',
    'not_enabled'        => '尚未开启双因子验证',
    'setup_required'     => '请先生成密钥并扫码，再输入验证码启用',
    'code_invalid'       => '验证码不正确或已被使用，请等待下一个验证码',
    'cipher_unavailable' => '未配置加密密钥，禁止绑定双因子',
    'enabled'            => '双因子验证已开启',
    'disabled'           => '双因子验证已关闭',
    'setup_done'         => '请用验证器扫码并输入 6 位验证码启用',
];
