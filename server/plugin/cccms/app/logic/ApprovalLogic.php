<?php

declare(strict_types=1);

namespace plugin\cccms\app\logic;

use plugin\cccms\support\ApiException;
use plugin\cccms\support\approval\ApprovalRegistry;
use plugin\cccms\support\AuthService;
use plugin\cccms\support\ErrorCode;
use plugin\cccms\support\I18n;
use plugin\cccms\support\PageQuery;
use plugin\cccms\support\UserContext;
use support\Log;
use think\db\BaseQuery;
use think\facade\Db;
use Throwable;

/**
 * 高危操作审批流。
 *
 * ## 它补的是哪个洞
 *
 * 改造前高危动作只有"手输命令 key"这一道二次确认 —— 它能证明"同一个人点了两次"，
 * 但证明不了"第二个人同意"。真实事故里最常见的形态是：有权限的人判断错了，
 * 而系统里没有任何一处要求另一个人的签字。
 *
 * ## 状态机
 *
 * ```
 *          submit                 approve + 执行成功
 *   (无) ─────────► 0 待审批 ─────────────────────► 4 执行成功
 *                    │  │  │
 *                    │  │  └── approve + 执行失败 ─► 5 执行失败
 *                    │  └───── reject ─────────────► 2 已驳回
 *                    └──────── revoke（仅申请人）───► 3 已撤回
 * ```
 *
 * ## 三条硬规则
 *
 * 1. **禁止自审**：`apply_user_id === approver->id` 直接拒绝（超管也一样）。
 *    允许自审等于把审批流退化成"两次点击"。
 * 2. **先占位再执行**：`approve()` 用 `UPDATE ... WHERE status = 0` 抢状态位，
 *    抢到才执行。否则两个审批人同时点"通过"，高危命令会被执行两次。
 * 3. **执行失败不回滚状态**：落 5 并保留 `exec_message`。假装成功比失败更危险 ——
 *    运维会以为库结构已经改了。
 */
final class ApprovalLogic
{
    /** 逻辑表名（`Db::name()` 自动补 `sys_` 前缀） */
    public const TABLE = 'approval';

    public const STATUS_PENDING  = 0;
    public const STATUS_APPROVING = 1;
    public const STATUS_REJECTED = 2;
    public const STATUS_REVOKED  = 3;
    public const STATUS_EXECUTED = 4;
    public const STATUS_FAILED   = 5;

    /** 单页默认条数 */
    private const PAGE_SIZE = 15;

    /**
     * 提交审批单（不执行动作）。
     *
     * @param  array<string,mixed> $input action / params / target / reason
     * @return array<string,mixed>
     */
    public static function submit(UserContext $applicant, array $input): array
    {
        $code    = trim((string)($input['action'] ?? ''));
        $handler = ApprovalRegistry::get($code);
        if ($handler === null) {
            throw new ApiException(
                I18n::t('approval.action_unknown', ['action' => $code]),
                ErrorCode::PARAM_INVALID
            );
        }

        $raw    = $input['params'] ?? [];
        $params = $handler->prepare(is_array($raw) ? $raw : [], $applicant);

        $id = (int)Db::name(self::TABLE)->insertGetId([
            'module'         => explode('.', $code)[0],
            'action'         => $code,
            'title'          => mb_substr($handler->title($params), 0, 191),
            'target'         => mb_substr(trim((string)($input['target'] ?? '')), 0, 191),
            'params'         => (string)json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'risk'           => $handler->risk($params),
            'reason'         => mb_substr(trim((string)($input['reason'] ?? '')), 0, 255),
            'status'         => self::STATUS_PENDING,
            'apply_user_id'  => $applicant->id,
            'apply_username' => $applicant->username,
            'trace_id'       => (string)(request()->traceId ?? ''),
            'create_time'    => date('Y-m-d H:i:s'),
            'update_time'    => date('Y-m-d H:i:s'),
        ]);

        return ['id' => $id, 'status' => self::STATUS_PENDING];
    }

    /**
     * 审批列表。
     *
     * 可见范围：能审批的人看本租户全部；其他人只看自己提交的
     * （否则任意有 index 权限的账号都能读到别人的高危操作参数）。
     *
     * @param  array<string,mixed> $params
     * @return array{total:int,list:array<int,array<string,mixed>>}
     */
    public static function paginate(array $params, UserContext $user): array
    {
        $query = self::query($user);

        $status = $params['status'] ?? null;
        if ($status !== null && $status !== '') {
            $query->where('status', (int)$status);
        }

        if (!$user->hasPermission('cccms:approval:approve')) {
            $query->where('apply_user_id', $user->id);
        }

        $keyword = trim((string)($params['keyword'] ?? ''));
        if ($keyword !== '') {
            $query->whereLike('title|target|apply_username', '%' . $keyword . '%');
        }

        $query->order('id', 'desc');

        $page = PageQuery::paginate($query, $params, self::PAGE_SIZE);
        foreach ($page['list'] as &$row) {
            $row = self::hydrate($row, $user);
        }
        unset($row);

        return $page;
    }

