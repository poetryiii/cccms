<?php

declare(strict_types=1);

namespace plugin\cccms\app\model;

/**
 * 角色 → 业务资源授权（`sys_role_resource`）。
 *
 * ## 为什么 `$dataScope = false`
 *
 * 授权表自身不能被行级规则过滤：否则「配了资源授权的管理员看不到自己刚配的授权」，
 * 与 `DataRule` / `DataScopeTable` 不参与数据权限是同一个道理。
 */
class RoleResource extends BaseModel
{
    /** @var string */
    protected $name = 'role_resource';
    protected $dataScope = false;

    /** 本表没有软删列：授权是整体替换，不做回收站 */
    protected $deleteTime = false;

    /** 本表只有 create_time，写入时不要让 ORM 自动补 update_time（列不存在） */
    protected $updateTime = false;
}
