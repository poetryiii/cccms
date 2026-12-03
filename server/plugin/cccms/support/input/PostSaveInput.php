<?php

declare(strict_types=1);

namespace plugin\cccms\support\input;

use Webman\Http\Request;

/**
 * 岗位新增入参（`PostController::save` → `PostLogic::create`）。
 *
 * 字段集合与 `PostLogic::FIELDS`、`PostController::WRITABLE` 同一份口径。
 */
final class PostSaveInput
{
    /** 状态位（与 `ck_post_status` 的 CHECK 约束同一口径） */
    private const STATUS = [0, 1];

    public function __construct(
        public readonly string $code,
        public readonly string $name,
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
            code: (string)InputField::string($raw, 'code', true),
            name: (string)InputField::string($raw, 'name', true),
            sort: InputField::int($raw, 'sort'),
            status: InputField::enumInt($raw, 'status', self::STATUS),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $data = [
            'code' => $this->code,
            'name' => $this->name,
        ];

        if ($this->sort !== null) {
            $data['sort'] = $this->sort;
        }
        if ($this->status !== null) {
            $data['status'] = $this->status;
        }

        return $data;
    }
}
