<?php

declare(strict_types=1);

namespace Cccms\Test;

use think\facade\Db;
use Throwable;

/**
 * 集成测试的统一夹具：**标记隔离 + 一定有清理**。
 *
 * 为什么需要它：需要库的用例原本各写一套「marker 字符串 + $cleanup 闭包」，
 * 而这套样板有两个共同的坑：
 *   1. 断言失败会直接抛出，`$cleanup()` 根本走不到 —— 脏数据留在库里，
 *      下一次跑测试时又影响别的用例（表现为「有时过一个、有时不过」）；
 *   2. 每处都要记得把 marker 写进某个列，漏一处就只能靠手工扫表。
 *
 * 本类把清理挂在析构上（用例闭包返回 / 抛异常都会释放），因此**不需要 try/finally**；
 * 显式调用 `cleanup()` 只是为了让清理点更早、更好读，重复调用是幂等的。
 *
 * 用法：
 *   $fx = Fixture::make('role');                       // marker 带随机串，跑两次也不冲突
 *   $id = $fx->insert('role', $fx->stamp([...], 'name')); // 自动记 id，析构时按 id 删
 *   $fx->purge('user_role', 'role_id', (string)$id);      // 关联表按值删（兜底）
 *   $full = $fx->table('itest_demo', '`id` bigint ...');  // 临时表，析构时 DROP
 */
final class Fixture
{
    /** @var array<string, list<int|string>> 表名 => 待删除的主键 */
    private array $rows = [];

    /** @var list<array{0:string,1:string,2:string}> [表名, 列名, 值] */
    private array $purges = [];

    /** @var list<string> 本用例创建的临时表（完整表名） */
    private array $tables = [];

    private bool $cleaned = false;

    private function __construct(private readonly string $marker)
    {
    }

    /**
     * 创建一份夹具。
     *
     * 标记里带随机串：同一用例被反复执行、或并行跑多个进程时互不干扰；
     * 排查脏数据时也能一眼看出是测试写的（`__itest__` 前缀）。
     */
    public static function make(string $tag): self
    {
        return new self('__itest__' . $tag . '__' . bin2hex(random_bytes(4)));
    }

    public function marker(): string
    {
        return $this->marker;
    }

    /**
     * 把标记写进指定列（通常是 username / name / title 这类唯一或可索引的列）。
     *
     * @param array<string,mixed> $row
     */
    public function stamp(array $row, string ...$columns): array
    {
        foreach ($columns as $column) {
            $row[$column] = $this->marker;
        }

        return $row;
    }

    /**
     * 插入一行并登记主键（析构时按 id 删除）。
     *
     * @param array<string,mixed> $row
     */
    public function insert(string $table, array $row): int
    {
        $id = (int)Db::name($table)->insertGetId($row);
        if ($id > 0) {
            $this->rows[$table][] = $id;
        }

        return $id;
    }

    /**
     * @param list<array<string,mixed>> $rows
     */
    public function insertAll(string $table, array $rows): int
    {
        if ($rows === []) {
            return 0;
        }

        return (int)Db::name($table)->insertAll($rows);
    }

    /** 登记一个已知主键（例如由被测代码创建、但需要测试负责清理的行） */
    public function track(string $table, int|string $id): void
    {
        $this->rows[$table][] = $id;
    }

    /**
     * 兜底清理：按「列 = 值」删除。
     *
     * 用于关联表（`user_role` 这类没有独立 id、或 id 与业务无关的表）——
     * 主键清理覆盖不到它们，漏掉会在下一次运行时让断言看到多出来的关系。
     */
    public function purge(string $table, string $column, string $value): void
    {
        $this->purges[] = [$table, $column, $value];
    }

    /**
     * 建一张临时表（先 DROP 再 CREATE），返回**带前缀的完整表名**。
     *
     * 用独立表而不是业务表：备份 / 还原这类用例必须能整表读写，
     * 落到真实业务表上会把「测试数据」变成「线上数据」。
     *
     * @param string $columns 括号内的列定义（不含外层括号）
     */
    public function table(string $name, string $columns): string
    {
        $full = (string)Db::connect()->getConfig('prefix') . $name;
        Db::execute('DROP TABLE IF EXISTS `' . $full . '`');
        Db::execute(
            'CREATE TABLE `' . $full . '` (' . $columns
            . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
        $this->tables[] = $full;

        return $full;
    }

    /** 立即清理（幂等；析构时还会再兜一次，先清理过的不会被重复删） */
    public function cleanup(): void
    {
        if ($this->cleaned) {
            return;
        }
        $this->cleaned = true;

        foreach ($this->rows as $table => $ids) {
            if ($ids === []) {
                continue;
            }
            try {
                Db::name($table)->whereIn('id', $ids)->delete();
            } catch (Throwable) {
                // 表可能已被用例自己删掉（备份 / 还原场景），清理失败不该盖住真实断言结果
            }
        }

        foreach ($this->purges as [$table, $column, $value]) {
            try {
                Db::name($table)->where($column, $value)->delete();
            } catch (Throwable) {
            }
        }

        foreach ($this->tables as $full) {
            try {
                Db::execute('DROP TABLE IF EXISTS `' . $full . '`');
            } catch (Throwable) {
            }
        }

        $this->rows = [];
        $this->purges = [];
        $this->tables = [];
    }

    /** 用例闭包结束（正常返回或抛异常）时自动清理 */
    public function __destruct()
    {
        $this->cleanup();
    }
}
