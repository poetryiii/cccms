<?php

declare(strict_types=1);

namespace plugin\cccms\app\middleware;

use plugin\cccms\support\ClientIp;
use plugin\cccms\support\GeoIp;
use plugin\cccms\support\RiskProfile;
use plugin\cccms\support\SysConfig;
use support\Log;
use think\facade\Db;
use Throwable;
use Webman\Http\Request;
use Webman\Http\Response;
use Webman\MiddlewareInterface;

/**
 * 客户端设备画像中间件：把「网站眼里的你」那一套搬进操作日志。
 *
 * 流程（挂在 Tracing → Cors 之后、OperationLog 之前）：
 *   1. 从 `X-Client-Profile` 头取出前端一次算好的指纹（base64 JSON），只保留已知字段；
 *   2. 服务端用真实 IP 做地理富化（GeoIp：国家 / 运营商 / 时区），与客户端自报对照；
 *   3. RiskProfile 算出风险等级与「伪装」信号；
 *   4. 把富化后的画像挂到 `$request->clientProfile`，供 OperationLog 落库；
 *   5. 每会话（session_id）首次请求时，把完整画像写进 `sys_log_client`（一次会话一行）。
 *
 * 任意一步失败都降级：拿不到画像就不写、不阻断业务（设备画像只是审计增强）。
 */
class ClientProfile implements MiddlewareInterface
{
    /** 一次性算出、会话内复用的画像挂在这里 */
    private const ATTR = 'clientProfile';

    /** 已写入 sys_log_client 的会话（进程内缓存，避免每请求 upsert） */
    private static array $persisted = [];

    /** 会话缓存上限：超出后丢弃最旧的，避免长驻 worker 内存无界增长 */
    private const PERSIST_CACHE = 2000;

    public function process(Request $request, callable $handler): Response
    {
        if (!SysConfig::getBool('log.capture_client_profile', true)) {
            return $handler($request);
        }

        try {
            $profile = $this->build($request);
        } catch (Throwable $e) {
            Log::warning('client profile build failed: ' . $e->getMessage());

            return $handler($request);
        }

        if ($profile !== null) {
            $request->{self::ATTR} = $profile;
            $this->persist($request, $profile);
        }

        return $handler($request);
    }

    /** 解析 + 富化；无任何可用信息时返回 null */
    private function build(Request $request): ?array
    {
        $raw = $request->header('x-client-profile', '');
        if (!is_string($raw) || $raw === '') {
            return null;
        }

        $json = base64_decode($raw, true);
        if ($json === false) {
            return null;
        }
        $data = json_decode($json, true);
        if (!is_array($data)) {
            return null;
        }

        $c = $this->sanitize($data);

        $ip = ClientIp::resolve($request);
        $geo = $ip !== '' ? GeoIp::locate($ip) : ['country' => '', 'province' => '', 'city' => '', 'isp' => '', 'tz_ip' => ''];

        $ua       = $c['ua'];
        $platform = $c['platform'];
        $risk     = RiskProfile::evaluate([
            'tz_client'  => $c['tz'],
            'tz_ip'      => $geo['tz_ip'],
            'country'    => $geo['country'],
            'province'   => $geo['province'],
            'city'       => $geo['city'],
            'isp'        => $geo['isp'],
            'lang'       => $c['lang'],
            'ua'         => $ua,
            'platform'   => $platform,
            'gpu'        => $c['gpu'],
            'screen_w'   => $c['screen_w'],
            'screen_h'   => $c['screen_h'],
            'hardware_concurrency' => $c['hardware_concurrency'],
        ]);

        // device_fp 服务端算：由稳定的硬件信号派生，避免前端每请求伪造
        $deviceFp = $this->deviceFp($c);

        return [
            'device_fp'   => $deviceFp,
            'tz_client'   => $c['tz'],
            'tz_ip'       => $geo['tz_ip'],
            'lang'        => $c['lang'],
            'country'     => $geo['country'],
            'province'    => $geo['province'],
            'city'        => $geo['city'],
            'isp'         => $geo['isp'],
            'ua'          => $ua,
            'platform'    => $platform,
            'screen'      => $c['screen_w'] > 0 && $c['screen_h'] > 0
                ? "{$c['screen_w']}×{$c['screen_h']}" . ($c['dpr'] > 0 ? "@{$c['dpr']}" : '')
                : '',
            'gpu'         => $c['gpu'],
            'hardware_concurrency' => $c['hardware_concurrency'],
            'webgl_hash'  => $c['webgl_hash'],
            'canvas_hash' => $c['canvas_hash'],
            'fonts_hash'  => $c['fonts_hash'],
            'risk_level'  => $risk['risk_level'],
            'proxy'       => $risk['proxy'],
            'signals'     => $risk['signals'],
            'summary'     => $risk['summary'],
            'raw'         => $c, // 详情抽屉用：屏幕/色深/触控/深浅色/自动化等明细
        ];
    }

