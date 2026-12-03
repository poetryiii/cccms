<?php

declare(strict_types=1);

namespace plugin\cccms\app\logic;

use plugin\cccms\support\ErrorCode;
use plugin\cccms\app\job\TerminalJob;
use plugin\cccms\support\ApiException;
use plugin\cccms\support\approval\TerminalCommandApproval;
use plugin\cccms\support\I18n;
use plugin\cccms\support\JobQueue;
use plugin\cccms\support\Terminal;
use plugin\cccms\support\UserContext;
use think\db\BaseQuery;
use think\facade\Db;
use Throwable;

/**
 * 在线命令终端（F2）。
 *
 * ## 为什么执行要进队列
 *
 * 命令耗时不可控（日志归档可能几分钟）。在 HTTP 请求里同步跑会占住 worker、
 * 撞上网关超时后用户以为失败又点一次 —— 于是同一命令并行跑了两份。
 * 投递成作业后：立刻返回 job_id，前端轮询作业日志取输出；同一命令用幂等键互斥，
 * 连点两次只会得到同一条作业。
 *
 * ## 权限口径
 *
 * `sys_job` 是平台级运维表，一条命令不属于某个部门，所以不套部门数据权限；
 * 但**不能因此全平台可见**：非超管只看自己投递的作业（见 `scopeToActor()`），
 * 否则任何被授予 `terminal:history` 的租户角色都能读到别家的命令输出
 * （备份 / 归档命令的输出里有库名、表名、路径）。
 * 历史记录只展示 `queue = terminal` 的作业，不与业务作业混在一起。
 */
final class TerminalLogic
{
    /** 终端作业独占的队列名：任务中心里可以靠它筛选，也方便将来单独起消费进程 */
    public const QUEUE = 'terminal';

    /** 历史记录条数：够看清「刚才跑的是什么」，不做分页（要翻旧账去任务中心） */
    private const HISTORY_LIMIT = 20;

    /**
     * 命令目录 + 终端开关。
     *
     * @return array<string,mixed>
     */
    public static function catalog(): array
    {
        return [
            'enabled'      => Terminal::enabled(),
            'timeout'      => Terminal::timeout(),
            'output_limit' => Terminal::outputLimit(),
            'commands'     => Terminal::commands(),
        ];
    }

    /**
     * 投递一条命令。
     *
     * @param  array<string,mixed> $params    客户端提交的原始参数（未校验）
     * @param  string              $confirm   危险命令的二次确认串：必须等于命令 key
     * @param  bool                $canDanger 是否拥有 `cccms:terminal:danger`
     * @param  int                 $userId    执行人（进 payload，排错与审计要能对上人）
     * @param  bool                $approved  已经过审批（审批人代执行）：跳过二次确认与审批复入
     * @return array<string,mixed> 直接执行返回 `job_id`；待审批返回 `approval_id` + `pending_approval`
     */
    public static function run(
        string $key,
        array $params,
        string $confirm,
        bool $canDanger,
        int $userId,
        bool $approved = false
    ): array {
        if (!Terminal::enabled()) {
            throw new ApiException(I18n::t('terminal.disabled'), ErrorCode::NO_PERMISSION);
        }

        $command = Terminal::find($key);
        if ($command === null) {
            throw new ApiException(I18n::t('terminal.not_found'), ErrorCode::NOT_FOUND);
        }

        // 危险命令：权限 + 手输 key 两道，缺一不可。只靠前端弹窗等于没校验
        if ((int)$command['risk'] >= Terminal::RISK_DANGER) {
            if (!$canDanger) {
                throw new ApiException(I18n::t('terminal.danger_forbidden'), ErrorCode::NO_PERMISSION);
            }
            if (!$approved && $confirm !== $command['key']) {
                throw new ApiException(I18n::t('terminal.confirm_required', ['key' => $command['key']]), ErrorCode::PARAM_INVALID);
            }
        }

        // 极高危（risk >= 3，如 db_upgrade / 改结构）：二次确认只能证明"同一个人点了两次"，
        // 证明不了"第二个人同意"。这里改成落审批单并立刻返回，由另一个人签字后才真正投递。
        if ((int)$command['risk'] >= Terminal::RISK_CRITICAL && !$approved) {
            $operator = request()->user ?? null;
            if ($operator === null) {
                // 没有操作人上下文就无法确定申请人 → 宁可拒绝，也不能当成"已审批"放行
                throw new ApiException(I18n::t('terminal.danger_forbidden'), ErrorCode::NO_PERMISSION);
            }

            $approval = ApprovalLogic::submit($operator, [
                'action' => TerminalCommandApproval::CODE,
                'params' => ['key' => $command['key'], 'params' => $params],
                'target' => (string)$command['key'],
                'reason' => I18n::t('terminal.approval_reason', ['key' => $command['key']]),
            ]);

            return ['approval_id' => $approval['id'], 'pending_approval' => true];
        }

        $validated = Terminal::validate($command, $params);

        try {
            $jobId = JobQueue::push(
                TerminalJob::class,
                [
                    'key'     => $command['key'],
                    'params'  => $validated,
                    'user_id' => $userId,
                ],
                [
                    'queue' => self::QUEUE,
                    // 命令带副作用：失败不自动重试（重跑一次可能比不跑更糟），人工确认后在任务中心重试
                    'max_attempts' => 1,
                    // 同一命令同时只允许一条在跑：连点两次得到同一条作业，而不是并行两份
                    'unique' => 'terminal:' . $command['key'],
                ]
            );
        } catch (Throwable $e) {
            throw new ApiException(I18n::t('terminal.push_failed', ['reason' => $e->getMessage()]), ErrorCode::INTERNAL_ERROR);
        }

        return ['job_id' => $jobId];
    }

