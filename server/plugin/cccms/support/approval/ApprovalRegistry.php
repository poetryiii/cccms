<?php

declare(strict_types=1);

namespace plugin\cccms\support\approval;

/**
 * 高危动作注册表。
 *
 * 内置动作在这里登记；插件可以在自己的 bootstrap 里 `ApprovalRegistry::register()`
 * 追加（例如业务插件若要审批"批量操作"）。
 *
 * 语义上这是**白名单**：`sys_approval.action` 只允许注册过的码，否则审批单就是
 * 一张没人能执行的废纸（更糟：将来某个 handler 用通配匹配，等于任意执行）。
 */
final class ApprovalRegistry
{
    /**
     * 内置动作（新增时只需在此登记，审批内核不用改）
     *
     * @var list<class-string<ApprovalHandler>>
     */
    private const BUILT_IN = [
        TerminalCommandApproval::class,
    ];

    /** @var array<string,ApprovalHandler>|null */
    private static ?array $handlers = null;

    /**
     * @return array<string,ApprovalHandler> code => handler
     */
    public static function all(): array
    {
        if (self::$handlers !== null) {
            return self::$handlers;
        }

        $handlers = [];
        foreach (self::BUILT_IN as $class) {
            $handler = new $class();
            $handlers[$handler->code()] = $handler;
        }

        return self::$handlers = $handlers;
    }

    public static function get(string $code): ?ApprovalHandler
    {
        return self::all()[$code] ?? null;
    }

    /** @return array<int,string> */
    public static function codes(): array
    {
        return array_keys(self::all());
    }

    /** 供插件扩展（同码覆盖，便于测试替换） */
    public static function register(ApprovalHandler $handler): void
    {
        $handlers = self::all();
        $handlers[$handler->code()] = $handler;
        self::$handlers = $handlers;
    }

    /** 仅测试用：清空自定义注册，回到内置集合 */
    public static function reset(): void
    {
        self::$handlers = null;
    }
}
