<?php

declare(strict_types=1);

namespace plugin\cccms\support\Notify;

use InvalidArgumentException;
use support\Log;
use Throwable;

/**
 * 通知统一入口（序号 50）：业务只调 `Notifier::send()`，不关心有哪些通道。
 *
 * ## 用法
 *
 * ```php
 * Notifier::send(
 *     new Notification('审批通过', '你的提现已通过', '/cccms/approval'),
 *     [$userId, ['id' => 7, 'mobile' => '138…', 'email' => 'a@b.c']],
 *     ['site', 'mail']   // 省略 = 所有已启用通道
 * );
 * ```
 *
 * ## 新增通道
 *
 * ```php
 * Notifier::register(ImChannel::class);   // 插件 bootstrap 里一行
 * ```
 *
 * 业务代码不改：只要新通道 `enabled()` 为 true，省略 `$only` 的调用就会自动带上它。
 *
 * ## 失败语义
 *
 * 按通道隔离：某个通道抛异常 / 返回 0 条，不影响其它通道；整体**不抛异常**，
 * 返回值里每个通道都有 `sent / skipped / failed`，调用方要审计时再落日志。
 */
final class Notifier
{
    /** @var array<string,class-string<Channel>> 通道标识 => 实现类 */
    private static array $channels = [];

    /** 内置通道（顺序即默认发送顺序：站内最快，其次邮件，短信最贵） */
    private const BUILT_IN = [
        SiteChannel::class,
        MailChannel::class,
        SmsChannel::class,
    ];

    /** 是否已装载内置通道 */
    private static bool $booted = false;

    /**
     * 注册通道（同名后注册的覆盖先注册的）。
     *
     * @param class-string<Channel> $channel
     */
    public static function register(string $channel): void
    {
        if (!class_exists($channel) || !is_subclass_of($channel, Channel::class)) {
            throw new InvalidArgumentException($channel . ' 必须实现 ' . Channel::class);
        }
        self::boot();
        self::$channels[$channel::key()] = $channel;
    }

    /**
     * 全部通道（含不可用的）。
     *
     * @return array<string,class-string<Channel>>
     */
    public static function channels(): array
    {
        self::boot();

        return self::$channels;
    }

    /**
     * 当前可用通道标识（`enabled()` 为 true）。
     *
     * @return list<string>
     */
    public static function available(): array
    {
        $keys = [];
        foreach (self::channels() as $key => $class) {
            try {
                if ($class::enabled()) {
                    $keys[] = $key;
                }
            } catch (Throwable) {
                // 通道探测自身出错（配置损坏 / 依赖缺失）按不可用处理
            }
        }

        return $keys;
    }

    /**
     * 发送通知。
     *
     * @param  array<int,mixed>   $recipients 收件人：`Recipient` / 用户 ID / 用户数组
     * @param  array<int,string>  $only       只走这些通道（空 = 所有已启用通道）
     * @return array<string,array{sent:int,skipped:int,failed:bool}> 每个**实际尝试**的通道一条
     */
    public static function send(Notification $message, array $recipients, array $only = []): array
    {
        self::boot();

        $people = [];
        foreach ($recipients as $recipient) {
            try {
                $person = Recipient::of($recipient);
            } catch (InvalidArgumentException) {
                continue;
            }
            if ($person->reachable()) {
                $people[] = $person;
            }
        }
        if ($people === []) {
            return [];
        }

        $wanted = [];
        foreach ($only as $key) {
            $wanted[strtolower(trim((string)$key))] = true;
        }

        $report = [];
        foreach (self::$channels as $key => $class) {
            if ($wanted !== [] && !isset($wanted[$key])) {
                continue;
            }

            $supported = array_values(array_filter(
                $people,
                static fn (Recipient $to): bool => $class::supports($to)
            ));
            if ($supported === []) {
                $report[$key] = ['sent' => 0, 'skipped' => count($people), 'failed' => false];
                continue;
            }

            $skipped = count($people) - count($supported);

            try {
                if (!$class::enabled()) {
                    $report[$key] = ['sent' => 0, 'skipped' => count($people), 'failed' => false];
                    continue;
                }

                $sent = $class::sendMany($message, $supported);
                $report[$key] = [
                    'sent'    => $sent,
                    'skipped' => $skipped + (count($supported) - $sent),
                    // 全部失败才算 failed；部分失败由 sent 与 skipped 的差值体现
                    'failed'  => $sent === 0,
                ];
            } catch (Throwable $e) {
                // 通道实现自身崩了也不能让业务动作失败，留下可追的日志
                Log::warning('notify[' . $key . '] channel error: ' . $e->getMessage());
                $report[$key] = ['sent' => 0, 'skipped' => count($people), 'failed' => true];
            }
        }

        return $report;
    }

    /** 装载内置通道（惰性：CLI / 登录前调用也不会因为缺少配置而报错） */
    private static function boot(): void
    {
        if (self::$booted) {
            return;
        }
        self::$booted = true;

        foreach (self::BUILT_IN as $class) {
            self::$channels[$class::key()] = $class;
        }
    }
}
