<?php

declare(strict_types=1);

namespace plugin\cccms\support;

use plugin\cccms\support\Geo\Ip2regionXdb;

/**
 * 服务端地理富化：把「客户端真实 IP」换算成国家 / 运营商(ISP) / 时区。
 *
 * 借鉴 who.1ms.dog 的「服务器看到的」那一栏——IP 地理 + ASN/ISP 是识别
 * 机房 / 代理 / VPN 的关键（它抓你那条「G-Core Labs 机房」本质就是 ISP/ASN 判断）。
 *
 * 数据源用 ip2region（离线 .xdb，详见 {@see Ip2regionXdb}），不依赖任何外部 API，
 * 不会把操作员 IP 发出去。文件缺失或解析失败时全部返回空串，调用方据此降级。
 */
final class GeoIp
{
    /** 国家（中文，来自 ip2region 的 country 字段）→ IANA 时区。 */
    private const COUNTRY_TZ = [
        '中国'     => 'Asia/Shanghai',
        '香港'     => 'Asia/Hong_Kong',
        '澳门'     => 'Asia/Macau',
        '台湾'     => 'Asia/Taipei',
        '日本'     => 'Asia/Tokyo',
        '韩国'     => 'Asia/Seoul',
        '朝鲜'     => 'Asia/Pyongyang',
        '新加坡'   => 'Asia/Singapore',
        '马来西亚' => 'Asia/Kuala_Lumpur',
        '泰国'     => 'Asia/Bangkok',
        '越南'     => 'Asia/Ho_Chi_Minh',
        '菲律宾'   => 'Asia/Manila',
        '印度尼西亚' => 'Asia/Jakarta',
        '印度'     => 'Asia/Kolkata',
        '孟加拉国' => 'Asia/Dhaka',
        '巴基斯坦' => 'Asia/Karachi',
        '哈萨克斯坦' => 'Asia/Almaty',
        '蒙古'     => 'Asia/Ulaanbaatar',
        '俄罗斯'   => 'Europe/Moscow',
        '土耳其'   => 'Europe/Istanbul',
        '美国'     => 'America/New_York',
        '加拿大'   => 'America/Toronto',
        '墨西哥'   => 'America/Mexico_City',
        '巴西'     => 'America/Sao_Paulo',
        '阿根廷'   => 'America/Argentina/Buenos_Aires',
        '英国'     => 'Europe/London',
        '法国'     => 'Europe/Paris',
        '德国'     => 'Europe/Berlin',
        '荷兰'     => 'Europe/Amsterdam',
        '西班牙'   => 'Europe/Madrid',
        '意大利'   => 'Europe/Rome',
        '瑞典'     => 'Europe/Stockholm',
        '波兰'     => 'Europe/Warsaw',
        '乌克兰'   => 'Europe/Kyiv',
        '澳大利亚' => 'Australia/Sydney',
        '新西兰'   => 'Pacific/Auckland',
        '南非'     => 'Africa/Johannesburg',
        '埃及'     => 'Africa/Cairo',
        '尼日利亚' => 'Africa/Lagos',
        '阿联酋'   => 'Asia/Dubai',
        '沙特阿拉伯' => 'Asia/Riyadh',
        '伊朗'     => 'Asia/Tehran',
        '以色列'   => 'Asia/Jerusalem',
    ];

    /**
     * 查询 IP 的地理 / 运营商信息。
     *
     * @return array{country:string,province:string,city:string,isp:string,tz_ip:string}
     */
    public static function locate(string $ip): array
    {
        $empty = ['country' => '', 'province' => '', 'city' => '', 'isp' => '', 'tz_ip' => ''];

        $ip = trim($ip);
        if ($ip === '' || !filter_var($ip, FILTER_VALIDATE_IP)) {
            return $empty;
        }

        try {
            $r = Ip2regionXdb::locate($ip);
        } catch (\Throwable) {
            return $empty;
        }

        $country = $r['country'] ?? '';
        $tzIp    = $country !== '' ? self::tzOfCountry($country) : '';

        return [
            'country' => $country,
            'province' => $r['province'] ?? '',
            'city'     => $r['city'] ?? '',
            'isp'      => $r['isp'] ?? '',
            'tz_ip'    => $tzIp,
        ];
    }

    /** 国家（中文）→ IANA 时区，未知返回空串（调用方据此跳过时区比对） */
    public static function tzOfCountry(string $country): string
    {
        return self::COUNTRY_TZ[trim($country)] ?? '';
    }

    /**
     * 从 `Accept-Language` / `navigator.languages` 里取「国家/地区」推断。
     *
     * 例：`zh-CN` → `CN`，`en-US` → `US`，`pt-BR` → `BR`。拿不到返回空串。
     */
    public static function regionFromLang(string $lang): string
    {
        if (!preg_match('/[a-zA-Z]{2}-([A-Za-z]{2,3})/', $lang, $m)) {
            return '';
        }

        return strtoupper($m[1]);
    }
}
