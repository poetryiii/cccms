<?php

declare(strict_types=1);

namespace plugin\cccms\support\Import;

/**
 * 导入执行器：拿到**已通过校验、已规范化**的行，负责真正写库。
 *
 * 契约边界（框架与业务的唯一接缝）：
 *   - 框架保证：表头已对齐、必填/类型/枚举/长度/文件内重复都已校验，
 *     传进来的是 `列名 => 值`，枚举已换成 `value`，`bool` 已换成 `'1' / '0'`；
 *   - 执行器负责：查库、去重（跨批次/历史数据）、事务、写库，并**逐行**报告结果；
 *   - 执行器不许抛异常表示「某一行失败」——那是返回值里的 `failed`；
 *     抛异常表示整批无法执行（表被删、权限不足），会触发作业重试。
 */
interface Handler
{
    /**
     * @param array<int,array{line:int,data:array<string,string>}> $rows
     *        `line` 是文件行号（表头为 1），失败时原样带回，报告据此定位；`data` 是规范化后的列值
     * @return array{success:int,skip:int,failed:array<int,array{row:int,column?:string,value?:string,message:string}>}
     */
    public function execute(array $rows): array;
}