    /**
     * 只保留已知字段并裁剪长度，避免任意 JSON 进库。
     *
     * @return array<string,mixed>
     */
    private function sanitize(array $data): array
    {
        $str = static fn ($k, int $len): string => mb_substr((string)($data[$k] ?? ''), 0, $len);
        $int = static fn ($k): int => is_numeric($data[$k] ?? null) ? (int)$data[$k] : 0;

        $langs = $data['langs'] ?? [];
        $lang  = is_array($langs) && isset($langs[0]) ? (string)$langs[0] : $str('lang', 32);

        return [
            'tz'                  => $str('tz', 32),
            'lang'                => $lang,
            'platform'            => $str('platform', 64),
            'ua'                  => $str('ua', 255),
            'screen_w'            => $int('screen_w'),
            'screen_h'            => $int('screen_h'),
            'dpr'                 => $int('dpr'),
            'color_depth'         => $int('color_depth'),
            'hardware_concurrency' => $int('hardware_concurrency'),
            'device_memory'       => $int('device_memory'),
            'touch'               => $int('touch'),
            'color_scheme'        => $str('color_scheme', 16),
            'webdriver'           => !empty($data['webdriver']),
            'gpu'                 => $str('gpu', 128),
            'webgl_hash'          => $str('webgl_hash', 64),
            'canvas_hash'         => $str('canvas_hash', 64),
            'fonts_hash'          => $str('fonts_hash', 64),
        ];
    }

    /** 由稳定硬件信号派生设备指纹（跨请求 / 跨页面一致，前端无法逐请求伪造） */
    private function deviceFp(array $c): string
    {
        $source = implode('|', [
            $c['webgl_hash'],
            $c['canvas_hash'],
            $c['fonts_hash'],
            "{$c['screen_w']}x{$c['screen_h']}",
            $c['dpr'],
            $c['color_depth'],
            $c['hardware_concurrency'],
            $c['platform'],
        ]);

        return hash('sha256', $source);
    }

    /**
     * 每会话写一行到 `sys_log_client`（INSERT IGNORE + session_id 唯一键，天然幂等）。
     *
     * 画像只在会话首次请求写入；之后同会话的请求复用这一行，不重复落库。
     */
    private function persist(Request $request, array $profile): void
    {
        $sessionId = (string)($request->sessionId ?? '');
        if ($sessionId === '') {
            return;
        }

        // 同进程内同一会话只写一次：sys_log_client 是「一次会话一行」，
        // 每个请求都 upsert 是纯浪费（长驻 worker 下会话内会命中缓存，不再重复写）
        if (isset(self::$persisted[$sessionId])) {
            return;
        }
        self::$persisted[$sessionId] = true;
        if (count(self::$persisted) > self::PERSIST_CACHE) {
            self::$persisted = array_slice(self::$persisted, -self::PERSIST_CACHE, null, true);
        }

        try {
            $now = date('Y-m-d H:i:s');
            // 幂等写入：session_id 唯一键冲突时 ON DUPLICATE KEY UPDATE id=id（等价 IGNORE），
            // 同会话首个请求写入后，后续请求不再改动这一行
            Db::name('log_client')
                ->duplicate(['id' => new \think\db\Raw('`id`')])
                ->insertAll([[
                    'session_id'           => $sessionId,
                    'user_id'              => $request->user?->id ?? 0,
                    'device_fp'            => $profile['device_fp'],
                    'ip'                   => ClientIp::resolve($request),
                    'ua'                   => $profile['ua'],
                    'tz_client'            => $profile['tz_client'],
                    'tz_ip'                => $profile['tz_ip'],
                    'lang'                 => $profile['lang'],
                    'country'              => $profile['country'],
                    'isp'                  => $profile['isp'],
                    'gpu'                  => $profile['gpu'],
                    'screen'               => $profile['screen'],
                    'hardware_concurrency' => $profile['hardware_concurrency'],
                    'webgl_hash'           => $profile['webgl_hash'],
                    'canvas_hash'          => $profile['canvas_hash'],
                    'fonts_hash'           => $profile['fonts_hash'],
                    'client'               => json_encode([
                        'detail'  => $profile['raw'],
                        'signals' => $profile['signals'],
                        'summary' => $profile['summary'],
                        'geo'     => [
                            'country'  => $profile['country'],
                            'province' => $profile['province'],
                            'city'     => $profile['city'],
                            'isp'      => $profile['isp'],
                            'tz_ip'    => $profile['tz_ip'],
                        ],
                    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'proxy_flag'           => $profile['proxy'] ? 1 : 0,
                    'risk_level'           => $profile['risk_level'],
                    'create_time'          => $now,
                ]]);
        } catch (Throwable $e) {
            // 画像持久化失败不影响主流程（详情抽屉拿不到画像而已）
            Log::warning('client profile persist failed: ' . $e->getMessage());
        }
    }
}
