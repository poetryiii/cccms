<?php

declare(strict_types=1);

namespace plugin\cccms\support\input;

use Webman\Http\Request;

/**
 * 定时任务编辑入参（`CrontabController::update` → `CrontabLogic::update`）。
 *
 * 行标识 `id` 必填；其余字段全部可选 —— 编辑是部分更新，`toArray()` 只回填
 * 客户端真的提交过的键，「未提交字段用原值合并后校验」的语义不受影响。
 */
final class CrontabUpdateInput
{
    /** 状态位（与 `ck_crontab_status` 的 CHECK 约束同一口径） */
    private const STATUS = [0, 1];

    /** 重叠策略（与 `ck_crontab_overlap` 的 CHECK 约束同一口径） */
    private const OVERLAP = ['skip', 'allow'];

    /** 长任务开关（与 `ck_crontab_long_running` 的 CHECK 约束同一口径） */
    private const LONG_RUNNING = [0, 1];

    /** @param array<string,mixed>|null $params 任务参数对象（json 列） */
    public function __construct(
        public readonly int $id,
        public readonly ?string $name = null,
        public readonly ?string $expression = null,
        public readonly ?string $target = null,
        public readonly ?string $groupName = null,
        public readonly ?array $params = null,
        public readonly ?int $status = null,
        public readonly ?string $overlap = null,
        /** 1 = 长任务（投递作业队列异步执行），0 = 调度 tick 内同步执行 */
        public readonly ?int $longRunning = null,
        public readonly ?int $timeout = null,
        public readonly ?int $retryTimes = null,
        public readonly ?int $retryInterval = null,
        public readonly ?string $remark = null,
    ) {
    }

    /** HTTP 入口：`id` 走 `input()`（先 get 再 post），其余只读请求体 */
    public static function fromRequest(Request $request): self
    {
        /** @var array<string, mixed> $raw */
        $raw = (array)$request->post();
        $raw['id'] = InputField::idFromRequest($request);

        return self::fromArray($raw);
    }

    /** @param array<string,mixed> $raw */
    public static function fromArray(array $raw): self
    {
        return new self(
            id: (int)InputField::int($raw, 'id', true),
            name: InputField::string($raw, 'name'),
            expression: InputField::string($raw, 'expression'),
            target: InputField::string($raw, 'target'),
            groupName: InputField::string($raw, 'group_name'),
            params: InputField::json($raw, 'params'),
            status: InputField::enumInt($raw, 'status', self::STATUS),
            overlap: InputField::stringEnum($raw, 'overlap', self::OVERLAP),
            longRunning: InputField::enumInt($raw, 'long_running', self::LONG_RUNNING),
            timeout: InputField::int($raw, 'timeout'),
            retryTimes: InputField::int($raw, 'retry_times'),
            retryInterval: InputField::int($raw, 'retry_interval'),
            remark: InputField::string($raw, 'remark'),
        );
    }

    /**
     * 可写字段（给 Logic 用）。**不含 `id`**：它是行标识，不是可写列。
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $data = [];

        if ($this->name !== null) {
            $data['name'] = $this->name;
        }
        if ($this->expression !== null) {
            $data['expression'] = $this->expression;
        }
        if ($this->target !== null) {
            $data['target'] = $this->target;
        }
        if ($this->groupName !== null) {
            $data['group_name'] = $this->groupName;
        }
        if ($this->params !== null) {
            $data['params'] = $this->params;
        }
        if ($this->status !== null) {
            $data['status'] = $this->status;
        }
        if ($this->overlap !== null) {
            $data['overlap'] = $this->overlap;
        }
        if ($this->longRunning !== null) {
            $data['long_running'] = $this->longRunning;
        }
        if ($this->timeout !== null) {
            $data['timeout'] = $this->timeout;
        }
        if ($this->retryTimes !== null) {
            $data['retry_times'] = $this->retryTimes;
        }
        if ($this->retryInterval !== null) {
            $data['retry_interval'] = $this->retryInterval;
        }
        if ($this->remark !== null) {
            $data['remark'] = $this->remark;
        }

        return $data;
    }
}
