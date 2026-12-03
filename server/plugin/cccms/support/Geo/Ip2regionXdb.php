<?php

declare(strict_types=1);

namespace plugin\cccms\support\Geo;

/**
 * ip2region xdb 离线读取器（纯 PHP，无外部依赖）。
 *
 * 只实现「内存检索」一种模式：首次调用把整个 .xdb 读进内存（几 MB，一次性），
 * 之后每个 IP 在内存里顺序走过「该首字节桶」内的分段记录做匹配。
 *
 * 为什么用「顺序走桶」而不是照搬官方二进制二分：官方二分是按字节偏移二分，
 * 而分段记录是变长的（每条 `ipStart(4)+ipEnd(4)+len(2)+data(len)`），字节偏移中点
 * 并不落在记录边界上，盲写极易错配。顺序走桶虽然单次 O(n)，但：
 *   1. 只在同一首字节桶内走（平均几千条，最坏几万条），单次请求内只查一次；
 *   2. 同进程内按 IP 缓存结果，正常流量下几乎不重复查；
 *   3. 比引入 composer 依赖 + 下载二进制库更轻、更可控。
 *
 * 数据文件：从 https://github.com/lionsoul2014/ip2region 下载 `ip2region.xdb`，
 * 放到项目固定的 `runtime/geo/ip2region.xdb`。这是**内置路径**，不提供后台配置项：
 * 路径一旦可配，就能被指向任意文件（本地文件读取面），且换库后所有地理/风险判定
 * 会静默改变。文件缺失 / 解析失败时 `locate()` 返回空数组，调用方降级处理，绝不抛错。
 */
final class Ip2regionXdb
{
    /** 单进程内复用：文件内容 + 已查过的 IP 结果 */
    private static ?string $data = null;

    /**
     * 进程内结果缓存。
     *
     * 必须有上限：来源 IP 是外部输入，常驻进程里按 IP 无界缓存就是一条缓慢的内存泄漏
     * （攻击者刷不同的 XFF 即可放大）。到顶整体清空，比 LRU 简单且足够——地理库查询本身
     * 是毫秒级，缓存只是省重复查。
     *
     * @var array<string,array{country:string,region:string,province:string,city:string,isp:string}>
     */
    private static array $cache = [];

    /** 结果缓存条数上限 */
    private const CACHE_MAX = 2000;

    private static bool $loaded = false;

    /**
     * 查询 IP 的地理 / 运营商信息。
     *
     * @return array{country:string,region:string,province:string,city:string,isp:string} 全空表示未命中
     */
    public static function locate(string $ip): array
    {
        $empty = ['country' => '', 'region' => '', 'province' => '', 'city' => '', 'isp' => ''];

        $ipInt = self::inetAton($ip);
        if ($ipInt === null) {
            return $empty;
        }

        if (isset(self::$cache[$ip])) {
            return self::$cache[$ip];
        }

        try {
            $data  = self::load();
            $result = self::search($data, $ipInt);
        } catch (\Throwable) {
            $result = $empty;
        }

        // 命中与否都缓存，避免同一 IP 反复走文件
        if (count(self::$cache) >= self::CACHE_MAX) {
            self::$cache = [];
        }
        self::$cache[$ip] = $result;

        return $result;
    }

    /**
     * 载入 xdb 到内存（仅一次）。
     *
     * @throws \RuntimeException 文件不可读
     */
    private static function load(): string
    {
        if (self::$loaded && self::$data !== null) {
            return self::$data;
        }

        $path = self::resolvePath();
        if ($path === '' || !is_file($path) || !is_readable($path)) {
            throw new \RuntimeException('ip2region.xdb not found: ' . $path);
        }

        $content = file_get_contents($path);
        if ($content === false || strlen($content) < 16) {
            throw new \RuntimeException('ip2region.xdb is empty or too small');
        }

        self::$data   = $content;
        self::$loaded = true;

        return $content;
    }

    /** 在已载入的内存数据里检索（不落盘、不抛错） */
    private static function search(string $data, int $ipInt): array
    {
        $empty = ['country' => '', 'region' => '', 'province' => '', 'city' => '', 'isp' => ''];

        $len = strlen($data);
        if ($len < 16) {
            return $empty;
        }

        // 头部 8 字节：vectorIndexStart / vectorIndexEnd（绝对偏移）
        $viStart = self::le32($data, 0);
        $viEnd   = self::le32($data, 4);
        if ($viStart <= 0 || $viEnd <= $viStart || $viEnd > $len) {
            return $empty;
        }

        $first = ($ipInt >> 24) & 0xFF;
        $entryOff = $viStart + $first * 8;
        if ($entryOff + 8 > $viEnd) {
            return $empty;
        }

        // 该首字节桶在分段数据区的起止（绝对偏移）
        $bucketStart = self::le32($data, $entryOff);
        $bucketEnd   = self::le32($data, $entryOff + 4);
        if ($bucketStart <= 0 || $bucketEnd <= $bucketStart || $bucketEnd > $len) {
            return $empty;
        }

        // 顺序走过桶内每条记录，按 ipStart/ipEnd 命中
        $guard = 0;
        $p = $bucketStart;
        while ($p + 10 <= $bucketEnd) {
            if (++$guard > 200000) {
                break;
            }
            $ipStart = self::le32($data, $p);
            $ipEnd   = self::le32($data, $p + 4);
            $dataLen = self::le16($data, $p + 8);
            $recordEnd = $p + 10 + $dataLen;
            if ($recordEnd > $bucketEnd || $dataLen <= 0) {
                break;
            }
            if ($ipInt >= $ipStart && $ipInt <= $ipEnd) {
                $raw = substr($data, $p + 10, $dataLen);
                if ($raw === false) {
                    return $empty;
                }

                return self::parseRegion($raw);
            }
            $p = $recordEnd;
        }

        return $empty;
    }

    /**
     * 解析 region 串：格式 `国家|区域|省份|城市|运营商`，空字段写作 `0`。
     */
    private static function parseRegion(string $raw): array
    {
        $parts = explode('|', $raw);
        $pick  = static fn (int $i): string => isset($parts[$i]) && $parts[$i] !== '' && $parts[$i] !== '0'
            ? $parts[$i]
            : '';

        return [
            'country'   => $pick(0),
            'region'    => $pick(1),
            'province'  => $pick(2),
            'city'      => $pick(3),
            'isp'       => $pick(4),
        ];
    }

    /** IPv4 → 无符号 32 位整数；仅支持 IPv4（ip2region 标准库是 IPv4），IPv6 返回 null */
    private static function inetAton(string $ip): ?int
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return null;
        }
        $packed = inet_pton($ip);
        if ($packed === false || strlen($packed) !== 4) {
            return null;
        }
        $n = unpack('N', $packed);

        return isset($n[1]) ? (int)$n[1] : null;
    }

    private static function le32(string $data, int $off): int
    {
        $n = unpack('V', substr($data, $off, 4));

        return isset($n[1]) ? (int)$n[1] : 0;
    }

    private static function le16(string $data, int $off): int
    {
        $n = unpack('v', substr($data, $off, 2));

        return isset($n[1]) ? (int)$n[1] : 0;
    }

    /** 内置数据文件路径：固定拼到项目根，不接受任何外部输入 */
    private static function resolvePath(): string
    {
        $relative = 'runtime/geo/ip2region.xdb';
        $base = function_exists('base_path') ? base_path() : (getcwd() ?: '');
        if ($base === '') {
            return $relative;
        }

        return rtrim($base, '/\\') . '/' . $relative;
    }
}
