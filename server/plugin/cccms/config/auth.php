<?php

declare(strict_types=1);

return [
    // HS256 要求密钥 >= 32 字节。**不提供默认值**：未注入 JWT_SECRET 时
    // `SecurityBootstrap` 会在启动阶段直接终止进程（fail-closed），
    // 避免「仓库内公开的默认密钥」被用来伪造任意用户（含超管）令牌。
    'secret' => (string)(getenv('JWT_SECRET') ?: ''),
    // accessToken 有效期（秒）。默认 2 小时：令牌以 HttpOnly Cookie 下发（JS 读不到，
    // 见 `CookieAuth`），TTL 决定一次窃取（如代理日志里的 Cookie）能用多久。
    // 体验代价由**滑动续期**抵消 —— `CheckLogin` 在剩余不足 1/3 时签发新令牌，
    // 同时写 Cookie 并经 `X-Refresh-Token` 回传内存副本，活跃用户不会掉线。
    // 后台可用 `security.token_ttl` 覆盖。
    'ttl' => 7200,

    /*
     * 强制给会话 Cookie 加 `Secure`。
     *
     * 默认按 `X-Forwarded-Proto: https` 自动判定；出口有 TLS 卸载、该头可能丢失的部署
     * 在这里显式打开（没有 HTTPS 时加 Secure 会导致 Cookie 完全不生效）。
     */
    'cookie_secure' => filter_var(getenv('AUTH_COOKIE_SECURE') ?: 'false', FILTER_VALIDATE_BOOL),
    // 字段级 encrypt 密钥（AES-256-GCM 种子，经 sha256 规整为 32 字节）。
    // **不提供默认值**：与 JWT_SECRET 同一口径 —— 仓库内公开的默认密钥等于没有密钥。
    // 未注入时 `Cipher::configured()` 返回 false，字段级 encrypt 自动停用（启动期只告警，
    // 因为更换密钥会让历史密文永久不可解密，见 SecurityBootstrap）。
    // 已确认**不做密钥轮换**，一旦更换，历史加密字段将无法解密。
    'data_encrypt_key' => (string)(getenv('DATA_ENCRYPT_KEY') ?: ''),

    /*
     * 允许以**闭包形式**注册的路由前缀（逐个列出，默认空）。
     *
     * 闭包路由没有反射目标：`PermissionMeta` 读不到 `#[Permission]`，`perm-scan` 也扫不到。
     * 因此 `CheckAuth` 默认**拒绝**它们（fail-closed）。确需闭包（极简探针、第三方回调
     * 适配层）时在这里登记前缀，并在闭包第一行自行完成身份校验。
     */
    'closure_allow' => [],
];