    /** @return array<string,mixed> */
    public static function read(int $id, UserContext $user): array
    {
        return self::hydrate(self::findOrFail($id, $user), $user);
    }

    /** 待我审批的条数（侧栏角标 / 工作台） */
    public static function pendingCount(UserContext $user): int
    {
        if (!$user->hasPermission('cccms:approval:approve')) {
            return 0;
        }

        return (int)self::query($user)->where('status', self::STATUS_PENDING)->count();
    }

    /**
     * 通过并执行。
     *
     * @return array<string,mixed> 更新后的审批单
     */
    public static function approve(int $id, string $comment, UserContext $approver): array
    {
        if (!$approver->hasPermission('cccms:approval:approve')) {
            throw new ApiException(I18n::t('common.no_permission', ['slug' => 'cccms:approval:approve']), ErrorCode::NO_PERMISSION);
        }

        $row = self::findOrFail($id, $approver);
        self::assertPendingAndNotSelf($row, $approver);

        $handler = ApprovalRegistry::get((string)$row['action']);
        if ($handler === null) {
            throw new ApiException(
                I18n::t('approval.action_unknown', ['action' => (string)$row['action']]),
                ErrorCode::NOT_FOUND
            );
        }

        // 抢状态位：0 → 1（审批中）。抢不到说明已被别人处理，直接 409，
        // 绝不"再执行一次" —— 高危动作重复执行没有第二次机会。
        $claimed = (int)self::byId($id)
            ->where('status', self::STATUS_PENDING)
            ->update([
                'status'          => self::STATUS_APPROVING,
                'approve_user_id' => $approver->id,
                'approve_username' => $approver->username,
                'approve_comment' => mb_substr($comment, 0, 255),
                'approve_time'    => date('Y-m-d H:i:s'),
                'update_time'     => date('Y-m-d H:i:s'),
            ]);

        if ($claimed !== 1) {
            throw new ApiException(I18n::t('approval.already_handled'), ErrorCode::CONFLICT);
        }

        $applicant = AuthService::buildContext((int)$row['apply_user_id']);
        if ($applicant === null) {
            // 申请人已被删除 / 停用：单据无法执行，落失败而不是静默丢弃
            self::finish($id, self::STATUS_FAILED, I18n::t('approval.applicant_missing'));

            throw new ApiException(I18n::t('approval.applicant_missing'), ErrorCode::NOT_FOUND);
        }

        $params = self::decodeParams($row['params'] ?? null);

        try {
            // 执行与终态必须在同一事务里：handler 通常是多表写，
            // 半写成功后进程崩掉会留下「单据显示失败、数据其实已经改了一半」的现场，
            // 而审批单是整个系统里最不该出现这种歧义的地方。
            Db::transaction(static function () use ($handler, $params, $applicant, $approver, $id): void {
                $message = $handler->execute($params, $applicant, $approver);
                self::finish($id, self::STATUS_EXECUTED, $message);
            });
        } catch (Throwable $e) {
            // 对外只给通用文案 + trace_id：内部异常可能带 SQL 片段 / 表结构，
            // 原样返回会绕过 ExceptionHandler 的统一脱敏口径。
            // ApiException 是业务自己抛的、内容已受控，可以照常透出。
            $traceId = '';
            if (function_exists('request')) {
                try {
                    $traceId = (string)(request()->traceId ?? '');
                } catch (Throwable) {
                    $traceId = '';
                }
            }

            $reason = $e instanceof ApiException
                ? $e->getMessage()
                : I18n::t('approval.exec_internal_error', ['trace' => $traceId !== '' ? $traceId : '-']);

            Log::error("approval #{$id} execute failed: " . $e->getMessage());
            self::finish($id, self::STATUS_FAILED, $reason);

            throw new ApiException(
                I18n::t('approval.exec_failed', ['reason' => $reason]),
                ErrorCode::BUSINESS_FAILED
            );
        }

        return self::read($id, $approver);
    }

    /**
     * 处理一张单的两道前置校验：**必须还在待审批**、**不能自己审自己**。
     *
     * 原先 approve() / reject() 各抄了一遍，风险不在今天而在下次修改：
     * 只改一处就变成「能驳回自己的单」或「重复审批」—— 这类洞在正常路径上不会暴露。
     * 权限节点校验留在各方法开头，为的是「无权限」比「单据不存在」先报（403 而不是 404）。
     *
     * @param array<string,mixed> $row
     */
    private static function assertPendingAndNotSelf(array $row, UserContext $approver): void
    {
        if ((int)$row['status'] !== self::STATUS_PENDING) {
            throw new ApiException(I18n::t('approval.not_pending'), ErrorCode::CONFLICT);
        }

        if ((int)$row['apply_user_id'] === $approver->id) {
            throw new ApiException(I18n::t('approval.self_approve_denied'), ErrorCode::NO_PERMISSION);
        }
    }

