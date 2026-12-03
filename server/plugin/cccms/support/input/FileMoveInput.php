<?php

declare(strict_types=1);

namespace plugin\cccms\support\input;

use Webman\Http\Request;

/**
 * 附件移动分类入参（`FileController::move` → `FileLogic::move`）。
 *
 * `ids` 必填：不带目标行的移动是空操作，入口就 422，而不是让 Logic 返回 count=0
 * 让前端误以为成功；`category_id` 缺省按 0（移到根）处理，与页面「移出分类」一致。
 */
final class FileMoveInput
{
    /**
     * @param list<int> $ids 附件 id 列表
     */
    public function __construct(
        public readonly array $ids,
        public readonly ?int $categoryId = null,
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
            ids: (array)InputField::intList($raw, 'ids', true),
            categoryId: InputField::int($raw, 'category_id'),
        );
    }

    /**
     * 移动入参（给 Logic 用）。`category_id` 缺省 0 = 移到根分类。
     *
     * @return array{ids: list<int>, category_id: int}
     */
    public function toArray(): array
    {
        return [
            'ids'         => $this->ids,
            'category_id' => $this->categoryId ?? 0,
        ];
    }
}
