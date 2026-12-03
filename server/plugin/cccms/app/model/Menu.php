<?php

declare(strict_types=1);

namespace plugin\cccms\app\model;

class Menu extends BaseModel
{
    /**
     * 菜单即权限节点：标识 / 状态变化会改变鉴权结果
     *
     * @var bool
     */
    protected $invalidatesRbac = true;

    /** @var string */
    protected $name = 'menu';

    /** 权限节点树：按角色隔离，与数据权限正交（perm-scan / menu-sync 也会直接查它） */
    protected $dataScope = false;
}
