<?php

declare(strict_types=1);

namespace plugin\cccms\support\Upgrade;

use plugin\cccms\support\ApiException;
use plugin\cccms\support\Upgrade\GitClient;

/**
 * 凭据脱敏与「连不上同步源」的自检。
 *
 * 两条硬规则：
 *   1. 任何回显 URL 的地方都必须过 `maskCredentials()` —— 异常信息会进日志、进页面，
 *      令牌一旦回显就等于泄露；`git@host:path` 这种 SSH 写法不能被误伤。
 *   2. 失败路径才做网络自检（匿名 / 带凭据各探一次），用来区分「需要认证」「凭据被拒」
 *      「本机 IP 被挡」「网络不通」——正常同步绝不额外发请求。
 */
final class Credentials
{
    /**
     * 去掉 URL 里的凭据：`https://user:token@host/...` → `https://***@host/...`。
     *
     * 接口响应 / 异常信息里回显 URL 前都要过这一层，避免令牌泄露（不误伤 `git@host:path`）。
     */
    public static function maskCredentials(string $text): string
    {
        return self::replaceCredentials($text, '***');
    }

    /** 去掉 URL 里的凭据（探测「匿名可达性」时用） */
    private static function stripCredentials(string $url): string
    {
        return self::replaceCredentials($url, '');
    }

    /** 替换 URL 的 userinfo 段（`://` 之后、`@` 之前），不会误伤 `git@host:path` 这类写法 */
    private static function replaceCredentials(string $text, string $replacement): string
    {
        return (string)preg_replace('~(?<=://)[^/@\s]+(?=@)~', $replacement, $text);
    }

    /** 认证类失败的补充提示：说明该源怎么配凭据（私有仓库/需登录的源） */
    public static function authHint(string $err, string $source = ''): string
    {
        $needle = '/could not read Username|terminal prompts disabled|Authentication failed|'
            . 'Permission denied|Invalid username|HTTP 401/i';
        if (preg_match($needle, $err) !== 1) {
            return '';
        }

        $name = $source !== '' ? '「' . $source . '」' : '';
        // 内置源各自对应一个 .env 键（自定义源由使用者在 config 里写死 URL，不给具体键名）
        $envKey = in_array($source, ['gitee', 'github'], true) ? 'CCCMS_UPGRADE_URL_' . strtoupper($source) : '';

        return '（该同步源' . $name . '要求登录：在 server/.env 里给 '
            . ($envKey !== '' ? $envKey : '该源') . ' 配置带令牌的 URL'
            . '（形如 https://<账号>:<令牌>@gitee.com/<owner>/<repo>.git），'
            . '或改用 SSH 部署公钥，或在页面上切换其它同步源）';
    }

    /** 失败自检：把「本机到同步源的真实状况」写进报错（只在失败路径调用，正常同步不走） */
    public static function selfCheck(string $url): string
    {
        $parts = [];

        $status = self::probeStatus($url);
        if ($status !== '') {
            $parts[] = $status;
        }

        $version = GitClient::version();
        if ($version !== '') {
            $parts[] = version_compare($version, '2.3.0', '<')
                ? 'git ' . $version . '（早于 2.3，不支持禁用交互提示）'
                : 'git ' . $version;
        }

        return $parts === [] ? '' : '；自检：' . implode('，', $parts);
    }

    /**
     * 探一次同步源的 HTTP 状态（只读）：匿名 / 带凭据各一次。
     *
     * 用来区分「地址需要认证」「凭据被拒」「本机 IP 被挡」「网络不通」四类问题。
     */
    private static function probeStatus(string $url): string
    {
        if (preg_match('~^https?://~i', $url) !== 1) {
            return '';
        }
        if (!filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOL)) {
            return '';
        }

        // 探两次：不带凭据 / 带凭据。两者合起来才能区分问题类型 ——
        //   匿名 401 + 带凭据 200 → 正常；匿名 401 + 带凭据 403 → 凭据被拒（令牌 / 账号 / 权限）；
        //   两者都 403 → 本机 IP 被挡；都拿不到 → 网络 / 代理问题。
        $plain  = self::endpointStatus(self::stripCredentials($url));
        $authed = self::endpointStatus($url);

        if ($plain === '' || $authed === '') {
            return '访问该地址无响应（网络 / 代理问题？）';
        }

        if ($plain === $authed) {
            return '访问该地址返回 HTTP ' . $plain
                . (self::stripCredentials($url) !== $url ? '（匿名与带凭据结果一致，凭据未被接受）' : '');
        }

        $text = '访问该地址匿名 HTTP ' . $plain . '、带凭据 HTTP ' . $authed;

        // 这组组合的含义很明确：登录成功了，但**这个仓库不给该账号访问**
        if ($plain === '401' && $authed === '403') {
            $text .= '（已登录但无该仓库权限：仓库可能是私有、账号未完成实名认证，或该账号不是仓库成员）';
        }

        return $text;
    }

    /** 请求同步源的 git 端点，返回状态码（拿不到返回空串） */
    private static function endpointStatus(string $url): string
    {
        $context = stream_context_create([
            'http' => ['method' => 'GET', 'timeout' => 5, 'ignore_errors' => true],
        ]);

        @file_get_contents(rtrim($url, '/') . '/info/refs?service=git-upload-pack', false, $context);

        // 响应头由 file_get_contents 写在调用作用域的同名变量里；取最后一次（跟随重定向后的）
        $status = '';
        foreach ($http_response_header as $line) {
            if (preg_match('~^HTTP/\S+\s+(\d{3})~', (string) $line, $match) === 1) {
                $status = $match[1];
            }
        }

        return $status;
    }
}
