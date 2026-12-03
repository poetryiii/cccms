<?php

declare(strict_types=1);

namespace plugin\cccms\support;

/**
 * 出站 URL 校验（SSRF 防护）。
 *
 * ## 适用场景
 * 目标地址**来自后台配置**而不是代码常量时（短信网关、Webhook 回调、升级源…），
 * 能改配置的人就等于拿到了"服务端发起任意请求"的能力。典型滥用：
 *   - `http://127.0.0.1:6379/` 用 GET 打内网 Redis / ES / Docker API；
 *   - `http://169.254.169.254/latest/meta-data/` 读云厂商元数据里的临时凭证;
 *   - `http://10.0.0.5/admin/` 探测内网存活性（盲 SSRF）。
 *
 * ## 校验口径
 *   1. scheme 只允许 http / https（挡 `file://`、`gopher://`、`dict://`）；
 *   2. host 非空，且不命中 `localhost` / `*.local` / `*.internal` / 云元数据域名；
 *   3. **域名必须能解析**，且解析出的每个地址都不能是私有/保留/链路本地地址
 *      （解析失败按拒绝处理 —— 宁可配错报错，也不要放行一个"待定"的目标）。
 *
 * ## 与"内网集成"的矛盾
 * 私有部署常用内网短信网关 / 内网 Webhook。这类部署可显式打开
 * `security.ssrf_allow_private = true`，或对单个场景配置 `allow_private`。
 * 刻意做成**默认关闭 + 显式开关**：放行内网必须是一次有意识的决定，而不是默认行为。
 */
final class UrlGuard
{
    /** 永远拒绝的主机名（含各云厂商元数据端点） */
    private const DENY_HOSTS = [
        'localhost',
        'localhost.localdomain',
        'ip6-localhost',
        'metadata',
        'metadata.google.internal',
        'metadata.goog',
        'instance-data',            // AWS 旧式别名
        '100.100.100.200',          // 阿里云元数据
    ];

    /** 永远拒绝的主机后缀 */
    private const DENY_SUFFIXES = ['.local', '.internal', '.localhost', '.home.arpa'];

    /**
     * 校验出站 URL；不通过抛 ApiException(422)。
     *
     * @param string $url          待校验地址
     * @param string $label        出错时展示的场景名（如"短信网关"），便于运维定位
     * @param bool   $allowPrivate 是否允许指向私有/保留地址（内网网关场景显式打开）
     *
     * @throws ApiException 422 scheme/host 非法、解析失败或命中内网地址
     */
    public static function assertOutbound(string $url, string $label = '目标地址', bool $allowPrivate = false): void
    {
        $url = trim($url);
        if ($url === '') {
            throw new ApiException($label . '未配置', ErrorCode::PARAM_INVALID);
        }

        $parts = parse_url($url);
        if ($parts === false || !isset($parts['scheme'], $parts['host'])) {
            throw new ApiException($label . '格式非法（需为 http(s)://主机/路径）', ErrorCode::PARAM_INVALID);
        }

        $scheme = strtolower((string)$parts['scheme']);
        if ($scheme !== 'http' && $scheme !== 'https') {
            throw new ApiException($label . '协议不被允许（仅支持 http/https）', ErrorCode::PARAM_INVALID);
        }

        $host = strtolower(trim((string)$parts['host'], '[]'));
        if ($host === '') {
            throw new ApiException($label . '缺少主机名', ErrorCode::PARAM_INVALID);
        }
        if (in_array($host, self::DENY_HOSTS, true)) {
            throw new ApiException($label . '指向本地/元数据地址，已拒绝', ErrorCode::PARAM_INVALID);
        }
        foreach (self::DENY_SUFFIXES as $suffix) {
            if (str_ends_with($host, $suffix)) {
                throw new ApiException($label . '指向内部域名（' . $suffix . '），已拒绝', ErrorCode::PARAM_INVALID);
            }
        }

        if ($allowPrivate) {
            return;
        }

        foreach (self::resolve($host) as $ip) {
            if (!self::isPublicIp($ip)) {
                throw new ApiException($label . '解析到内网/保留地址（' . $ip . '），已拒绝', ErrorCode::PARAM_INVALID);
            }
        }
    }

