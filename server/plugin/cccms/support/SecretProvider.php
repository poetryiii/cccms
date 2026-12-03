<?php

declare(strict_types=1);

namespace plugin\cccms\support;

use RuntimeException;

/**
 * 密钥来源：`.env` → 容器挂载文件（`*_FILE`）→ Vault KV。
 *
 * ## 为什么需要
 *
 * 启动自检（`SecurityBootstrap`）解决的是「密钥**不合法**」，解决不了「密钥**存在哪**」。
 * 只要密钥还写在 `.env` 里，它就会跟着备份、镜像、`docker inspect`、以及每一个
 * 复制过配置文件的开发机一起流动 —— 一旦泄露，唯一的补救是换密钥（对 JWT 是全员掉线，
 * 对加密字段是不可逆的数据损失）。
 *
 * 这里给出两条不需要改代码的迁移路径：
 *
 * 1. **文件挂载**（Docker secret / K8s Secret / systemd `LoadCredential`）：
 *    设 `JWT_SECRET_FILE=/run/secrets/jwt` 即可，`JWT_SECRET` 本身可以完全不出现。
 *    这条路径不依赖任何外部服务，是**推荐的默认做法**。
 * 2. **Vault KV**（HashiCorp Vault / 兼容 KV v2 的实现）：
 *    设 `VAULT_ADDR` + `VAULT_TOKEN`（或 `VAULT_TOKEN_FILE`）+ 可选 `VAULT_SECRET_PATH`
 *    （默认 `secret/data/cccms`），启动时拉取一次并注入环境变量。
 *
 * ## 取舍
 *
 * - **只用 PHP 内置流**，不引 SDK：启动路径上多一个依赖，就多一个「起不来」的理由；
 * - **Vault 配了就必须成功**：拉不到、鉴权失败、路径不存在一律抛异常。悄悄回退到 `.env`
 *   是最糟的行为 —— 运维以为密钥已经托管，实际仍在用明文那份；
 * - **值永不落日志**：只在返回值里给「键 → 来源」，排障够用，泄露风险为零；
 * - **只接管白名单键**：`VAULT_TOKEN` 自己也在环境里，不做白名单等于密钥源可以互相覆盖。
 */
final class SecretProvider
{
    /**
     * 由本类接管的密钥键（其余环境变量一律不碰）。
     *
     * 清单只放**确实被读取**的键：多一个没有消费方的键，等于给 `*_FILE` / Vault
     * 开一条没人用的注入通道 —— 配了不生效，排查时却会被当成有效配置。
     */
    public const KEYS = [
        'JWT_SECRET',
        'DATA_ENCRYPT_KEY',
        'AUDIT_SIGNING_KEY',
        'DB_PASSWORD',
        'REDIS_PASSWORD',
    ];

    /** 文件挂载的后缀：`JWT_SECRET_FILE` 的值是一个文件路径 */
    public const FILE_SUFFIX = '_FILE';

    /**
     * 最近一次的加载结果（键 => 来源），供自检 / 排障使用。
     *
     * @var array<string,string>
     */
    private static array $sources = [];

    /**
     * 从文件挂载与 Vault 加载密钥并注入环境变量。
     *
     * 幂等：多次调用只有第一次真正读取（worker 进程内每次启动一次即可）。
     *
     * @return array<string,string> 键 => 来源（`file` / `vault`）
     */
    public static function load(): array
    {
        if (self::$sources !== []) {
            return self::$sources;
        }

        $sources = [];

        foreach (self::fromVault() as $key => $value) {
            self::set($key, $value);
            $sources[$key] = 'vault';
        }

        // 文件挂载排在 Vault 之后：它更贴近当前进程（容器 / systemd 注入），
        // 适合「同一份 Vault 配置在不同环境用不同密钥」的场景。
        foreach (self::fromFiles() as $key => $value) {
            self::set($key, $value);
            $sources[$key] = 'file';
        }

        self::$sources = $sources;

        return $sources;
    }

    /**
     * 已加载的密钥来源。
     *
     * @return array<string,string>
     */
    public static function sources(): array
    {
        return self::$sources;
    }

    /** 是否启用了 Vault（配置了 VAULT_ADDR） */
    public static function vaultEnabled(): bool
    {
        return trim((string)getenv('VAULT_ADDR')) !== '';
    }

