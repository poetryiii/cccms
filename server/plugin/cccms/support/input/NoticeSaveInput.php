<?php

declare(strict_types=1);

namespace plugin\cccms\support\input;

use Webman\Http\Request;

/**
 * 通知公告新增入参（`NoticeController::save` → `NoticeLogic::create`）。
 *
 * 字段集合与 `NoticeLogic::FIELDS` + `target_ids`（定向投放，Logic 单独读）、
 * `NoticeController::WRITABLE` 同一份口径。
 * `publish_at` / `expire_at` 是 datetime 列：格式合法性由 `NoticeLogic::assertValid`
 * 按业务口径校验，这里只保证「是字符串」。
 */
final class NoticeSaveInput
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
        public readonly string $title,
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

    public static function fromRequest(Request $request): self
    {
        /** @var array<string, mixed> $raw */
        $raw = (array)$request->post();

        return self::fromArray($raw);
    }

    /** @param array<string,mixed> $raw */
    public static function fromArray(array $raw): self
    {
        return new self(
            title: (string)InputField::string($raw, 'title', true),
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
     * 可写字段（给 Logic 用）。`target_ids` 不是库表列：`NoticeLogic` 会先读它
     * 归一成 `notice_target` 行，再从写库数据里剔除，因此这里原样下发。
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $data = [
            'title' => $this->title,
        ];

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
