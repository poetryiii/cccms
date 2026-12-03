<?php

declare(strict_types=1);

namespace plugin\cccms\support\input;

use Webman\Http\Request;

/**
 * 附件公开状态入参（`FileController::setPublic` → `FileLogic::setPublic`）。
 *
 * `is_public` 是布尔位（tinyint 0/1）：表单会以 '1'/'0'/'true'/'false' 提交，
 * `InputField::bool` 统一收敛成真布尔，拼错的写法（'abc'）入口就 422，
 * 不再靠 `filter_var` 的宽口径把脏值静默当成 false。
 */
final class FilePublicInput
{
    public function __construct(
        public readonly int $id,
        public readonly bool $isPublic,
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
            id: (int)InputField::int($raw, 'id', true),
            isPublic: (bool)InputField::bool($raw, 'is_public', true),
        );
    }

    /**
     * 入参（给 Logic 用）。
     *
     * @return array{id: int, is_public: bool}
     */
    public function toArray(): array
    {
        return [
            'id'        => $this->id,
            'is_public' => $this->isPublic,
        ];
    }
}
