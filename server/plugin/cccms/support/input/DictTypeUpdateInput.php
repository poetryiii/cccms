<?php

declare(strict_types=1);

namespace plugin\cccms\support\input;

use Webman\Http\Request;

/**
 * 字典类型编辑入参（`DictController::update` → `DictLogic::typeUpdate`）。
 *
 * 编辑是部分更新：除行标识 `id` 外全部可选，`toArray()` 只回填客户端提交过的键
 * （`id` 不入 `toArray()`，它不是可写列）。
 */
final class DictTypeUpdateInput
{
    /** 状态位（与 `ck_dict_type_status` 的 CHECK 约束同一口径） */
    private const STATUS = [0, 1];

    public function __construct(
        public readonly int $id,
        public readonly ?string $name = null,
        public readonly ?string $type = null,
        public readonly ?int $categoryId = null,
        public readonly ?int $status = null,
        public readonly ?string $remark = null,
    ) {
    }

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
            type: InputField::string($raw, 'type'),
            categoryId: InputField::int($raw, 'category_id'),
            status: InputField::enumInt($raw, 'status', self::STATUS),
            remark: InputField::string($raw, 'remark'),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $data = [];

        if ($this->name !== null) {
            $data['name'] = $this->name;
        }
        if ($this->type !== null) {
            $data['type'] = $this->type;
        }
        if ($this->categoryId !== null) {
            $data['category_id'] = $this->categoryId;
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
