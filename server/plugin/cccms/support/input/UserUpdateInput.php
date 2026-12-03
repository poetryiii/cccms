<?php

declare(strict_types=1);

namespace plugin\cccms\support\input;

use Webman\Http\Request;

/**
 * 用户编辑入参（`UserController::update` → `UserLogic::update`）。
 *
 * 与 {@see UserSaveInput} 的差别只有两点：
 *   - 多一个行标识 `id`：REST 路径里取 `{id}`，旧路径回落到请求体 / 查询串
 *     （统一走 {@see \plugin\cccms\support\Rest::id()}）；
 *   - **所有可写字段都是可选**：编辑是部分更新，`toArray()` 只回填客户端真的提交过的键，
 *     「未提交」才能保持 Logic 里「留空不改动」的语义（尤其是 password / 三个关联数组）。
 */
final class UserUpdateInput
{
    /** 状态位（与 `ck_user_status` 的 CHECK 约束同一口径） */
    private const STATUS = [0, 1];

    /**
     * @param list<int>|null $roleIds
     * @param list<int>|null $deptIds
     * @param list<int>|null $postIds
     */
    public function __construct(
        public readonly int $id,
        public readonly ?string $username = null,
        public readonly ?string $password = null,
        public readonly ?string $nickname = null,
        public readonly ?string $avatar = null,
        public readonly ?string $email = null,
        public readonly ?string $phone = null,
        public readonly ?int $status = null,
        public readonly ?string $remark = null,
        public readonly ?array $roleIds = null,
        public readonly ?array $deptIds = null,
        public readonly ?array $postIds = null,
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
            username: InputField::string($raw, 'username'),
            password: InputField::string($raw, 'password', false, false),
            nickname: InputField::string($raw, 'nickname'),
            avatar: InputField::string($raw, 'avatar'),
            email: InputField::string($raw, 'email'),
            phone: InputField::string($raw, 'phone'),
            status: InputField::enumInt($raw, 'status', self::STATUS),
            remark: InputField::string($raw, 'remark'),
            roleIds: InputField::intList($raw, 'role_ids'),
            deptIds: InputField::intList($raw, 'dept_ids'),
            postIds: InputField::intList($raw, 'post_ids'),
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

        if ($this->username !== null) {
            $data['username'] = $this->username;
        }
        if ($this->password !== null) {
            $data['password'] = $this->password;
        }
        if ($this->nickname !== null) {
            $data['nickname'] = $this->nickname;
        }
        if ($this->avatar !== null) {
            $data['avatar'] = $this->avatar;
        }
        if ($this->email !== null) {
            $data['email'] = $this->email;
        }
        if ($this->phone !== null) {
            $data['phone'] = $this->phone;
        }
        if ($this->status !== null) {
            $data['status'] = $this->status;
        }
        if ($this->remark !== null) {
            $data['remark'] = $this->remark;
        }
        if ($this->roleIds !== null) {
            $data['role_ids'] = $this->roleIds;
        }
        if ($this->deptIds !== null) {
            $data['dept_ids'] = $this->deptIds;
        }
        if ($this->postIds !== null) {
            $data['post_ids'] = $this->postIds;
        }

        return $data;
    }
}
