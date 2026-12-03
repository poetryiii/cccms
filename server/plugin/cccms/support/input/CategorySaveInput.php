<?php

declare(strict_types=1);

namespace plugin\cccms\support\input;

use Webman\Http\Request;

/**
 * 分类新增入参（字典 / 附件分类共用，`CategoryCrud::categoryCreate` → `CategoryLogic::create`）。
 *
 * 字段集合与 `CategoryLogic::FIELDS`、两类控制器的 `CATEGORY_WRITABLE` 同一份口径；
 * `module`（dict / file）由使用方声明，不是请求入参，因此不在这里。
 */
final class CategorySaveInput
{
    /** 状态位（与 `ck_category_status` 的 CHECK 约束同一口径：1启用 0禁用） */
    private const STATUS = [0, 1];

    public function __construct(
        public readonly string $name,
        public readonly ?int $parentId = null,
        public readonly ?int $sort = null,
        public readonly ?int $status = null,
        public readonly ?string $remark = null,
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
            name: (string)InputField::string($raw, 'name', true),
            parentId: InputField::int($raw, 'parent_id'),
            sort: InputField::int($raw, 'sort'),
            status: InputField::enumInt($raw, 'status', self::STATUS),
            remark: InputField::string($raw, 'remark'),
        );
    }

    /**
     * 可写字段（给 Logic 用）。未提供的可选字段不下发，交给库表默认值。
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $data = [
            'name' => $this->name,
        ];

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
