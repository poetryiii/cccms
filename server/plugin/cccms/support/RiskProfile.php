<?php

declare(strict_types=1);

namespace plugin\cccms\support;

/**
 * 设备画像风险评定：把「客户端自报」与「服务端所见」对照，识别代理 / VPN / 伪装 / 换设备。
 *
 * 直接移植 who.1ms.dog 的「伪装检测」方法论，但方向相反：那里是帮用户藏好，
 * 这里把操作员的风险**暴露**出来（防账号共享、代理绕过地域限制、代投识别）。
 *
 * 判定项（与网页一一对应）：
 *   - 时区矛盾：客户端时区 ≠ IP 地理时区（网页的「时区和 IP 对不上」）→ 标黄
 *   - 语言矛盾：浏览器语言国家 ≠ IP 所在国（网页的「语言是另一个国家的」）→ 标黄
 *   - 机房 / 代理 IP：ISP 含 VPN/Proxy/云厂商/IDC 关键词（网页的「机房 IP」）→ 标红
 *   - UA 与平台矛盾：UA 写的系统 ≠ 浏览器自报平台（网页的「UA 和真实系统」）→ 标红
 *
 * 说明：设备交换（同账号多 device_fp）、IP 跨国跳跃这类**跨会话**信号不在这里算
 * （要查历史），放在 `LogLogic::deviceAnalysis()` 的设备/风险分析页里。
 */
final class RiskProfile
{
    /** 风险等级：0 正常 / 1 注意 / 2 高风险 */
    public const OK = 0;
    public const WARN = 1;
    public const HIGH = 2;

    /** 默认代理 / 机房 ISP 关键词（可在 sys_config `log.risk_proxy_keywords` 覆盖） */
    private const DEFAULT_PROXY_KEYWORDS = [
        'VPN', 'Proxy', 'Tor', 'IDC', '数据中心', '机房',
        '阿里云', '腾讯云', '华为云', '天翼云', '移动云', '百度云',
        'AWS', 'Amazon', 'G-Core', 'Google', 'Azure', 'Microsoft',
        'Oracle', 'DigitalOcean', 'Vultr', 'Linode', 'Hetzner', 'Cloudflare',
    ];

    /**
     * @param array<string,mixed> $ctx 必须含：tz_client, lang（首选语言串）,
     *                                  country（服务端国家）, tz_ip（服务端时区）,
     *                                  isp（服务端运营商）, ua（User-Agent）, platform（navigator.platform）
     *
     * @return array{risk_level:int,signals:list<string>,summary:string}
     */
    public static function evaluate(array $ctx): array
    {
        $signals   = [];
        $riskLevel = self::OK;

        $tzClient = trim((string)($ctx['tz_client'] ?? ''));
        $tzIp     = trim((string)($ctx['tz_ip']     ?? ''));
        $country  = trim((string)($ctx['country']    ?? ''));
        $isp      = trim((string)($ctx['isp']        ?? ''));
        $lang     = trim((string)($ctx['lang']       ?? ''));
        $ua       = trim((string)($ctx['ua']         ?? ''));
        $platform = trim((string)($ctx['platform']   ?? ''));

        // 1) 时区矛盾
        if ($tzClient !== '' && $tzIp !== '' && $tzClient !== $tzIp) {
            $signals[] = "时区与IP不符：客户端 {$tzClient} / IP {$tzIp}";
            $riskLevel = max($riskLevel, self::WARN);
        }

        // 2) 语言矛盾
        $clientRegion = GeoIp::regionFromLang($lang);
        $serverRegion = self::isoOfCountry($country);
        if ($clientRegion !== '' && $serverRegion !== '' && $clientRegion !== $serverRegion) {
            $signals[] = "语言与IP国籍不符：浏览器 {$clientRegion} / IP {$serverRegion}";
            $riskLevel = max($riskLevel, self::WARN);
        }

        // 3) 机房 / 代理 IP
        $proxy = $isp !== '' && self::isProxyIsp($isp);
        if ($proxy) {
            $signals[] = "机房/代理出口：{$isp}";
            $riskLevel = max($riskLevel, self::HIGH);
        }

        // 4) UA 与平台矛盾
        $uaOs = self::uaOs($ua);
        $platOs = self::platformOs($platform);
        if ($uaOs !== '' && $platOs !== '' && $uaOs !== $platOs) {
            $signals[] = "UA与平台不符：UA指向 {$uaOs} / 平台 {$platOs}";
            $riskLevel = max($riskLevel, self::HIGH);
        }

        return [
            'risk_level' => $riskLevel,
            'proxy'      => $proxy,
            'signals'    => $signals,
            'summary'    => self::summarize($ctx, $riskLevel, $signals),
        ];
    }

