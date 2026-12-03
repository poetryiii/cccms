<?php

declare(strict_types=1);

namespace plugin\cccms\support\approval;

use plugin\cccms\support\UserContext;

/**
 * 高危动作的执行器契约。
 *
 * ## 为什么要把"动作"抽象出来
 *
 * 审批流本身只是一张表 + 状态机，真正危险的是"审批通过之后要做什么"。
 * 如果把执行逻辑写进 `ApprovalLogic::approve()` 的 `switch`，新增一个高危动作就要改
 * 审批内核 —— 那是把安全机制和业务耦在一起，最后一定有人为了赶需求直接在业务里
 * 执行而绕过审批。
 *
 * 这里把动作做成注册表：业务侧声明"我这个动作叫 x.y、参数怎么校验、怎么执行"，
 * 审批内核只负责**保证第二个人同意之后才调用你**。
 *
 * ## 三条约定
 *
 * 1. `prepare()` 在**申请时**执行：参数非法要让申请人当场看到（而不是审批通过后执行失败，
 *    这时候审批人已经签字了）；
 * 2. `execute()` 里必须**再次校验审批人的权限**：审批权限（能点"通过"）与执行权限
 *    （能碰这台机器）是两件事，只有前者的人不该能借审批提权；
 * 3. `execute()` 抛异常 = 执行失败（状态 5），不吞掉、不重试 —— 高危动作失败后再自动重跑
 *    比不跑更危险。
 */
interface ApprovalHandler
{
    /** 动作码，形如 `terminal.run`（module.action，全局唯一） */
    public function code(): string;

    /**
     * 可读标题（列表页直接显示，不含敏感参数）。
     *
     * @param array<string,mixed> $params
     */
    public function title(array $params): string;

    /**
     * 风险等级（2 高危 / 3 极高危），与 `sys_approval.risk` 同口径。
     *
     * @param array<string,mixed> $params
     */
    public function risk(array $params): int;

    /**
     * 申请时校验并归一参数。
     *
     * @param  array<string,mixed> $params
     * @return array<string,mixed>
     */
    public function prepare(array $params, UserContext $applicant): array;

    /**
     * 审批通过后执行；返回一句可读结果（落 `exec_message`）。
     *
     * @param array<string,mixed> $params
     */
    public function execute(array $params, UserContext $applicant, UserContext $approver): string;
}
