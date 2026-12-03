<?php

declare(strict_types=1);

namespace plugin\cccms\support;

/**
 * AWS Signature V4（纯函数，便于单测）。
 *
 * TOS 对象存储 是 S3 兼容协议，鉴权就是一套标准 SigV4：
 * 区别只在 `region`（如 cn-beijing，需去掉端点前缀 tos-）与 `service`（S3 兼容端点的 SigV4 service 固定为 `s3`）；端点须用 S3 兼容域名 tos-s3-<region>.volces.com，原生 tos-<region>.volces.com 不认 SigV4。
 *
 * 这里只实现「计算签名 / 派生密钥 / 拼 Authorization 头 / 生成预签名 query」
 * 这几段**不联网**的逻辑，HTTP 收发交给调用方（TosDriver 等用 Guzzle）。
 *
 * 派生密钥用 AWS 官方示例向量校准。
 */
final class AwsSignatureV4
{
    /** 签名算法固定串 */
    private const ALGORITHM = 'AWS4-HMAC-SHA256';

    /** 单个 HMAC-SHA256 */
    public static function hmac(string $key, string $data): string
    {
        return hash_hmac('sha256', $data, $key, true);
    }

    /**
     * 派生签名密钥（AWS 文档 Task 2）。
     *
     * key = HMAC(HMAC(HMAC(HMAC("AWS4" + secret, date), region), service), "aws4_request")
     *
     * @return string 二进制密钥（非 hex）
     */
    public static function signingKey(string $secret, string $dateStamp, string $region, string $service): string
    {
        $kDate    = self::hmac('AWS4' . $secret, $dateStamp);
        $kRegion  = self::hmac($kDate, $region);
        $kService = self::hmac($kRegion, $service);

        return self::hmac($kService, 'aws4_request');
    }

    /**
     * 构造规范请求（canonical request）。
     *
     * @param  array<string,string> $headers 已规范化的待签名头（小写名 => 值，值已 trim）
     * @param  string               $payloadHash 请求体 sha256 的 hex（或 UNSIGNED-PAYLOAD）
     * @return array{0:string,1:string} [规范请求文本, SignedHeaders（分号分隔、按字典序）]
     */
    public static function canonicalRequest(
        string $method,
        string $uri,
        string $query,
        array $headers,
        string $payloadHash
    ): array {
        $method = strtoupper($method);

        // 头按名字典序排，名字转小写
        $normalized = [];
        foreach ($headers as $name => $value) {
            $normalized[strtolower(trim((string)$name))] = preg_replace('/\s+/', ' ', trim((string)$value));
        }
        ksort($normalized);

        $canonicalHeaders = '';
        $signed           = [];
        foreach ($normalized as $name => $value) {
            $canonicalHeaders .= $name . ':' . $value . "\n";
            $signed[]          = $name;
        }
        $signedHeaders = implode(';', $signed);

        // URI / query 已是「百分号编码后」的形态：S3 要求 path 再 encode 一次相对罕见，
        // TOS 走的是对象 key 已编码的 URL，这里直接采用调用方给的原文（调用方负责编码）。
        return [
            $method . "\n"
            . $uri . "\n"
            . $query . "\n"
            . $canonicalHeaders . "\n"
            . $signedHeaders . "\n"
            . $payloadHash,
            $signedHeaders,
        ];
    }

    /**
     * 拼出待签名字符串（string to sign）。
     */
    public static function stringToSign(
        string $amzDate,
        string $dateStamp,
        string $region,
        string $service,
        string $canonicalRequest
    ): string {
        return self::ALGORITHM . "\n"
            . $amzDate . "\n"
            . $dateStamp . '/' . $region . '/' . $service . '/aws4_request' . "\n"
            . hash('sha256', $canonicalRequest);
    }

    /**
     * 计算完整签名（hex）。
     */
    public static function signature(
        string $secret,
        string $amzDate,
        string $dateStamp,
        string $region,
        string $service,
        string $canonicalRequest
    ): string {
        $signingKey = self::signingKey($secret, $dateStamp, $region, $service);

        return hash_hmac('sha256', self::stringToSign($amzDate, $dateStamp, $region, $service, $canonicalRequest), $signingKey);
    }

    /**
     * 生成 Authorization 头值。
     *
     * @param  array<string,string> $signedHeaders 参与签名的头（含 host / x-amz-date / x-amz-content-sha256 等）
     * @param  string               $payloadHash   请求体 sha256 hex 或 UNSIGNED-PAYLOAD
     */
    public static function authorizationHeader(
        string $accessKey,
        string $secret,
        string $region,
        string $service,
        string $amzDate,
        string $method,
        string $uri,
        string $query,
        array $signedHeaders,
        string $payloadHash
    ): string {
        $dateStamp             = substr($amzDate, 0, 8);
        [$canonical, $signed] = self::canonicalRequest($method, $uri, $query, $signedHeaders, $payloadHash);
        $signature             = self::signature($secret, $amzDate, $dateStamp, $region, $service, $canonical);
        $scope                 = $dateStamp . '/' . $region . '/' . $service . '/aws4_request';

        return self::ALGORITHM
            . ' Credential=' . $accessKey . '/' . $scope
            . ', SignedHeaders=' . $signed
            . ', Signature=' . $signature;
    }

    /**
     * 生成预签名 query 参数（X-Amz-*）。
     *
     * 桶不开公读时，用这里的签名 query 拼成临时可访问 URL；浏览器直传也走这里（`$method = 'PUT'`）。
     *
     * @param  string             $host 对象所在 Host（如 poetry.tos-cn-beijing.volces.com），$uri 只传路径
     * @param  string             $method 预签名允许的方法。必须与调用方真正发出的方法一致：
     *                                   TOS 把方法签进了 canonical request，填错就是 403。
     * @return array<string,string> 可直接 http_build_query 的键值
     */
    public static function presignQuery(
        string $accessKey,
        string $secret,
        string $region,
        string $service,
        string $amzDate,
        string $host,
        string $uri,
        string $query,
        string $payloadHash,
        string $expires = '3600',
        string $method = 'GET'
    ): array {
        $dateStamp = substr($amzDate, 0, 8);
        $signedHeaders = 'host';

        // 预签名：把待签头以 X-Amz-* query 形式带出，SignedHeaders 只声明 host
        $base = [
            'X-Amz-Algorithm'      => self::ALGORITHM,
            'X-Amz-Credential'     => $accessKey . '/' . $dateStamp . '/' . $region . '/' . $service . '/aws4_request',
            'X-Amz-Date'           => $amzDate,
            'X-Amz-Expires'        => $expires,
            'X-Amz-SignedHeaders'  => $signedHeaders,
        ];

        // 规范请求里的 query 必须包含 X-Amz-* 与原始 query（按字典序）
        $allQuery = $base;
        if ($query !== '') {
            parse_str($query, $extra);
            foreach ($extra as $k => $v) {
                $allQuery[$k] = $v;
            }
        }
        ksort($allQuery);
        $canonicalQuery = http_build_query($allQuery, '', '&', PHP_QUERY_RFC3986);

        $hostHeader = ['host' => $host];
        [$canonical] = self::canonicalRequest(strtoupper($method), $uri, $canonicalQuery, $hostHeader, $payloadHash);
        $sig = self::signature($secret, $amzDate, $dateStamp, $region, $service, $canonical);

        $base['X-Amz-Signature'] = $sig;

        return $base;
    }
}
