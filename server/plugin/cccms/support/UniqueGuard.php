<?php

declare(strict_types=1);

namespace plugin\cccms\support;

use plugin\cccms\app\model\BaseModel;

/**
 * 唯一值查重（用户名 / 角色标识 / 岗位编码 / 租户标识与域名）。
 *
 * 口径统一为：**绕过全部作用域** + `withTrashed()` + 可选的「排除自身」。
 *
 * 为什么必须这样查：
 *   - 软删除行仍占用该值，不带 `withTrashed()` 会把「回收站里已占用」误报成可用；
 *   - 绕过全局作用域后必须自己决定查重范围，漏掉条件就会误报冲突或撞 1062。
 *
 * 提示文案由调用方给 key：各模块的「已存在 / 在回收站」措辞不同，
 * 且刻意不给「是否存在」的明确答复（避免被用来探测他人取值）。
 */
final class UniqueGuard
{
    /**
     * 唯一索引**仍是全局键**的表（不含 tenant_id）。
     *
     * `user` 是刻意保留的例外：登录入口没有租户选择步骤，同名账号会让
     * `AuthLogic::attempt()` 的跨租户 `find()` 变得不确定（见 schema.sql 注释）。
     * 因此这里的查重也必须跨租户，否则会漏判、插入时撞 1062。
     */
    private const GLOBAL_UNIQUE_TABLES = ['user'];

    /**
     * @param class-string<BaseModel> $modelClass 目标模型类名
     * @param array<string,string>    $params     文案插值（如 `['code' => $code]`）
     */
    public static function assertFree(
        string $modelClass,
        string $column,
        string $value,
        int $excludeId,
        string $existsKey,
        string $trashedKey,
        array $params = [],
        int $code = ErrorCode::PARAM_INVALID
    ): void {
        if ($value === '') {
            // 必填校验由调用方负责：各模块的 required 文案与豁免条件不同
            return;
        }

        $query = $modelClass::withoutAllScopes('唯一索引需绕过作用域显式按生效租户判定')
            ->withTrashed()
            ->where($column, $value);

        if ($excludeId > 0) {
            $query->where('id', '<>', $excludeId);
        }

        $exist = $query->find();
        if (!$exist) {
            return;
        }

        throw new ApiException(
            !empty($exist->delete_time) ? I18n::t($trashedKey, $params) : I18n::t($existsKey),
            $code
        );
    }
}
