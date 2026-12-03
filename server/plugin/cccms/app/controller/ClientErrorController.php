<?php

declare(strict_types=1);

namespace plugin\cccms\app\controller;

use plugin\cccms\basic\BaseController;
use plugin\cccms\support\attribute\NoLogin;
use plugin\cccms\support\attribute\Restrict;
use support\Log;
use Webman\Http\Request;
use Webman\Http\Response;

/**
 * 前端异常上报。
 *
 * ## 为什么后端要收这个
 *
 * 后台是长期驻留系统，一个未捕获的渲染异常会让整块页面变空白。没有上报时，
 * 运维拿到的只有"打不开"三个字，而后端精心维护的 `trace_id` / `action_id` / `session_id`
 * 在链路的第一跳（浏览器）就断了。
 *
 * ## 为什么是 `#[NoLogin]`
 *
 * 登录页本身也可能白屏（配置拉取失败、i18n 缺失），此时还没有令牌。
 * 匿名可写看起来危险，因此做了三件事：
 *   1. 只写日志，不写业务表，不返回任何服务器信息；
 *   2. 字段全部限长并做字符过滤（防止把日志文件当存储用）；
 *   3. 走全局 `RateLimit`（按 IP 计数），配合 Nginx 层限流。
 *
 * 日志落在独立 channel `client`（按天轮转 7 份），与业务日志分开，便于单独采集。
 */
class ClientErrorController extends BaseController
{
    /** 单字段上限：一条前端异常足够用，超出说明调用方在滥用 */
    private const MAX_MESSAGE = 500;

    private const MAX_STACK = 4000;

    /** 关联字段：只允许字母数字与 . _ -（与日志表的 ID 口径一致） */
    private const ID_PATTERN = '/^[A-Za-z0-9._-]{1,64}$/';

    #[NoLogin]
    #[Restrict(methods: ['POST'], fields: ['message', 'info', 'url', 'stack', 'buildId'])]
    public function report(Request $request): Response
    {
        $message = self::clip((string)$request->post('message', ''), self::MAX_MESSAGE);
        if ($message === '') {
            // 空上报直接丢弃：返回成功，避免前端因为上报失败而递归报错
            return $this->ok(null);
        }

        try {
            Log::channel('client')->warning(json_encode([
                'message'    => $message,
                'info'       => self::clip((string)$request->post('info', ''), 120),
                'url'        => self::clip((string)$request->post('url', ''), 500),
                'stack'      => self::clip((string)$request->post('stack', ''), self::MAX_STACK),
                'build_id'   => self::id((string)$request->post('buildId', '')),
                'session_id' => self::id((string)($request->sessionId ?? '')),
                'user_agent' => self::clip((string)$request->header('User-Agent', ''), 255),
                'ip'         => (string)($request->getRealIp() ?: '-'),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        } catch (\Throwable) {
            // 上报失败不能反过来影响页面：吞掉异常，返回成功
        }

        return $this->ok(null);
    }

    private static function clip(string $value, int $limit): string
    {
        // 去掉控制字符：日志按行采集，换行会把一条记录拆成两条
        $value = (string)preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value);

        return mb_substr(trim($value), 0, $limit);
    }

    private static function id(string $value): string
    {
        return preg_match(self::ID_PATTERN, $value) === 1 ? $value : '';
    }
}
