<?php

declare(strict_types=1);

/**
 * This file is part of webman.
 *
 * Licensed under The MIT License
 * For full copyright and license information, please see the MIT-LICENSE.txt
 * Redistributions of files must retain the above copyright notice.
 *
 * @author    walkor<walkor@workerman.net>
 * @copyright walkor<walkor@workerman.net>
 * @link      http://www.workerman.net/
 * @license   http://www.opensource.org/licenses/mit-license.php MIT License
 */

namespace support;

use plugin\cccms\support\UserContext;

/**
 * Class Request
 * @package support
 *
 * @property UserContext|null $user   当前登录用户上下文（CheckLogin 注入）
 * @property string           $encode 本次响应编码（ResponseEncode 注入）
 */
class Request extends \Webman\Http\Request
{
    /** @var UserContext|null */
    public ?UserContext $user = null;

    /** @var string */
    public string $encode = 'json';

    /*
     * 请求级关联 ID（Tracing / Cors / CheckLogin 注入）。
     *
     * 以前是动态属性（`$request->traceId` 凭空出现），静态分析看不见、IDE 不补全，
     * 重构时很容易拼错成 `traceid` 而静默拿到 null。这里正式声明，口径写在注释里：
     */

    /** 链路 ID：W3C 32 位小写 16 进制，与 `sys_log.trace_id`（varchar 32）同宽 */
    public string $traceId = '';

    /** 本次请求的根 span id（16 位小写 16 进制） */
    public string $spanId = '';

    /** 是否被采样（false 时仍生成 trace_id，只是不导出 span） */
    public bool $traceSampled = false;

    /** 一次用户操作（前端 X-Action-Id 传入） */
    public string $actionId = '';

    /** 一次页面会话（前端 X-Session-Id 传入） */
    public string $sessionId = '';

    /** 当前令牌的 jti（CheckLogin 注入，登出 / 在线列表要用） */
    public string $jti = '';
}
