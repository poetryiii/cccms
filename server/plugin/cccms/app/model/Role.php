<?php

declare(strict_types=1);

namespace plugin\cccms\app\model;

class Role extends BaseModel
{
    /**
     * 角色标识 / 状态 / 层级变化会影响权限判定：写后自动作废缓存
     *
     * @var bool
     */
    protected $invalidatesRbac = true;

    /** @var string */
    protected $name = 'role';

    /** 参与多租户隔离：角色（含其档位与节点授权）按租户各自维护 */
    /** 组织架构数据：不登记受控表，也不走预设基线 */
    protected $dataScope = false;
}
