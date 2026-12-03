<?php

declare(strict_types=1);

namespace plugin\cccms\support\input;

use Webman\Http\Request;

/**
 * 部门新增入参（`DeptController::save` → `DeptLogic::create`）。
 *
 * 字段集合与 `DeptLogic::FIELDS`、`DeptController::WRITABLE` 同一份口径。
 */
final class DeptSaveInput
{
    /** 状态位（与 `ck_dept_status` 的 CHECK 约束同一口径） */
    private const STATUS = [0, 1];

    public function __construct(
        public readonly string $name,
        public readonly ?int $parentId = null,
        public readonly ?string $leader = null,
        public readonly ?string $phone = null,
        public readonly ?string $email = null,
        public readonly ?int $sort = null,
        public readonly ?int $status = null,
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
            leader: InputField::string($raw, 'leader'),
            phone: InputField::string($raw, 'phone'),
            email: InputField::string($raw, 'email'),
            sort: InputField::int($raw, 'sort'),
            status: InputField::enumInt($raw, 'status', self::STATUS),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $data = ['name' => $this->name];

        if ($this->parentId !== null) {
            $data['parent_id'] = $this->parentId;
        }
        if ($this->leader !== null) {
            $data['leader'] = $this->leader;
        }
        if ($this->phone !== null) {
            $data['phone'] = $this->phone;
        }
        if ($this->email !== null) {
            $data['email'] = $this->email;
        }
        if ($this->sort !== null) {
            $data['sort'] = $this->sort;
        }
        if ($this->status !== null) {
            $data['status'] = $this->status;
        }

        return $data;
    }
}
