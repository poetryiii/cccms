<?php

declare(strict_types=1);

namespace plugin\cccms\support\input;

use Webman\Http\Request;

/**
 * 用户新增入参（`UserController::save` → `UserLogic::create`）。
 *
 * 字段集合与 `UserLogic::FIELDS`、`UserController::WRITABLE_WITH_RELATIONS` 同一份口径：
 * 前 8 个是 `sys_user` 的可写列，`role_ids` / `dept_ids` / `post_ids` 是关联表数组
 * （不是表列，由 Logic 摘出来单独同步）。
 *
 * `password` 是唯一**不去空白**的字段：密码里的首尾空格是有效字符，裁剪等于改密码。
 */
final class UserSaveInput
{
    /** 状态位（与 `ck_user_status` 的 CHECK 约束同一口径） */
    private const STATUS = [0, 1];

    /**
     * @param list<int>|null $roleIds
     * @param list<int>|null $deptIds
     * @param list<int>|null $postIds
     */
    public function __construct(
        public readonly string $username,
        public readonly string $password,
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

    /** HTTP 入口：只读 `$request->post()`（白名单键在构造时逐个取，不在值对象里保存原始数组） */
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
            username: (string)InputField::string($raw, 'username', true),
            password: (string)InputField::string($raw, 'password', true, false),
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
     * 可写字段（给 Logic 用）。未提供的可选字段**不下发**，交给库表默认值。
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $data = [
            'username' => $this->username,
            'password' => $this->password,
        ];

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
