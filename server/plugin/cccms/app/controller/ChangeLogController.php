<?php

declare(strict_types=1);

namespace plugin\cccms\app\controller;

use plugin\cccms\basic\BaseController;
use plugin\cccms\support\ApiException;
use plugin\cccms\support\attribute\Permission;
use plugin\cccms\support\ChangeLog;
use plugin\cccms\support\ErrorCode;
use plugin\cccms\support\I18n;
use Webman\Http\Request;
use Webman\Http\Response;

/**
 * 变更事实查询（按资源看时间线）。
 *
 * 与 `/log/*` 的关系：那边看「谁点了什么」，这边看「这条数据被改成了什么」。
 * 放在同一个权限组下（`cccms:log:*`）是因为受众相同 —— 都是排障与追责的人；
 * 单独开一个一级菜单不值当，它更多是被业务详情页的「变更记录」按钮复用。
 *
 * 只读：没有任何写入动作，历史由 `ChangeLog::record()` 在业务写操作里落。
 */
class ChangeLogController extends BaseController
{
    /**
     * 某条资源的变更时间线（最近的在前）。
     *
     * `resource_id` 用 query 而不是路径参数：同一资源的历史可能被批量操作写成 id=0，
     * 排查时经常先按 resource 看全部，再定位到某条。
     */
    #[Permission(slug: 'cccms:log:change', title: '查看变更记录', sort: 6)]
    public function timeline(Request $request): Response
    {
        $resource = trim((string)$request->get('resource', ''));
        if ($resource === '') {
            throw new ApiException(I18n::t('change_log.resource_required'), ErrorCode::PARAM_INVALID);
        }

        return $this->ok(ChangeLog::timeline(
            $resource,
            (int)$request->get('id', 0),
            (int)$request->get('limit', 50)
        ));
    }
}
