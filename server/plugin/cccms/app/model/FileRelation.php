<?php

declare(strict_types=1);

namespace plugin\cccms\app\model;

/**
 * 附件—业务对象关联（序号 45）。
 *
 * 为什么单开一张表而不是在 `sys_file` 上加 `owner_type / owner_id`：
 * 同一个附件可能被多处引用（合同 + 工单 + 用户头像复用同一份去重后的对象），
 * 单列只能表达「属于谁」，表达不了「被哪些对象引用」，解挂时还会牵连别的业务。
 *
 * 关联表**不参与数据权限**：可见性由「引用的业务对象」和「附件本身」共同决定，
 * 关联行本身不含业务数据；给它配行级规则只会让「解挂」变成看不到就删不掉。
 */
class FileRelation extends BaseModel
{
    /** @var string */
    protected $name = 'file_relation';

    /** 参与多租户隔离：关联行必须落在附件所属租户 */
    /** 基础设施表：不做行级数据范围（见类注释） */
    protected $dataScope = false;

    /** 解挂即删除，不进回收站（恢复业务对象时按业务数据重新挂载） */
    protected $deleteTime = false;

    /** 只有 create_time，没有 update_time：时间戳交给调用方显式写入 */
    protected $autoWriteTimestamp = false;
}
