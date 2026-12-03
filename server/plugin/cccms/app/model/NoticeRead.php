<?php

declare(strict_types=1);

namespace plugin\cccms\app\model;

/** 通知公告已读记录（关联表，无时间戳与软删除）。 */
class NoticeRead extends BaseModel
{
    /** @var string */
    protected $name = 'notice_read';

    /** @var string|bool */
    protected $autoWriteTimestamp = false;

    /** @var string|bool */
    protected $deleteTime = false;

    protected $dataScope = false;
}
