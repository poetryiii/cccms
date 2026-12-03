<?php

declare(strict_types=1);

namespace plugin\cccms\support;

use RuntimeException;
use support\Log;
use Webman\Bootstrap;

/**
 * 启动期安全自检（fail-closed）。
 *
 * 把「密钥配置疏漏」挡在运行时之前：`JWT_SECRET` 不满足要求时**直接终止进程**，
 * 而不是带着公开的默认密钥对外提供鉴权——起不来会被立刻发现，被越权不会。
 *
 * - `JWT_SECRET`：必须已注入、长度 >= 32 字节，且不等于旧版仓库中公开的示例值。
 * - `DATA_ENCRYPT_KEY`：为空或等于旧版示例值时**只告警不终止**。原因是该密钥
 *   一旦更换，历史加密字段将永久无法解密（已确认不做密钥轮换），
 *   硬失败会把「密钥配置疏漏」升级为「数据不可读」，代价不可逆。
 * - 生产环境（非本地源码仓库形态）额外 fail-closed：`DB_USERNAME` / `DB_PASSWORD`
 *   必须显式注入、`CORS_ORIGIN` 不得为 `*`。
 *   这些项改错不会造成不可逆损失，与 `DATA_ENCRYPT_KEY` 区别对待。
 *   注：`APP_DEBUG` 的生产拦截已按系统所有者要求移除 —— 生产也需可见错误详情，
 *   代价是异常里的 SQL 片段 / 绝对路径会随响应返回客户端（已知取舍）。
 *
 * 本地开发：在 `server/.env` 中注入随机值即可通过（见 `.env.example`）。
 */
class SecurityBootstrap implements Bootstrap
{
    /**
     * 历史上曾作为「兜底默认值」写进仓库的密钥，一律禁止再使用。
     * 它们已随源码公开，继续使用等于没有密钥。
     */
    private const FORBIDDEN = [
        'cccms-local-dev-secret-0123456789abcdef-0123456789abcdef-0123456789abcdef',
        'cccms-local-dev-crypto-key-0123456789abcdef',
    ];

    public static function start($worker): void
    {
        // 密钥来源必须在自检之前：Vault / 挂载文件注入后再检查，
        // 否则「密钥托管了但启动仍报 JWT_SECRET 未配置」会把人引向错误的排查方向。
        $sources = SecretProvider::load();
        if ($sources !== []) {
            Log::info('[cccms] 密钥来源：' . implode(', ', array_map(
                static fn (string $k, string $from): string => "{$k}→{$from}",
                array_keys($sources),
                $sources
            )));
        }

        self::check(Environment::isDevLayout());
    }

    /**
     * 自检主体。
     *
     * 抽成带参数的静态方法是为了**可测试**：生产硬门槛依赖「仓库根有没有 frontend 目录」
     * 这种进程级事实，测试环境没法翻成生产布局，只能把判定结果作为入参注入。
     *
     * @param bool $isDevLayout 本地开发布局（见 `Environment::isDevLayout()`）
     */
    public static function check(bool $isDevLayout): void
    {
        $secret = (string)(getenv('JWT_SECRET') ?: '');

        if ($secret === '') {
            throw new RuntimeException(
                'JWT_SECRET 未配置，服务拒绝启动。'
                . '请在 server/.env 中注入随机密钥（HS256 要求 >= 32 字节）：'
                . 'php -r "echo bin2hex(random_bytes(32));"'
            );
        }

        if (strlen($secret) < TokenService::MIN_SECRET_LENGTH) {
            throw new RuntimeException(
                'JWT_SECRET 长度不足 ' . TokenService::MIN_SECRET_LENGTH . ' 字节，服务拒绝启动。'
                . '请重新生成随机密钥：php -r "echo bin2hex(random_bytes(32));"'
            );
        }

        if (in_array($secret, self::FORBIDDEN, true)) {
            throw new RuntimeException(
                'JWT_SECRET 仍是仓库中公开的历史默认值，服务拒绝启动。'
                . '该值已随源码公开，等同于没有密钥，任何人都能伪造任意用户令牌。'
            );
        }

        // 只告警：更换该密钥会让历史加密字段永久不可解密，不能以「不可逆的数据损失」换取配置纠正。
        $dataKey = (string)(getenv('DATA_ENCRYPT_KEY') ?: '');
        if ($dataKey === '' || in_array($dataKey, self::FORBIDDEN, true)) {
            Log::warning(
                '[cccms] DATA_ENCRYPT_KEY 未配置或仍为公开的历史默认值：'
                . '字段级 encrypt 已自动停用（不再用公开密钥加密），请尽快注入随机密钥'
                . '（注意：更换后历史加密字段将无法解密，需先备份或确认无历史数据）。'
            );
        }

        // DB 凭据：生产环境不给「回退到仓库公开默认值（root/123456）」的机会
        $dbUser = (string)(getenv('DB_USERNAME') ?: '');
        $dbPass = (string)(getenv('DB_PASSWORD') ?: '');
        if ($dbUser === '' || $dbPass === '') {
            if (!$isDevLayout) {
                throw new RuntimeException(
                    '生产环境必须显式注入 DB_USERNAME / DB_PASSWORD，服务拒绝启动。'
                    . '否则会回退到仓库中公开的默认口令（root/123456）。'
                );
            }

            Log::warning(
                '[cccms] DB_USERNAME / DB_PASSWORD 未注入：将回退到内置默认值（root/123456）。'
                . '生产环境请显式注入强口令，避免数据库弱口令带来的风险。'
            );
        }

        // 其余生产硬门槛：这些项改错不会造成不可逆损失，因此按 fail-closed 处理 ——
        // 起不来会被立刻发现。
        // 注：APP_DEBUG 的生产拦截已按系统所有者要求移除 —— 生产环境也需可见错误详情，
        // 代价是异常里的 SQL 片段 / 绝对路径会随响应返回客户端（已知取舍）。
        if (!$isDevLayout) {
            if (trim((string)(getenv('CORS_ORIGIN') ?: '')) === '*') {
                throw new RuntimeException(
                    '生产环境 CORS_ORIGIN 不允许为 *，服务拒绝启动。'
                    . '通配来源意味着任何站点都能代表用户发起请求。'
                );
            }

            if (trim((string)(getenv('AUDIT_SIGNING_KEY') ?: '')) === '') {
                throw new RuntimeException(
                    '生产环境必须注入 AUDIT_SIGNING_KEY，服务拒绝启动。'
                    . '未配置时审计链会静默降级为普通插入 —— 等于没有防篡改能力，且不会报错。'
                );
            }
        }
    }
}
