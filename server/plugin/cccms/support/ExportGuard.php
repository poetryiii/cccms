<?php

declare(strict_types=1);

namespace plugin\cccms\support;

/**
 * 导出与列表同源（序号 92）：默认套字段权限，导出原值必须显式持有「脱敏例外」权限点。
 *
 * ## 为什么要有这一层
 *
 * 列表出参由模型 / Logic 统一过 `DataScope::applyFieldRules()`，而导出是**另一条路径**：
 * 各自手写列清单、各自 `select()`，很容易变成「列表里打码，导出的 CSV 里是明文」——
 * 一条不用攻破任何鉴权的批量泄露通道，而且导出文件会被下载、转发、留档。
 *
 * 所以口径定死在这里：
 *   1. 被字段级规则 `hidden` 的列**整列不出现**（不是「列在值空」，那会被当成数据缺失）；
 *   2. 其余列的值仍按规则掩码 / 加密，与列表看到的一致；
 *   3. 只有显式授予 `cccms:export:raw`（脱敏例外）才拿到原值 —— 该节点由
 *      `PermScanner::extraButtons()` 生成，可按角色授权、可按审计追责。
 *
 * 空值语义：`rawAllowed()` 在**执行期**按当前身份判定，导出任务由 `ExportTask::asApplicant()`
 * 还原成发起者身份执行，所以「发起时有权限、执行前被收回」会安全地退化为脱敏导出。
 */
final class ExportGuard
{
    /** 脱敏例外：持有它才允许导出未打码的原值 */
    public const PERMISSION_RAW = 'cccms:export:raw';

    /** 允许导出原值（超管天然持有；见 `exportButtons()` 的授权界面） */
    public static function rawAllowed(): bool
    {
        $user = DataScope::currentUser();

        return $user !== null && $user->hasPermission(self::PERMISSION_RAW);
    }

    /**
     * 由「列清单」算出本次导出实际导出的列。
     *
     * 列清单形状：`[[列头, [来源字段...]], ...]`，一列可以合并多个字段
     * （如「操作」= title + message）；**任一**来源字段被隐藏，整列不导出。
     *
     * @param  array<int,array{0:string,1:array<int,string>}> $columns
     * @return array{columns:list<string>,keep:list<int>}
     */
    public static function layout(array $columns, string $table): array
    {
        $hidden  = self::rawAllowed() ? [] : DataScope::hiddenFields($table);
        $headers = [];
        $keep    = [];

        foreach ($columns as $index => [$label, $fields]) {
            if ($hidden !== [] && array_intersect($fields, $hidden) !== []) {
                continue;
            }
            $headers[] = $label;
            $keep[]    = $index;
        }

        return ['columns' => $headers, 'keep' => $keep];
    }

    /**
     * 单行数据过字段级规则（掩码 / 加密 / 隐藏），返回新行。
     *
     * 隐藏字段由列裁剪负责（见 `layout()`），这里只处理「列还在、值要打码」的场景；
     * 两条一起用才是完整口径。
     *
     * @param  array<string,mixed> $row
     * @return array<string,mixed>
     */
    public static function row(array $row, string $table): array
    {
        if (self::rawAllowed()) {
            return $row;
        }

        DataScope::applyFieldRules($row, $table);

        return $row;
    }

    /**
     * 按保留的列下标裁剪单元格（导出行与表头同一套 `keep`）。
     *
     * @param  array<int,string> $cells
     * @param  list<int>         $keep
     * @return array<int,string>
     */
    public static function cells(array $cells, array $keep): array
    {
        $out = [];
        foreach ($keep as $index) {
            $out[] = $cells[$index] ?? '';
        }

        return $out;
    }
}
