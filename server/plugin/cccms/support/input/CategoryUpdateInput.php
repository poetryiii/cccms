<?php

declare(strict_types=1);

namespace plugin\cccms\support\input;

use Webman\Http\Request;

/**
 * 分类编辑入参（字典 / 附件分类共用，`CategoryCrud::categoryModify` → `CategoryLogic::update`）。
 *
 * 行标识 `id` 必填；其余字段全部可选 —— 编辑是部分更新，`toArray()` 只回填
 * 客户端真的提交过的键，「未提交不改动」的语义不受影响。
 */
final class CategoryUpdateInput
{
    /** 状态位（与 `ck_category_status` 的 CHECK 约束同一口径：1启用 0禁用） */
    private const STATUS = [0, 1];

    public function __construct(
        public readonly int $id,
        public readonly ?string $name = null,
        public readonly ?int $parentId = null,
        public readonly ?int $sort = null,
        public readonly ?int $status = null,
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
            parentId: InputField::int($raw, 'parent_id'),
            sort: InputField::int($raw, 'sort'),
            status: InputField::enumInt($raw, 'status', self::STATUS),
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
        if ($this->parentId !== null) {
            $data['parent_id'] = $this->parentId;
        }
        if ($this->sort !== null) {
            $data['sort'] = $this->sort;
        }
        if ($this->status !== null) {
            $data['status'] = $this->status;
        }
        if ($this->remark !== null) {
            $data['remark'] = $this->remark;
        }

        return $data;
    }
}