    /**
     * 文件挂载来源。
     *
     * @return array<string,string>
     */
    public static function fromFiles(): array
    {
        $out = [];

        foreach (self::KEYS as $key) {
            $path = trim((string)getenv($key . self::FILE_SUFFIX));
            if ($path === '') {
                continue;
            }

            $value = self::readSecretFile($path);
            if ($value !== '') {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    /**
     * 读取一个密钥文件。
     *
     * 只去掉**行尾**空白：密钥里允许出现前导空格（人为粘贴时常见），
     * 而 `trim()` 会静默改掉密钥值，表现为「密钥明明一样却校验不通过」。
     */
    public static function readSecretFile(string $path): string
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new RuntimeException("密钥文件不可读：{$path}（检查挂载与进程权限）");
        }

        $raw = (string)file_get_contents($path);

        return rtrim($raw, "\r\n\t ");
    }

    /**
     * Vault 来源。未配置 `VAULT_ADDR` 时返回空数组。
     *
     * @return array<string,string>
     */
    public static function fromVault(): array
    {
        if (!self::vaultEnabled()) {
            return [];
        }

        $addr = rtrim(trim((string)getenv('VAULT_ADDR')), '/');
        $token = trim((string)getenv('VAULT_TOKEN'));

        if ($token === '') {
            $tokenFile = trim((string)getenv('VAULT_TOKEN_FILE'));
            if ($tokenFile === '') {
                throw new RuntimeException('已配置 VAULT_ADDR 但缺少 VAULT_TOKEN（或 VAULT_TOKEN_FILE），拒绝启动：'
                    . '不注入令牌只会得到 403，错误信息比这里更难定位。');
            }
            $token = self::readSecretFile($tokenFile);
        }

        $path = trim((string)getenv('VAULT_SECRET_PATH')) ?: 'secret/data/cccms';
        $path = ltrim($path, '/');
        $kv = (int)(getenv('VAULT_KV_VERSION') ?: 2);
        $timeout = max(1, (int)(getenv('VAULT_TIMEOUT') ?: 3));

        $body = self::requestVault($addr, $token, $path, $timeout);
        $secrets = self::parseVaultPayload($body, $kv);

        if ($secrets === []) {
            throw new RuntimeException("Vault 路径 {$path} 里没有可用的密钥键（期望 "
                . implode(' / ', self::KEYS) . '），拒绝启动。');
        }

        return $secrets;
    }

    /**
     * 解析 Vault 响应体（纯函数，便于单测）。
     *
     * KV v2：`{"data":{"data":{...},"metadata":{...}}}`
     * KV v1：`{"data":{...}}`
     *
     * @param  array<string,mixed> $body
     * @return array<string,string>
     */
    public static function parseVaultPayload(array $body, int $kv = 2): array
    {
        $data = $body['data'] ?? [];
        if ($kv === 2) {
            $data = is_array($data) ? ($data['data'] ?? []) : [];
        }

        if (!is_array($data)) {
            return [];
        }

        $out = [];
        foreach (self::KEYS as $key) {
            if (!array_key_exists($key, $data)) {
                continue;
            }
            $value = $data[$key];
            // 只接受标量：Vault 里存成数组 / 对象的多半是别的业务配置，硬转字符串只会出错
            if (is_scalar($value)) {
                $out[$key] = (string)$value;
            }
        }

        return $out;
    }

    /**
     * 发一次 Vault 读请求。
     *
     * @return array<string,mixed>
     */
    private static function requestVault(string $addr, string $token, string $path, int $timeout): array
    {
        $headers = "X-Vault-Token: {$token}\r\nAccept: application/json\r\n";
        $namespace = trim((string)getenv('VAULT_NAMESPACE'));
        if ($namespace !== '') {
            $headers .= "X-Vault-Namespace: {$namespace}\r\n";
        }

        $context = stream_context_create([
            'http' => [
                'method'        => 'GET',
                'header'        => $headers,
                'timeout'       => $timeout,
                'ignore_errors' => true, // 4xx/5xx 也要拿到响应体，否则报错只有一句话
            ],
        ]);

        $raw = @file_get_contents("{$addr}/v1/{$path}", false, $context);
        $status = 0;
        foreach ($http_response_header as $line) {
            if (preg_match('#^HTTP/\d(?:\.\d)?\s+(\d{3})#', $line, $m) === 1) {
                $status = (int)$m[1];
            }
        }

        if ($raw === false) {
            throw new RuntimeException("Vault 不可达：{$addr}/v1/{$path}（检查网络与 VAULT_ADDR）");
        }

        if ($status !== 200) {
            // 响应体可能包含策略细节，但不含密钥值，可以带出来帮助定位
            throw new RuntimeException("Vault 读取失败：HTTP {$status}（{$addr}/v1/{$path}）："
                . mb_substr(trim($raw), 0, 300));
        }

        /** @var array<string,mixed>|null $decoded */
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('Vault 响应不是合法 JSON，拒绝启动。');
        }

        return $decoded;
    }

    /** 写入进程环境（putenv + $_ENV + $_SERVER 三处保持一致：读法不同但要看得到同一个值） */
    private static function set(string $key, string $value): void
    {
        putenv("{$key}={$value}");
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
    }
}