    /** 生成「网站眼里的你」式的人群画像（自然语言段落，标红/标黄由前端按 risk_level 着色） */
    private static function summarize(array $ctx, int $riskLevel, array $signals): string
    {
        $country = trim((string)($ctx['country'] ?? '')) ?: '未知地区';
        $city    = trim((string)($ctx['city'] ?? ''));
        $place   = $city !== '' ? "{$country}{$city}" : $country;
        $uaOs    = self::uaOs(trim((string)($ctx['ua'] ?? ''))) ?: '未知系统';
        $browser = self::browserOf(trim((string)($ctx['ua'] ?? '')));
        $device  = $browser !== '' ? "{$uaOs} + {$browser}" : $uaOs;
        $tz      = trim((string)($ctx['tz_client'] ?? '')) ?: '未知';
        $tzIp    = trim((string)($ctx['tz_ip'] ?? ''));
        $lang    = trim((string)($ctx['lang'] ?? '')) ?: '未知语言';
        $screen  = self::screenLabel($ctx);
        $gpu     = trim((string)($ctx['gpu'] ?? '')) ?: '未知显卡';
        $cores   = (int)($ctx['hardware_concurrency'] ?? 0);

        $head = "从 {$place} 来的操作员，用 {$device}，系统时区 {$tz}"
            . ($tzIp !== '' ? "（IP 时区 {$tzIp}）" : '')
            . "，语言 {$lang}，屏幕 {$screen}，显卡 {$gpu}"
            . ($cores > 0 ? "，{$cores} 线程" : '')
            . "。";

        if ($riskLevel === self::OK) {
            return $head . '未检出明显异常。';
        }

        return $head . '风险：' . implode('；', $signals) . '。';
    }

    /** 从 UA 解析浏览器名与主版本（用于画像里的「Chrome 134」这类描述） */
    public static function browserOf(string $ua): string
    {
        if ($ua === '') {
            return '';
        }
        // 顺序很关键：Edge/Opera/微信 的 UA 里都带 Chrome 字样
        if (preg_match('/MicroMessenger\/([\d.]+)/i', $ua, $m)) {
            return '微信 ' . self::major($m[1]);
        }
        if (preg_match('/Edg(?:e|A|iOS)?\/([\d.]+)/i', $ua, $m)) {
            return 'Edge ' . self::major($m[1]);
        }
        if (preg_match('/OPR\/([\d.]+)/i', $ua, $m)) {
            return 'Opera ' . self::major($m[1]);
        }
        if (preg_match('/Firefox\/([\d.]+)/i', $ua, $m)) {
            return 'Firefox ' . self::major($m[1]);
        }
        if (preg_match('/(?:Chrome|CriOS)\/([\d.]+)/i', $ua, $m)) {
            return 'Chrome ' . self::major($m[1]);
        }
        if (preg_match('/Version\/([\d.]+).*Safari/i', $ua, $m)) {
            return 'Safari ' . self::major($m[1]);
        }

        return '';
    }

    private static function major(string $version): string
    {
        return explode('.', $version)[0] ?? $version;
    }

    private static function screenLabel(array $ctx): string
    {
        $w = (int)($ctx['screen_w'] ?? 0);
        $h = (int)($ctx['screen_h'] ?? 0);
        if ($w > 0 && $h > 0) {
            return "{$w}×{$h}";
        }

        return '未知';
    }

