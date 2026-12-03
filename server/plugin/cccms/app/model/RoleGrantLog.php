<?php

declare(strict_types=1);

namespace plugin\cccms\app\model;

/**
 * 角色授权变更流水。
 *
 * 只追加、不修改：写入走 {@see \plugin\cccms\app\logic\RoleGrantRecorder}，
 * 查询走 `RoleLogic::grantLogs()`。
 *
 * `$dataScope = false` 是刻意的：谁能看流水由「角色查看」权限控制，
 * 不再叠一层行级过滤 —— 否则同一角色的变更记录会因为操作人所在部门不同
 * 而看不全，恰恰在最需要查清的时候缺一块。
 */
final class RoleGrantLog extends BaseModel
{
    /** @var string */
    protected $name = 'role_grant_log';

    /**
     * 只有 create_time，交给数据库默认值
     *
     * @var string|bool
     */
    protected $autoWriteTimestamp = false;

    /** 授权流水不参与行级数据权限（见类注释） */
    protected $dataScope = false;

    /** 默认参与数据权限（$dataScope = true） */
    /**
     * 没有 delete_time 列
     *
     * @var string|bool
     */
    protected $deleteTime = false;
}
