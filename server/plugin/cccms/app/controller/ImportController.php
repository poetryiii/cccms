<?php

declare(strict_types=1);

namespace plugin\cccms\app\controller;

use plugin\cccms\app\logic\ImportLogic;
use plugin\cccms\basic\BaseController;
use plugin\cccms\support\attribute\NoAuth;
use plugin\cccms\support\attribute\Restrict;
use plugin\cccms\support\ImportTask;
use Webman\Http\Request;
use Webman\Http\Response;

/**
 * 统一导入（模板下载 / 行级校验 / 异步执行 / 结果下载）。
 *
 * 与 `ExportController` 同一口径：五个动作都是 `#[NoAuth]`（登录即可），
 * 任务与结果按 `user_id` 归属校验；「谁能导这个模块」由各模块自己的导入入口把关
 * （例如 `cccms:dict:import` 这类节点挂在该模块的页面入口上，而不是挂在这层框架上）。
 *
 * 这样拆的理由：导入框架是**公共能力**，不该为每个模块再长一份权限节点；
 * 权限属于业务入口，框架只保证「文件是我传的、结果只有我能拿」。
 */
class ImportController extends BaseController
{
    /** 下载模板：表头 + 示例行，用户照填后上传 */
    #[NoAuth(title: '下载导入模板')]
    public function template(Request $request): Response
    {
        return ImportLogic::template((string)$request->get('type', ''));
    }

    /** 校验上传文件：返回令牌 + 行级错误（不写库） */
    #[NoAuth(title: '校验导入文件')]
    #[Restrict(methods: ['POST'], fields: ['type'])]
    public function validate(Request $request): Response
    {
        return $this->ok(ImportLogic::validate(
            (string)$request->post('type', ''),
            $request->file('file')
        ));
    }

    /** 发起导入：投递异步作业，返回作业 ID */
    #[NoAuth(title: '发起导入')]
    #[Restrict(methods: ['POST'], fields: ['type', 'token'])]
    public function execute(Request $request): Response
    {
        return $this->ok(ImportLogic::execute(
            (string)$request->post('type', ''),
            (string)$request->post('token', '')
        ));
    }

    /** 任务状态（含成功 / 跳过 / 失败行数，失败时带作业错误） */
    #[NoAuth(title: '导入任务状态')]
    public function status(Request $request): Response
    {
        return $this->ok(ImportTask::status((int)$request->get('id', 0), $request->user->id));
    }

    /** 下载结果报告（失败行的行号、列、值与原因） */
    #[NoAuth(title: '下载导入结果')]
    public function download(Request $request): Response
    {
        return ImportTask::download((int)$request->get('id', 0), $request->user->id);
    }
}
