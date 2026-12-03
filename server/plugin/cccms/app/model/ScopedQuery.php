<?php

declare(strict_types=1);

namespace plugin\cccms\app\model;

use plugin\cccms\support\ApiException;
use plugin\cccms\support\DataScope;
use plugin\cccms\support\ErrorCode;
use plugin\cccms\support\I18n;
use plugin\cccms\support\PermissionCache;
use think\db\Query;
use think\Model;

/**
 * 带「写入字段级规则」的查询构造器（`BaseModel::$query` 指向它）。
 *
 * 读取范围由 `BaseModel::scopeDataScope()`（全局作用域）负责；
 * **写入**由这里兜底：把当前用户不可写的字段（`hidden` / `mask` / `encrypt` / `readonly`）
 * 从 insert / update / save 的数据里剔除，避免掩码值、密文、空值被写回库里。
 *
 * 为什么放在查询层，而不是模型事件：
 *   1. 业务写入都是 `Model::where(...)->update()` 这类**构造器调用**，模型事件不会触发，
 *      写在事件里等于没生效；
 *   2. 字段级规则按人 / 按角色动态变化，配置期拿不到「当前用户」，只能在执行期判断。
 *
 * 超管与无用户场景（CLI、登录链路）在 `DataScope::applyWriteRules()` 里直接放行。
 */
final class ScopedQuery extends Query
{
    /** @param array<string, mixed> $data */
    public function insert(array $data = [], bool $getLastInsID = false)
    {
        if ($data === []) {
            $this->protectOptionData();
        } else {
            $this->protect($data);
        }

        $result = parent::insert($data, $getLastInsID);
        $this->invalidateRbacAfterWrite();

        return $result;
    }

    /** @param array<string, mixed> $dataSet */
    public function insertAll(array $dataSet = [], int $limit = 0): int
    {
        foreach ($dataSet as &$row) {
            if (is_array($row)) {
                $this->protect($row);
            }
        }
        unset($row);

        $affected = parent::insertAll($dataSet, $limit);
        if ($affected > 0) {
            $this->invalidateRbacAfterWrite();
        }

        return $affected;
    }

    /**
     * 更新，并区分「值没变」与「没写中」。
     *
     * `update()` 返回 0 有两种含义：
     *   1. 目标行的值本来就等于新值（MySQL 默认返回"改变的行数"）—— 正常；
     *   2. WHERE 没命中任何行 —— 在数据权限场景下意味着"行已不在你的范围"（并发被移出部门、
     *      被他人删除），此时接口若回「更新成功」，前端刷新后数据没变，是最难排查的一类问题。
     *
     * 因此在 0 行时用**克隆的查询**再数一次：数到 0 就说明是第 2 种，直接 409。
     * 只有 0 行才会多这一次查询，正常路径没有额外开销。
     *
     * @param array<string, mixed> $data
     */
    public function update(array $data = []): int
    {
        if ($data === []) {
            $this->protectOptionData();

            return parent::update($data);
        }

        $this->protect($data);

        // update() 会消费查询条件，先留一份用于复核
        $probe = clone $this;

        $affected = parent::update($data);

        if ($affected === 0 && (int)$probe->count() === 0) {
            throw new ApiException(I18n::t('common.update_no_effect'), ErrorCode::CONFLICT);
        }

        $this->invalidateRbacAfterWrite();

        return $affected;
    }

    /** @param array<string, mixed> $data */
    public function save(array $data = [], bool $forceInsert = false)
    {
        if ($data === []) {
            $this->protectOptionData();
        } else {
            $this->protect($data);
        }

        $result = parent::save($data, $forceInsert);
        $this->invalidateRbacAfterWrite();

        return $result;
    }

    /**
     * 删除后自动失效（`Model::whereIn(...)->delete()` 是所有关系表清空路径的入口）。
     *
     * `$data` 语义与父类一致：`true` = 强制物理删除，数组 / 标量 = AR 模式主键条件。
     */
    public function delete($data = null): int
    {
        $affected = parent::delete($data);
        if ($affected > 0) {
            $this->invalidateRbacAfterWrite();
        }

        return $affected;
    }

    /**
     * 剔除当前用户不可写的字段（无用户 / 超管时原样放行）。
     *
     * 放在查询层而不是模型事件：业务写入都是 `Model::where(...)->update()` / `insertGetId()`
     * 这类构造器调用，模型事件不会触发，写在事件里等于没生效。
     *
     * @param array<string, mixed> $data
     */
    private function protect(array &$data): void
    {
        if ($data === [] || !$this->model instanceof BaseModel) {
            return;
        }

        DataScope::applyWriteRules($data, $this->model->getName());
    }

    /**
     * 写入成功后作废权限缓存（由模型声明 `$invalidatesRbac = true`）。
     *
     * 放在查询层而不是模型事件，原因同上：业务写入都是构造器调用，模型事件不会触发。
     * 关系表（user_role / role_node）的 `delete()` + `insertAll()` 也在这里统一兜住，
     * 所以 `RelationSync::replace()` 不需要各自记得调 `bump()`。
     */
    private function invalidateRbacAfterWrite(): void
    {
        $model = $this->model;
        if ($model instanceof BaseModel && $model->invalidatesRbac()) {
            PermissionCache::bump();
        }
    }

    /** `Model::save()` 这条路走的是 `options['data']`，同样要过一遍 */
    private function protectOptionData(): void
    {
        $data = $this->options['data'] ?? null;
        if (!is_array($data) || $data === []) {
            return;
        }

        $this->protect($data);
        $this->options['data'] = $data;
    }
}
