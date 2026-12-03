<?php

declare(strict_types=1);

namespace plugin\cccms\support;

/**
 * 业务错误码字典（唯一来源）。
 *
 * 分两件事：
 *   1. **业务 code**：给前端 / 调用方做分支判断，稳定、不随文案与语言变化；
 *   2. **HTTP 状态**：只表达传输层语义，由 {@see self::http()} 统一映射。
 *
 * 编号规则（万位 = 领域，后四位 = 具体错误）：
 *   0      成功
 *   1xxxx  通用 / 请求层（参数、不存在、冲突、限流）
 *   2xxxx  账号 / 登录态
 *   3xxxx  权限 / 租户 / 数据范围
 *   4xxxx  文件 / 存储
 *   5xxxx  系统 / 上游
 *
 * 新增错误码的约束：
 *   - 先在本类登记，再在 {@see self::HTTP} 里给出状态，最后才在业务代码里使用；
 *   - 同一个 code 只能表示一件事（禁止"参数错误"这类复用码再细分场景）；
 *   - 不复用 HTTP 状态数值，避免"改 HTTP 语义 = 改业务契约"。
 *
 * 前端对应表：`frontend/src/utils/error-code.ts`（由 `docs/错误码.md` 交叉校验）。
 */
final class ErrorCode
{
    public const OK = 0;

    /** 通用业务失败（无更具体分类时使用；HTTP 400） */
    public const BUSINESS_FAILED = 10000;

    // ---- 1xxxx 通用 / 请求层 ----
    public const PARAM_INVALID       = 10001;
    public const NOT_FOUND           = 10002;
    public const METHOD_NOT_ALLOWED  = 10003;
    public const CONFLICT            = 10004;
    public const RATE_LIMITED        = 10005;
    public const PAYLOAD_TOO_LARGE   = 10006;
    public const UNSUPPORTED_FORMAT  = 10007;
    public const NOT_ACCEPTABLE      = 10008;

    // ---- 2xxxx 账号 / 登录态 ----
    public const UNAUTHORIZED    = 20001;
    public const TOKEN_INVALID   = 20002;
    public const USERNAME_EXISTS = 20003;
    public const USER_NOT_FOUND  = 20004;
    public const PASSWORD_INVALID = 20005;
    public const ACCOUNT_DISABLED = 20006;
    public const LOGIN_THROTTLED  = 20007;
    /**
     * 必须先修改密码（默认账号首登 / 管理员重置密码后）。
     *
     * 单独一个码而不是复用 NO_PERMISSION：前端要据此**跳改密页**，
     * 混在 403 里只能被当成"权限不足"，用户会去找管理员要权限。
     */
    public const PASSWORD_CHANGE_REQUIRED = 20008;
    /** 需要第二因子：口令已通过，前端据此显示 6 位验证码输入框 */
    public const TOTP_REQUIRED = 20009;
    /** 第二因子错误（含重放：同一时间片被重复使用） */
    public const TOTP_INVALID  = 20010;

    // ---- 3xxxx 权限 / 租户 ----
    public const NO_PERMISSION    = 30001;
    public const ROLE_NOT_FOUND   = 30002;
    public const NODE_NOT_FOUND   = 30003;
    public const DATA_SCOPE_DENIED = 30004;
    public const TENANT_DENIED    = 30005;
    public const CSRF_INVALID     = 30006;

    // ---- 4xxxx 文件 / 存储 ----
    public const UPLOAD_FAILED    = 40001;
    public const FILE_TYPE_DENIED = 40002;
    public const FILE_TOO_LARGE   = 40003;
    public const FILE_NOT_FOUND   = 40004;
    public const STORAGE_ERROR    = 40005;

    // ---- 5xxxx 系统 / 上游 ----
    public const INTERNAL_ERROR      = 50001;
    public const DB_ERROR            = 50002;
    public const UPSTREAM_ERROR      = 50003;
    public const SERVICE_UNAVAILABLE = 50004;
    public const CONFIG_ERROR        = 50005;

    /**
     * 业务 code → HTTP 状态。
     *
     * 未登记的 code 一律按 500 处理：错误码漏登记属于编码缺陷，
     * 静默降级成 200/400 会让"漏配"永远不被发现。
     */
    private const HTTP = [
        self::OK => 200,

        self::BUSINESS_FAILED     => 400,
        self::PARAM_INVALID       => 422,
        self::NOT_FOUND           => 404,
        self::METHOD_NOT_ALLOWED  => 405,
        self::CONFLICT            => 409,
        self::RATE_LIMITED        => 429,
        self::PAYLOAD_TOO_LARGE   => 413,
        self::UNSUPPORTED_FORMAT  => 415,
        self::NOT_ACCEPTABLE      => 406,

        self::UNAUTHORIZED    => 401,
        self::TOKEN_INVALID   => 401,
        self::USERNAME_EXISTS => 409,
        self::USER_NOT_FOUND  => 404,
        self::PASSWORD_INVALID => 422,
        self::ACCOUNT_DISABLED => 403,
        self::LOGIN_THROTTLED  => 429,
        self::PASSWORD_CHANGE_REQUIRED => 403,
        self::TOTP_REQUIRED => 401,
        self::TOTP_INVALID  => 422,

        self::NO_PERMISSION     => 403,
        self::ROLE_NOT_FOUND    => 404,
        self::NODE_NOT_FOUND    => 404,
        self::DATA_SCOPE_DENIED => 403,
        self::TENANT_DENIED     => 403,
        self::CSRF_INVALID      => 403,

        self::UPLOAD_FAILED    => 500,
        self::FILE_TYPE_DENIED => 422,
        self::FILE_TOO_LARGE   => 413,
        self::FILE_NOT_FOUND   => 404,
        self::STORAGE_ERROR    => 500,

        self::INTERNAL_ERROR      => 500,
        self::DB_ERROR            => 500,
        self::UPSTREAM_ERROR      => 502,
        self::SERVICE_UNAVAILABLE => 503,
        self::CONFIG_ERROR        => 500,
    ];

    public static function http(int $code): int
    {
        return self::HTTP[$code] ?? 500;
    }

    /** 是否为已登记的业务码（供 doctor / 测试校验"魔法数字回潮"） */
    public static function known(int $code): bool
    {
        return $code === self::OK || isset(self::HTTP[$code]);
    }

    /** @return array<int, int> code => http，供文档与前端表生成 */
    public static function all(): array
    {
        return self::HTTP;
    }
}
