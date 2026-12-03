<?php

declare(strict_types=1);

namespace plugin\cccms\support\Import;

use plugin\cccms\support\Csv;

/**
 * 一份「导入定义」：某个业务模块的导入模板长什么样、每列怎么校验、谁来执行。
 *
 * ## 为什么定义是数据而不是代码
 *
 * 模板下载、行级校验、报告生成三件事都只依赖「列定义」，与业务无关。把它们绑在
 * 各模块的执行器里，就等于每个模块自己再写一遍表头对齐、必填校验、枚举换算 ——
 * 那正是「每个模块各造一个导入」的老路。所以这里只描述**列**，执行逻辑另放在
 * `Handler` 里，两者都不需要知道对方存在。
 *
 * 列定义字段：
 *   - `name`   列名（同时也是执行器收到的键，改了会影响业务代码）
 *   - `label`  表头文字（用户看到的那一列，也是模板里印的字）
 *   - `type`   `string` / `int` / `bool` / `enum`，默认 `string`
 *   - `required` 必填
 *   - `enum`   `值 => 文案`；导入时**值与文案都接受**（用户多半是照着下拉文案抄的）
 *   - `max`    最大长度（按字符计）
 *   - `unique` 文件内不允许重复（数据库层面的唯一性由执行器负责）
 *   - `hint`   模板说明行里的补充说明（可空）
 */
final class Definition
{
    /** @var array<int,string> */
    public readonly array $names;

    /** @var array<int,string> */
    public readonly array $labels;

    /**
     * @param string                         $type    导入类型标识（如 `cccms:dict_item`），前端按它发起
     * @param string                         $title   人类可读名（模板文件名、页面提示）
     * @param array<int,array<string,mixed>> $columns 列定义，见类注释
     * @param array<int,array<int,string>>   $sample  模板示例行（与 columns 顺序一致，可空）
     * @param string                         $handler 执行器类名（实现 `Import\Handler`）
     * @param int                            $maxRows 单次导入行数上限
     */
    public function __construct(
        public readonly string $type,
        public readonly string $title,
        public readonly array $columns,
        public readonly string $handler,
        public readonly array $sample = [],
        public readonly int $maxRows = Csv::MAX_ROWS,
    ) {
        $names  = [];
        $labels = [];
        foreach ($this->columns as $column) {
            $names[]  = (string)$column['name'];
            $labels[] = (string)$column['label'];
        }
        $this->names  = $names;
        $this->labels = $labels;
    }

    /** 模板表头：印的是 label，不是 name（name 是程序标识，用户看不懂） */
    public function headers(): array
    {
        return $this->labels;
    }

    /** @return array<string,mixed>|null */
    public function column(string $name): ?array
    {
        foreach ($this->columns as $column) {
            if ((string)$column['name'] === $name) {
                return $column;
            }
        }

        return null;
    }

    /** 某一列是否必填 */
    public function required(string $name): bool
    {
        return (bool)($this->column($name)['required'] ?? false);
    }

    /**
     * 执行器类名（构造时已校验实现 Handler，见 `Registry`）。
     *
     * @return class-string<Handler>
     */
    public function handlerClass(): string
    {
        return $this->handler;
    }
}