    /**
     * 「校验 + 钉住 DNS + 禁跳转」三合一的 cURL 选项。
     *
     * 只调 `assertOutbound()` 仍有 TOCTOU 缺口：校验时域名解析到公网 IP，
     * 真正发请求时 curl 又解析一次，攻击者用 DNS rebinding 就能把第二次解析换成
     * 127.0.0.1。`CURLOPT_RESOLVE` 把**校验时看到的 IP** 直接钉进 curl 的 DNS 缓存，
     * 让两次解析不可能分叉。
     *
     * 同时在这里统一关掉 302 跟随与协议白名单 —— Alert / SmsSender 两处各写一份
     * 迟早会漏（此前 Alert 连 `assertOutbound()` 都没调）。
     *
     * @return array<int,mixed> 可直接合并进 `curl_setopt_array` 的选项
     */
    public static function curlOptions(string $url, string $label = '目标地址', bool $allowPrivate = false): array
    {
        self::assertOutbound($url, $label, $allowPrivate);

        $parts  = parse_url(trim($url));
        $scheme = strtolower((string)($parts['scheme'] ?? 'https'));
        $host   = strtolower(trim((string)($parts['host'] ?? ''), '[]'));
        $port   = (int)($parts['port'] ?? ($scheme === 'https' ? 443 : 80));

        $pins = [];
        foreach (self::resolve($host) as $ip) {
            $isV6   = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
            $needle = $isV6 ? "[{$host}]:{$port}:[{$ip}]" : "{$host}:{$port}:{$ip}";
            $pins[] = $needle;
        }

        $options = [
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS      => 0,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ];

        if ($pins !== []) {
            $options[CURLOPT_RESOLVE] = $pins;
        }
        if (defined('CURLPROTO_HTTP') && defined('CURLPROTO_HTTPS')) {
            $options[CURLOPT_PROTOCOLS]      = CURLPROTO_HTTP | CURLPROTO_HTTPS;
            $options[CURLOPT_REDIR_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
        }

        return $options;
    }

    /**
     * 解析主机名到 IP 列表（IP 字面量原样返回）。
     *
     * @return string[]
     *
     * @throws ApiException 422 无法解析
     */
    private static function resolve(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }

        $ips = [];

        // A 记录
        $v4 = @gethostbynamel($host);
        if (is_array($v4)) {
            $ips = $v4;
        }

        // AAAA 记录（gethostbynamel 只给 IPv4）
        $records = @dns_get_record($host, DNS_AAAA);
        if (is_array($records)) {
            foreach ($records as $record) {
                if (isset($record['ipv6']) && is_string($record['ipv6']) && $record['ipv6'] !== '') {
                    $ips[] = $record['ipv6'];
                }
            }
        }

        $ips = array_values(array_unique($ips));
        if ($ips === []) {
            // 解析不出来就不要放行：可能是拼错域名，也可能是 DNS rebinding 的第一步
            throw new ApiException('域名无法解析：' . $host, ErrorCode::PARAM_INVALID);
        }

        return $ips;
    }

    /** 是否为公网单播地址（私有/保留/链路本地/回环一律 false） */
    private static function isPublicIp(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        $flags = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
        if (filter_var($ip, FILTER_VALIDATE_IP, $flags) === false) {
            return false;
        }

        // IPv4 映射的 IPv6（::ffff:127.0.0.1）上面已由 NO_RES_RANGE 覆盖大部分，
        // 这里再补一次解析，避免不同 PHP 版本行为差异
        if (str_contains($ip, '::ffff:')) {
            $mapped = substr($ip, strpos($ip, '::ffff:') + 7);
            if (filter_var($mapped, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                return filter_var($mapped, FILTER_VALIDATE_IP, $flags) !== false;
            }
        }

        return true;
    }

    /**
     * 校验单行 HTTP 头（防头注入）：名字只允许 token 字符，值不允许 CR/LF。
     *
     * @throws ApiException 422 头名/头值非法
     */
    public static function assertHeader(string $name, string $value, string $label = '请求头'): void
    {
        if (preg_match('/^[A-Za-z0-9!#$%&\'*+.^_`|~-]+$/', $name) !== 1) {
            throw new ApiException($label . '名称非法：' . $name, ErrorCode::PARAM_INVALID);
        }
        if (strpbrk($value, "\r\n\0") !== false) {
            throw new ApiException($label . '值包含非法字符（CR/LF）', ErrorCode::PARAM_INVALID);
        }
    }
}
