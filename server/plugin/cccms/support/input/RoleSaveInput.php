<?php

declare(strict_types=1);

namespace plugin\cccms\support\input;

use Webman\Http\Request;

/**
 * 角色新增入参（`RoleController::save` → `RoleLogic::create`）。
 *
 * 字段集合与 `RoleLogic::FIELDS`、`RoleController::WRITABLE` 同一份口径。
 * `nodes` 是权限节点的 **slug 数组**（不是 id）：`sys_role_node.node` 存的就是
 * `cccms:user:index` 这类标识，因此这里用 `stringList` 而不是 `intList`。
 */
final class RoleSaveInput
{
    /** 状态位（与 `ck_role_status` 的 CHECK 约束同一口径） */
    private const STATUS = [0, 1];

    /** 数据范围档位（与 `ck_role_scope` 的 1..5 同一口径） */
    private const DATA_SCOPE = [1, 2, 3, 4, 5];

    /** 只读标记（与 `ck_role_readonly` 同一口径） */
    private const READ_ONLY = [0, 1];

    /** @param list<string>|null $nodes 权限节点 slug 列表 */
    public function __construct(
        public readonly string $name,
        public readonly string $code,
        public readonly ?int $dataScope = null,
        /**
         * 按模块档位覆盖（`data_scope_map`）。
         * 前端可能传 JSON 字符串，这里只做「是不是对象」的宽松解析；
         * 键 / 值的合法性由 `RoleLogic::normalizeScopeMap()` 严格校验。
         *
         * @var array<string,int>|null
         */
        public readonly ?array $scopeMap = null,
        public readonly ?int $readOnly = null,
        public readonly ?int $parentId = null,
        public readonly ?int $sort = null,
        public readonly ?int $status = null,
        public readonly ?string $remark = null,
        public readonly ?array $nodes = null,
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
            code: (string)InputField::string($raw, 'code', true),
            dataScope: InputField::enumInt($raw, 'data_scope', self::DATA_SCOPE),
            scopeMap: self::scopeMap($raw['data_scope_map'] ?? null),
            readOnly: InputField::enumInt($raw, 'is_readonly', self::READ_ONLY),
            parentId: InputField::int($raw, 'parent_id'),
            sort: InputField::int($raw, 'sort'),
            status: InputField::enumInt($raw, 'status', self::STATUS),
            remark: InputField::string($raw, 'remark'),
            nodes: InputField::stringList($raw, 'nodes'),
        );
    }

    /**
     * 按模块档位：接受对象或 JSON 字符串；空值返回 null（= 不使用覆盖）。
     *
     * 这里只判断「是不是数组」，键与档位的合法性统一由
     * `RoleLogic::normalizeScopeMap()` 严格校验，避免同一套规则两层各写一遍。
     *
     * @return array<string,int>|null
     */
    private static function scopeMap(mixed $raw): ?array
    {
        if (is_string($raw)) {
            $raw = trim($raw);
            if ($raw === '') {
                return null;
            }
            $raw = json_decode($raw, true);
        }

        return is_array($raw) && $raw !== [] ? $raw : null;
    }

    /**
     * 可写字段（给 Logic 用）。未提供的可选字段不下发，交给库表默认值
     * （`data_scope` 的默认值 4「仅本人」是安全兜底，不要在这里替它填值）。
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $data = [
            'name' => $this->name,
            'code' => $this->code,
        ];

        if ($this->dataScope !== null) {
            $data['data_scope'] = $this->dataScope;
        }
        if ($this->scopeMap !== null) {
            $data['data_scope_map'] = $this->scopeMap;
        }
        if ($this->readOnly !== null) {
            $data['is_readonly'] = $this->readOnly;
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
        if ($this->nodes !== null) {
            $data['nodes'] = $this->nodes;
        }

        return $data;
    }
}
