<?php

declare(strict_types=1);

namespace Tests\Factory;

use think\facade\Db;

/**
 * 测试数据工厂基类。
 *
 * ## 为什么要有
 *
 * 以前的集成用例靠「库里已有种子数据」：换个环境（空库 / 别人改过种子）就红，
 * 而且多个用例共用同一行数据时，谁改了 status 谁就把别人搞挂 —— 报错信息还指向
 * 无关的断言。工厂把「造数据」变成一行调用，用例只表达自己的前置条件。
 *
 * ## 两条约定
 *
 *  1. **make() 不落库、create() 落库**：写用例时先想清楚是否真的需要持久化；
 *     `make()` 适合校验纯函数入参，`create()` 配合事务回滚（见 DatabaseTestCase）。
 *  2. **默认值必须"合法且平凡"**：能通过 CHECK 约束、能登录、无副作用。
 *     用例只在需要强调差异时传 override，读起来才像「前置条件」而不是「一堆魔法值」。
 */
abstract class Factory
{
    /** 全局自增序列：保证 username / code 这类唯一键不会撞车（并行 + 多次调用都安全） */
    private static int $sequence = 0;

    /** 真实表名（不含前缀，think-orm 会补 `sys_` 之类的配置前缀） */
    abstract protected static function table(): string;

    /**
     * 一行的默认值。
     *
     * @return array<string,mixed>
     */
    abstract protected static function defaults(): array;

    protected static function nextSequence(): int
    {
        return ++self::$sequence;
    }

    /**
     * 构造一行数据（不落库）。
     *
     * @param  array<string,mixed> $override
     * @return array<string,mixed>
     */
    public static function make(array $override = []): array
    {
        return array_merge(static::defaults(), $override);
    }

    /**
     * 插入一行并返回「id + 实际写入的字段」。
     *
     * 返回数组而不是模型对象：用例大多只需要断言字段值，模型会带上作用域与
     * 类型转换（`$type` / 时间格式化），反而看不出库里真正存了什么。
     *
     * @param  array<string,mixed> $override
     * @return array<string,mixed>
     */
    public static function create(array $override = []): array
    {
        $data = static::make($override);
        $id = (int)Db::name(static::table())->insertGetId($data);

        return array_merge($data, ['id' => $id]);
    }
}