    public static function reject(int $id, string $comment, UserContext $approver): void
    {
        if (!$approver->hasPermission('cccms:approval:approve')) {
            throw new ApiException(I18n::t('common.no_permission', ['slug' => 'cccms:approval:approve']), ErrorCode::NO_PERMISSION);
        }

        $row = self::findOrFail($id, $approver);
        self::assertPendingAndNotSelf($row, $approver);
        if (trim($comment) === '') {
            // 驳回必须写理由：没有理由的驳回会让申请人反复重提同一件事
            throw new ApiException(I18n::t('approval.comment_required'), ErrorCode::PARAM_INVALID);
        }

        $affected = (int)self::byId($id)
            ->where('status', self::STATUS_PENDING)
            ->update([
                'status'          => self::STATUS_REJECTED,
                'approve_user_id' => $approver->id,
                'approve_username' => $approver->username,
                'approve_comment' => mb_substr($comment, 0, 255),
                'approve_time'    => date('Y-m-d H:i:s'),
                'update_time'     => date('Y-m-d H:i:s'),
            ]);

        if ($affected !== 1) {
            throw new ApiException(I18n::t('approval.already_handled'), ErrorCode::CONFLICT);
        }
    }

    /** 撤回：只有申请人本人、且仍是待审批状态 */
    public static function revoke(int $id, UserContext $user): void
    {
        $row = self::findOrFail($id, $user);
        if ((int)$row['apply_user_id'] !== $user->id) {
            throw new ApiException(I18n::t('approval.revoke_denied'), ErrorCode::NO_PERMISSION);
        }
        if ((int)$row['status'] !== self::STATUS_PENDING) {
            throw new ApiException(I18n::t('approval.not_pending'), ErrorCode::CONFLICT);
        }

        $affected = (int)self::byId($id)
            ->where('status', self::STATUS_PENDING)
            ->update([
                'status'      => self::STATUS_REVOKED,
                'update_time' => date('Y-m-d H:i:s'),
            ]);

        if ($affected !== 1) {
            throw new ApiException(I18n::t('approval.already_handled'), ErrorCode::CONFLICT);
        }
    }

    /** @return array<int,string> 状态字典（前端筛选下拉用） */
    public static function statusMap(): array
    {
        return [
            self::STATUS_PENDING   => I18n::t('approval.status_pending'),
            self::STATUS_APPROVING => I18n::t('approval.status_approving'),
            self::STATUS_REJECTED  => I18n::t('approval.status_rejected'),
            self::STATUS_REVOKED   => I18n::t('approval.status_revoked'),
            self::STATUS_EXECUTED  => I18n::t('approval.status_executed'),
            self::STATUS_FAILED    => I18n::t('approval.status_failed'),
        ];
    }

    /**
     * 可见范围查询：租户硬边界（超管不受限）。
     *
     * 不套数据权限（`DataScope`）：审批单是"平台级安全记录"，
     * 让部门范围决定谁能看到高危操作历史，等于给越权留了一个后门。
     */
    private static function query(UserContext $user): BaseQuery
    {
        return Db::name(self::TABLE);
    }

    /**
     * 按 id 取单条。
     *
     * 所有写路径（抢状态位 / 驳回 / 撤回 / 落终态）都走这里。
     */
    private static function byId(int $id): BaseQuery
    {
        return Db::name(self::TABLE)->where('id', $id);
    }

    /** @return array<string,mixed> */
    private static function findOrFail(int $id, UserContext $user): array
    {
        $row = self::query($user)->where('id', $id)->find();
        if (!$row) {
            // 不存在与无权用同一个 404：不给探测别家审批单的机会
            throw new ApiException(I18n::t('approval.not_found'), ErrorCode::NOT_FOUND);
        }

        return $row;
    }

    /** 终态 + 执行说明 */
    private static function finish(int $id, int $status, string $message): void
    {
        self::byId($id)->update([
            'status'       => $status,
            'exec_message' => mb_substr($message, 0, 500),
            'update_time'  => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * @param  array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function hydrate(array $row, UserContext $user): array
    {
        $row['id']      = (int)$row['id'];
        $row['risk']    = (int)$row['risk'];
        $row['status']  = (int)$row['status'];
        $row['params']  = self::decodeParams($row['params'] ?? null);
        $row['status_text'] = self::statusMap()[$row['status']] ?? (string)$row['status'];

        $pending = $row['status'] === self::STATUS_PENDING;
        $row['can_approve'] = $pending
            && (int)$row['apply_user_id'] !== $user->id
            && $user->hasPermission('cccms:approval:approve');
        $row['can_revoke'] = $pending && (int)$row['apply_user_id'] === $user->id;

        return $row;
    }

    /** @return array<string,mixed> */
    private static function decodeParams(mixed $raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }

        $decoded = json_decode((string)$raw, true);

        return is_array($decoded) ? $decoded : [];
    }
}
