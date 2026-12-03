<?php

declare(strict_types=1);

namespace plugin\cccms\app\model;

/**
 * 机器身份（API Key）。
 *
 * 软删除 + 租户隔离 + 「仅本人」数据范围：用户只能看到自己创建的 key，
 * 租户之间互相不可见（校验前的那次直查显式跳出全部作用域，见 `support\ApiKey::row()`）。
 */
class ApiKey extends BaseModel
{
    protected $name = 'api_key';
    /** 密钥哈希永不出参；`scopes` 由 Logic 解码后覆盖 */
    protected $hidden = ['secret_hash'];

    /** 「仅本人」= 我创建的 key */
    protected $dataScope = [
        'owner' => 'user_id',
    ];
}
