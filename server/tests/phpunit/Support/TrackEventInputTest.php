<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Support;

use PHPUnit\Framework\TestCase;
use plugin\cccms\support\input\TrackEventInput;
use Webman\Http\Request;

/**
 * 埋点入参清洗（用 mock 替代真实 Request：这条链路不碰网络与库）。
 *
 * 重点是「脏数据不能让整批消失」：埋点可丢，但一条坏事件不该带走同批的好事件，
 * 也不能因为超长字段把 `varchar` 写爆。
 */
final class TrackEventInputTest extends TestCase
{
    /** @param array<int,mixed> $events */
    private function request(array $events): Request
    {
        $request = $this->createMock(Request::class);
        $request->expects(self::once())
            ->method('post')
            ->with('events', [])
            ->willReturn($events);

        return $request;
    }

    public function test_illegal_events_are_dropped_without_killing_the_batch(): void
    {
        $input = TrackEventInput::fromRequest($this->request([
            ['event' => 'menu_view', 'target' => '/cccms/user'],
            ['event' => 'ILLEGAL NAME'],          // 非法事件名：丢弃
            ['event' => ''],                       // 空事件名：丢弃
            'not-an-array',                        // 结构不对：丢弃
            ['event' => 'button_click', 'target' => 'user.create'],
        ]));

        self::assertCount(2, $input->events);
        self::assertSame('menu_view', $input->events[0]['event']);
        self::assertSame('user.create', $input->events[1]['target']);
    }

    public function test_batch_is_capped_and_fields_are_trimmed(): void
    {
        $events = [['event' => 'button_click', 'target' => str_repeat('x', 400)]];
        for ($i = 0; $i < 40; $i++) {
            $events[] = ['event' => 'button_click', 'target' => 'btn.' . $i];
        }

        $input = TrackEventInput::fromRequest($this->request($events));

        self::assertCount(TrackEventInput::MAX_EVENTS, $input->events, '超出上限的条数直接丢弃');
        self::assertSame(128, mb_strlen($input->events[0]['target']), 'target 必须限长到 128');
    }

    public function test_value_and_status_are_normalized(): void
    {
        $input = TrackEventInput::fromRequest($this->request([
            ['event' => 'client_error', 'value' => 'abc', 'status' => 0],
            ['event' => 'client_error', 'value' => '9999999999999', 'status' => 1],
            ['event' => 'client_error', 'value' => -5, 'status' => 'x'],
        ]));

        self::assertSame(0, $input->events[0]['value'], '非数字按 0 处理');
        self::assertSame(0, $input->events[0]['status']);
        self::assertSame(2_000_000_000, $input->events[1]['value'], '超界值必须截断');
        self::assertSame(-5, $input->events[2]['value']);
        self::assertSame(1, $input->events[2]['status'], '非法状态按成功处理');
    }

    public function test_control_characters_are_stripped(): void
    {
        $input = TrackEventInput::fromRequest($this->request([
            ['event' => 'client_error', 'extra' => "第一行\n第二行\t尾巴"],
        ]));

        self::assertStringNotContainsString("\n", $input->events[0]['extra']);
        self::assertStringNotContainsString("\t", $input->events[0]['extra']);
    }
}
