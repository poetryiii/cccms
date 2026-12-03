<?php

declare(strict_types=1);

namespace plugin\cccms\support;

use think\facade\Db;
use Throwable;

/**
 * 孤儿行扫描（`cccms:doctor` 的 `orphan` 分组）。
 *
 * 背景（docs/审查结果汇总 §3.3）：全库 0 个 `FOREIGN KEY`，关联表的完整性完全靠
 * 应用层补丁维持 —— `RecycleLogic` 手工清一层，新增一条删除路径就必然漏一条。
 * 没有外键不等于不能检查：关系是已知的，用一条 `LEFT JOIN ... WHERE p.id IS NULL`
 * 就能把「指向不存在父行」的数据找出来。
 *
 * ## 为什么是 warn 而不是 error
 *
 * 孤儿行是**存量数据问题**，不是代码结构问题：报 error 会让所有开发在拿到历史库时
 * 无法通过门禁，从而学会忽略这条门禁。清理需要人工确认（有些孤儿是历史迁移留下的，
 * 直接删可能丢审计信息），所以这里只报「哪张表、哪个方向、示例 id」。
 *
 * ## 只覆盖确定的关系
 *
 * 关系写死在 `RELATIONS`，不做「按列名猜外键」——猜错会制造噪音，而噪音会让门禁失效。
 * 新增关联表时在这里补一行即可（这也是它的作用：把「谁该清谁」显式化）。
 */
final class OrphanChecker
{
    /**
     * 子表 => [子列, 父表, 父列]。
     *
     * 只收「按应用层约定必须存在父行」的关系；`sys_role_resource.resource_id` 这类
     * 多态列（可能是 id，也可能是业务键）故意不收：它会误报。
     */
    private const RELATIONS = [
        ['sys_user_role',     'user_id', 'sys_user', 'id'],
        ['sys_user_role',     'role_id', 'sys_role', 'id'],
        ['sys_user_dept',     'user_id', 'sys_user', 'id'],
        ['sys_user_dept',     'dept_id', 'sys_dept', 'id'],
        ['sys_role_node',     'role_id', 'sys_role', 'id'],
        // 注意：sys_role_node.node 存的是 slug 字符串（不是 id），不能当外键检查
        ['sys_role_resource', 'role_id', 'sys_role', 'id'],
        ['sys_dept_role',     'dept_id', 'sys_dept', 'id'],
        ['sys_dept_role',     'role_id', 'sys_role', 'id'],
        // 附件挂载：附件彻底删除时由 RecycleLogic 清理，漏清就会指向不存在的附件
        ['sys_file_relation', 'file_id', 'sys_file', 'id'],
    ];

    /** 每个方向最多报几个示例 id（够定位即可，不拉全量） */
    private const SAMPLE = 5;

    /**
     * 关系清单（供体检输出与用例核对：清单指向不存在的表/列时，扫描会静默跳过，
     * 门禁就变成"看起来过了、其实没查"）。
     *
     * @return array<int,array{0:string,1:string,2:string,3:string}>
     */
    public static function relations(): array
    {
        return self::RELATIONS;
    }

    /**
     * @return array<int,array{level:string,file:string,line:int,msg:string}>
     */
    public static function check(): array
    {
        $findings = [];

        foreach (self::RELATIONS as [$child, $childCol, $parent, $parentCol]) {
            $samples = self::samples($child, $childCol, $parent, $parentCol);
            if ($samples === null || $samples === []) {
                continue;
            }

            $preview = implode(', ', array_slice($samples, 0, self::SAMPLE));
            $findings[] = [
                'level' => 'warn',
                'file'  => '-',
                'line'  => 0,
                'msg'   => "{$child}.{$childCol} 存在指向不存在 {$parent}.{$parentCol} 的孤儿行"
                    . "（示例：{$preview}）：删除父行时漏清理，建议补级联或在删除逻辑里一并清理",
            ];
        }

        return $findings;
    }

    /**
     * 取若干孤儿值；表 / 列不存在或查库失败返回 null（升级过程中不该因此崩掉）。
     *
     * @return array<int,string>|null
     */
    private static function samples(string $child, string $childCol, string $parent, string $parentCol): ?array
    {
        try {
            // 两处 think-orm 的坑（踩过：都会抛异常、被下面的 catch 吞掉，表现为「一直通过」）：
            //   1. join 只有 (table, condition, bind)，没有 Laravel 的四参数写法；
            //   2. 别名必须用 alias() / "表 别名"（空格），写 "表 AS 别名" 会被当成表名 `AS`。
            // 用例里专门构造一条孤儿行来兜住这两类退化。
            $rows = Db::table($child)
                ->alias('c')
                ->leftJoin("{$parent} p", "p.{$parentCol} = c.{$childCol}")
                ->whereNull("p.{$parentCol}")
                ->where("c.{$childCol}", '<>', '')
                ->limit(self::SAMPLE * 4)
                ->column("c.{$childCol}");

            return array_values(array_unique(array_map('strval', $rows)));
        } catch (Throwable) {
            return null;
        }
    }
}
