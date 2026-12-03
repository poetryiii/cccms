<?php

declare(strict_types=1);

namespace plugin\cccms\app\model;

/**
 * 业务变更事实（改前 / 改后）。
 *
 * 只追加、不修改：写入走 {@see \plugin\cccms\support\ChangeLog}，查询走它的 `timeline()`。
 *
 * `$dataScope = false` 是刻意的：能不能看某条流水由「业务页面的权限」决定，
 * 不再叠一层行级过滤 —— 否则同一条数据的变更记录会因操作人所在部门不同而看不全，
 * 恰好在最需要查清的时候缺一块（与 `RoleGrantLog` 同一判断）。
 */
final class ChangeLog extends BaseModel
{
    /** @var string */
    protected $name = 'change_log';

    /** 只有 create_time，交给数据库默认值 */
    protected $autoWriteTimestamp = false;

    /** 审计事实不参与行级数据权限（见类注释） */
    protected $dataScope = false;

    /** 默认参与数据权限（$dataScope = true） */
    /** 没有 delete_time 列 */
    protected $deleteTime = false;

    /** 两个 JSON 列按数组进出，业务侧不必自己 encode/decode */
    protected $json = ['before_value', 'after_value'];

    /** JSON 解码成关联数组（默认会转成对象，前端拿到的结构不稳定） */
    protected $jsonAssoc = true;
}