    /**
     * 最近执行记录（只含终端队列）。
     *
     * @param  UserContext|null $user 当前操作者；非超管只返回自己投递的作业
     * @return array<int,array<string,mixed>>
     */
    public static function history(?UserContext $user = null): array
    {
        try {
            $query = Db::name(JobQueue::TABLE)->where('queue', self::QUEUE);
            self::scopeToActor($query, $user);

            $rows = $query->order('id', 'desc')
                ->limit(self::HISTORY_LIMIT)
                ->select()
                ->toArray();
        } catch (Throwable) {
            return [];
        }

        foreach ($rows as &$row) {
            $row['id']           = (int)$row['id'];
            $row['status']       = (int)$row['status'];
            $row['attempts']     = (int)$row['attempts'];
            $row['max_attempts'] = (int)$row['max_attempts'];
            $row['payload']      = self::decodePayload($row['payload'] ?? null);
        }
        unset($row);

        return $rows;
    }

    /**
     * 单条作业 + 每次尝试的输出。
     *
     * 必须校验 `queue = terminal`：否则拿到任意 job_id 就能读到导出等其它作业的输出。
     *
     * @return array{job: mixed, list: array{list: list<array<string, mixed>>, total: int}}
     */
    public static function logs(int $jobId, ?UserContext $user = null): array
    {
        $query = Db::name(JobQueue::TABLE)
            ->where('id', $jobId)
            ->where('queue', self::QUEUE);
        self::scopeToActor($query, $user);

        $job = $query->find();

        if (!$job) {
            // 不存在与无权用同一个 404：避免拿 job_id 探测「别租户有没有跑过这条命令」
            throw new ApiException(I18n::t('terminal.job_not_found'), ErrorCode::NOT_FOUND);
        }

        $job['id']           = (int)$job['id'];
        $job['status']       = (int)$job['status'];
        $job['attempts']     = (int)$job['attempts'];
        $job['max_attempts'] = (int)$job['max_attempts'];
        $job['payload']      = self::decodePayload($job['payload'] ?? null);

        return ['job' => $job, 'list' => JobQueue::logs($jobId)];
    }

    /**
     * 非超管只能看自己投递的终端作业。
     *
     * `sys_job` 是平台级表、没有 `user_id` 列（发起人写在 `payload.user_id` 里），
     * 因此这里用 JSON 提取过滤。不这么做的后果：任何被授予 `terminal:history` 节点的
     * 租户管理员都能看到**全平台**执行过的命令与输出（备份/日志归档命令的输出里
     * 含库名、表名、路径），等于跨租户泄露运维数据。
     *
     * 超管不受限（终端本来就是平台运维功能）；内部调用不传 user 时保持原行为。
     */
    private static function scopeToActor(BaseQuery $query, ?UserContext $user): void
    {
        if ($user === null || $user->superAdmin) {
            return;
        }

        $query->whereRaw(
            "JSON_UNQUOTE(JSON_EXTRACT(payload, '$.user_id')) = ?",
            [(string)$user->id]
        );
    }

    /** @return array<string,mixed> */
    private static function decodePayload(mixed $payload): array
    {
        if (is_array($payload)) {
            return $payload;
        }

        $decoded = json_decode((string)$payload, true);

        return is_array($decoded) ? $decoded : [];
    }
}
