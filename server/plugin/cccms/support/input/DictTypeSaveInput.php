<?php

declare(strict_types=1);

namespace plugin\cccms\support\input;

use Webman\Http\Request;

/**
 * 字典类型新增入参（`DictController::save` → `DictLogic::typeCreate`）。
 *
 * 字段集合与 `DictLogic::TYPE_FIELDS`、`DictController::TYPE_WRITABLE` 同一份口径。
 * 字典**数据**（`sys_dict_data`）走另一组字段，不在本类范围内。
 */
final class DictTypeSaveInput
{
    /** 状态位（与 `ck_dict_type_status` 的 CHECK 约束同一口径） */
    private const STATUS = [0, 1];

    public function __construct(
        public readonly string $name,
        public readonly string $type,
        public readonly ?int $categoryId = null,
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
            type: (string)InputField::string($raw, 'type', true),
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
        $data = [
            'name' => $this->name,
            'type' => $this->type,
        ];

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