    /** ISP 是否命中代理 / 机房关键词（大小写不敏感） */
    private static function isProxyIsp(string $isp): bool
    {
        $haystack = mb_strtolower($isp);
        foreach (self::proxyKeywords() as $kw) {
            if ($kw !== '' && str_contains($haystack, mb_strtolower($kw))) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private static function proxyKeywords(): array
    {
        $raw = SysConfig::getString('log.risk_proxy_keywords');
        if ($raw === '') {
            return self::DEFAULT_PROXY_KEYWORDS;
        }

        return array_filter(array_map('trim', preg_split('/[\s,，、]+/', $raw) ?: []), static fn ($v) => $v !== '');
    }

    /** 国家（中文）→ ISO 3166-1 alpha-2，用于和浏览器语言国家码比对 */
    private static function isoOfCountry(string $country): string
    {
        return self::COUNTRY_ISO[trim($country)] ?? '';
    }

    private const COUNTRY_ISO = [
        '中国'     => 'CN', '香港' => 'HK', '澳门' => 'MO', '台湾' => 'TW',
        '日本'     => 'JP', '韩国' => 'KR', '朝鲜' => 'KP', '新加坡' => 'SG',
        '马来西亚' => 'MY', '泰国' => 'TH', '越南' => 'VN', '菲律宾' => 'PH',
        '印度尼西亚' => 'ID', '印度' => 'IN', '孟加拉国' => 'BD', '巴基斯坦' => 'PK',
        '哈萨克斯坦' => 'KZ', '蒙古' => 'MN', '俄罗斯' => 'RU', '土耳其' => 'TR',
        '美国'     => 'US', '加拿大' => 'CA', '墨西哥' => 'MX', '巴西' => 'BR',
        '阿根廷'   => 'AR', '英国' => 'GB', '法国' => 'FR', '德国' => 'DE',
        '荷兰'     => 'NL', '西班牙' => 'ES', '意大利' => 'IT', '瑞典' => 'SE',
        '波兰'     => 'PL', '乌克兰' => 'UA', '澳大利亚' => 'AU', '新西兰' => 'NZ',
        '南非'     => 'ZA', '埃及' => 'EG', '尼日利亚' => 'NG', '阿联酋' => 'AE',
        '沙特阿拉伯' => 'SA', '伊朗' => 'IR', '以色列' => 'IL',
    ];

    /** 从 UA 解析操作系统（归一化 token） */
    private static function uaOs(string $ua): string
    {
        if ($ua === '') {
            return '';
        }
        if (stripos($ua, 'windows') !== false) {
            return 'Windows';
        }
        if (stripos($ua, 'android') !== false) {
            return 'Android';
        }
        if (stripos($ua, 'iphone') !== false || stripos($ua, 'ipad') !== false) {
            return 'iOS';
        }
        if (stripos($ua, 'mac os') !== false || stripos($ua, 'macintosh') !== false) {
            return 'macOS';
        }
        if (stripos($ua, 'cros') !== false) {
            return 'ChromeOS';
        }
        if (stripos($ua, 'linux') !== false) {
            return 'Linux';
        }

        return '';
    }

    /** 从 navigator.platform 解析操作系统（归一化 token） */
    private static function platformOs(string $platform): string
    {
        if ($platform === '') {
            return '';
        }
        $p = strtolower($platform);
        if (str_contains($p, 'win')) {
            return 'Windows';
        }
        if (str_contains($p, 'mac') || str_contains($p, 'iphone') || str_contains($p, 'ipad')) {
            return 'macOS';
        }
        if (str_contains($p, 'android')) {
            return 'Android';
        }
        if (str_contains($p, 'linux') || str_contains($p, 'x11')) {
            return 'Linux';
        }
        if (str_contains($p, 'cros')) {
            return 'ChromeOS';
        }

        return '';
    }
}
