<?php

declare(strict_types=1);

namespace plugin\cccms\app\controller;

use plugin\cccms\app\logic\TrackLogic;
use plugin\cccms\basic\BaseController;
use plugin\cccms\support\attribute\NoAuth;
use plugin\cccms\support\attribute\Permission;
use plugin\cccms\support\attribute\Restrict;
use plugin\cccms\support\input\TrackEventInput;
use Webman\Http\Request;
use Webman\Http\Response;

/**
 * 业务埋点：上报（前端）+ 统计（运维侧）。
 *
 * ## 上报为什么用 `#[NoAuth]`
 *
 * 埋点属于「登录后所有角色都会触发」的行为，给它挂权限节点等于让普通用户上报不了。
 * `NoAuth` = 需要登录、但不需要具体权限；匿名事件（登录页白屏）由
 * `ClientErrorController` 单独承载，不从这里进。
 *
 * ## 为什么批量
 *
 * 见 `TrackEventInput`：一次 2 秒窗口 / 20 条上限，避免把埋点变成全站最热的写接口。
 */
class TrackController extends BaseController
{
    /** 批量上报（前端 flush 时调用；单次最多 20 条） */
    #[NoAuth(title: '前端业务埋点')]
    #[Restrict(methods: ['POST'], fields: ['events'])]
    public function record(Request $request): Response
    {
        return $this->ok([
            'accepted' => TrackLogic::record(TrackEventInput::fromRequest($request), $request),
        ]);
    }

    /**
     * 埋点统计：事件分布 / 菜单 TOP / 每日量与异常率 / 零访问菜单。
     *
     * 复用「操作日志」菜单（`group: cccms:log`）下的独立按钮节点，不新增一级菜单 ——
     * 它回答的问题（哪个菜单没人用）与日志页面对「系统里发生了什么」的定位是同一类。
     */
    #[Permission(slug: 'cccms:track:stats', title: '查看业务埋点统计', group: 'cccms:log')]
    public function stats(Request $request): Response
    {
        return $this->ok(TrackLogic::stats((int)$request->get('days', 7)));
    }
}
