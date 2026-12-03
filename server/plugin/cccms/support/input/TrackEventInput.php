<?php

declare(strict_types=1);

namespace plugin\cccms\support\input;

use Webman\Http\Request;

/**
 * 业务埋点入参（一次批量上报若干事件）。
 *
 * ## 为什么是批量
 *
 * 一次会话里菜单切换、按钮点击是连续发生的，逐条上报会让 `POST /v1/track`
 * 变成全站最热的接口（每个动作一条请求）。前端按 2 秒窗口 / 满 20 条 flush 一次，
 * 服务端这边一次最多收 20 条 —— 超出的直接丢弃而不是报错：埋点是可丢数据，
 * 因为它失败去惩罚业务请求是本末倒置。
 *
 * ## 为什么不用 InputField
 *
 * `InputField` 面向「单对象、字段即契约」的写接口（缺字段 = 参数错误）。
 * 这里是**事件流**：合法字段缺失时补默认值比抛 422 更有意义（前端某个版本的
 * 上报少带 `path` 不该让整批事件消失）。因此按条目逐字段宽松清洗，
 * 但仍然严格限长、限制字符集，避免把日志表当成任意存储。
 */
final class TrackEventInput
{
    /** 单次最多接收条数（超出丢弃，见类注释） */
    public const MAX_EVENTS = 20;

    /** 事件名：小写字母开头，允许 `_` `.` `-`，最长 64 */
    private const EVENT_PATTERN = '/^[a-z][a-z0-9_.-]{1,63}$/';

    private const PATH_MAX = 255;

    private const TARGET_MAX = 128;

    private const EXTRA_MAX = 512;

    /** 数值载荷上限：超过一律截断，避免脏值把 int 列写爆 */
    private const VALUE_MAX = 2_000_000_000;

    /**
     * @param list<array{event:string,path:string,target:string,value:int,status:int,extra:string}> $events
     */
    private function __construct(public readonly array $events)
    {
    }

    public static function fromRequest(Request $request): self
    {
        $raw = $request->post('events', []);

        return new self(self::normalize(is_array($raw) ? $raw : []));
    }

    /**
     * @param array<int|string,mixed> $raw
     * @return list<array{event:string,path:string,target:string,value:int,status:int,extra:string}>
     */
    private static function normalize(array $raw): array
    {
        $events = [];
        foreach ($raw as $item) {
            if (count($events) >= self::MAX_EVENTS) {
                break;
            }
            if (!is_array($item)) {
                continue;
            }

            $event = self::text($item['event'] ?? '', 64);
            // 没有合法事件名就没有任何统计价值：直接跳过，不猜
            if (preg_match(self::EVENT_PATTERN, $event) !== 1) {
                continue;
            }

            $events[] = [
                'event'  => $event,
                'path'   => self::text($item['path'] ?? '', self::PATH_MAX),
                'target' => self::text($item['target'] ?? '', self::TARGET_MAX),
                'value'  => self::int($item['value'] ?? 0),
                'status' => self::int($item['status'] ?? 1) === 0 ? 0 : 1,
                'extra'  => self::text($item['extra'] ?? '', self::EXTRA_MAX),
            ];
        }

        return $events;
    }

    /** 去控制字符（埋点走 JSON，换行会把日志采集拆成两条）并限长 */
    private static function text(mixed $value, int $limit): string
    {
        if (!is_scalar($value)) {
            return '';
        }

        $text = (string)preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', (string)$value);

        return mb_substr(trim($text), 0, $limit);
    }

    private static function int(mixed $value): int
    {
        if (!is_scalar($value) || !is_numeric($value)) {
            return 0;
        }

        $int = (int)$value;

        return max(-self::VALUE_MAX, min(self::VALUE_MAX, $int));
    }
}
