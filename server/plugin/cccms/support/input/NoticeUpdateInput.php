<?php

declare(strict_types=1);

namespace plugin\cccms\support\input;

use Webman\Http\Request;

/**
 * 通知公告编辑入参（`NoticeController::update` → `NoticeLogic::update`）。
 *
 * 行标识 `id` 必填；其余字段全部可选 —— 编辑是部分更新，`toArray()` 只回填
 * 客户端真的提交过的键，「未提交不改动」的语义不受影响。
 */
final class NoticeUpdateInput
{
    /** 通知类型（与 `ck_notice_type` 的 CHECK 约束同一口径：1通知 2公告） */
    private const TYPE = [1, 2];

    /** 通知级别（与 `ck_notice_level` 的 CHECK 约束同一口径：1普通 2重要） */
    private const LEVEL = [1, 2];

    /** 状态位（与 `ck_notice_status` 的 CHECK 约束同一口径：1已发布 0草稿） */
    private const STATUS = [0, 1];

    /** 投放范围（与 `ck_notice_scope` 的 CHECK 约束同一口径：0全部 1部门 2角色 3用户） */
    private const SCOPE = [0, 1, 2, 3];

    /** @param list<int>|null $targetIds 定向投放目标 id（部门 / 角色 / 用户，随 scope 语义） */
    public function __construct(
        public readonly int $id,
        public readonly ?string $title = null,
        public readonly ?int $type = null,
        public readonly ?int $level = null,
        public readonly ?string $content = null,
        public readonly ?int $status = null,
        public readonly ?int $scope = null,
        public readonly ?string $publishAt = null,
        public readonly ?string $expireAt = null,
        public readonly ?array $targetIds = null,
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
            title: InputField::string($raw, 'title'),
            type: InputField::enumInt($raw, 'type', self::TYPE),
            level: InputField::enumInt($raw, 'level', self::LEVEL),
            content: InputField::string($raw, 'content'),
            status: InputField::enumInt($raw, 'status', self::STATUS),
            scope: InputField::enumInt($raw, 'scope', self::SCOPE),
            publishAt: InputField::string($raw, 'publish_at'),
            expireAt: InputField::string($raw, 'expire_at'),
            targetIds: InputField::intList($raw, 'target_ids'),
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

        if ($this->title !== null) {
            $data['title'] = $this->title;
        }
        if ($this->type !== null) {
            $data['type'] = $this->type;
        }
        if ($this->level !== null) {
            $data['level'] = $this->level;
        }
        if ($this->content !== null) {
            $data['content'] = $this->content;
        }
        if ($this->status !== null) {
            $data['status'] = $this->status;
        }
        if ($this->scope !== null) {
            $data['scope'] = $this->scope;
        }
        if ($this->publishAt !== null) {
            $data['publish_at'] = $this->publishAt;
        }
        if ($this->expireAt !== null) {
            $data['expire_at'] = $this->expireAt;
        }
        if ($this->targetIds !== null) {
            $data['target_ids'] = $this->targetIds;
        }

        return $data;
    }
}
