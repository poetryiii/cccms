<?php

declare(strict_types=1);

namespace plugin\cccms\app\model;

class RoleNode extends BaseModel
{
    /**
     * 角色↔权限节点关系：增删即权限集合变化
     *
     * @var bool
     */
    protected $invalidatesRbac = true;

    /** @var string */
    protected $name = 'role_node';

    /**
     * 关联表没有时间戳列
     *
     * @var string|bool
     */
    protected $autoWriteTimestamp = false;

    /** 角色↔节点关联：不参与数据权限 */
    protected $dataScope = false;

    /**
     * 没有 delete_time 列
     *
     * @var string|bool
     */
    protected $deleteTime = false;
}
