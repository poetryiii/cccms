<?php

declare(strict_types=1);

namespace plugin\cccms\app\controller;

use plugin\cccms\app\logic\CrontabLogic;
use plugin\cccms\basic\BaseController;
use plugin\cccms\support\attribute\Permission;
use plugin\cccms\support\attribute\Restrict;
use plugin\cccms\support\I18n;
use plugin\cccms\support\input\CrontabSaveInput;
use plugin\cccms\support\input\CrontabUpdateInput;
use plugin\cccms\support\Rest;
use Webman\Http\Request;
use Webman\Http\Response;

class CrontabController extends BaseController
{
    /** 可写列（与 CrontabLogic::FIELDS 同一份口径） */
    private const WRITABLE = [
        'name', 'group_name', 'expression', 'target', 'params',
        'status', 'overlap', 'long_running', 'timeout', 'retry_times', 'retry_interval', 'remark',
    ];

    /** 更新用：可写列 + 行标识 id（更新入口的 id 也在请求体里） */
    private const WRITABLE_UPDATE = [
        'name', 'group_name', 'expression', 'target', 'params',
        'status', 'overlap', 'long_running', 'timeout', 'retry_times', 'retry_interval', 'remark', 'id',
    ];

    #[Permission(slug: 'cccms:crontab:index', title: '定时任务列表')]
    public function index(Request $request): Response
    {
        return $this->ok(CrontabLogic::paginate($request->get()));
    }

    #[Permission(slug: 'cccms:crontab:targets', title: '可调度任务类')]
    public function targets(Request $request): Response
    {
        return $this->ok(CrontabLogic::targets());
    }

    #[Permission(slug: 'cccms:crontab:save', title: '新增定时任务')]
    #[Restrict(methods: ['POST'], fields: self::WRITABLE)]
    public function save(Request $request): Response
    {
        $input = CrontabSaveInput::fromRequest($request);

        return $this->ok(['id' => CrontabLogic::create($input->toArray())], I18n::t('common.created'));
    }

    #[Permission(slug: 'cccms:crontab:update', title: '更新定时任务')]
    #[Restrict(methods: ['PUT', 'PATCH'], fields: self::WRITABLE_UPDATE)]
    public function update(Request $request): Response
    {
        $input = CrontabUpdateInput::fromRequest($request);
        CrontabLogic::update($input->id, $input->toArray());

        return $this->ok(null, I18n::t('common.updated'));
    }

    #[Permission(slug: 'cccms:crontab:delete', title: '删除定时任务')]
    #[Restrict(methods: ['DELETE'], fields: ['id'])]
    public function delete(Request $request): Response
    {
        CrontabLogic::delete(Rest::id($request));
        return $this->ok(null, I18n::t('common.deleted'));
    }

    #[Permission(slug: 'cccms:crontab:run', title: '立即执行')]
    #[Restrict(methods: ['POST'], fields: ['id'])]
    public function run(Request $request): Response
    {
        $result = CrontabLogic::runOnce(Rest::id($request));
        return $this->ok($result, $result['status'] === 1 ? I18n::t('common.exec_success') : I18n::t('common.exec_failed'));
    }

    #[Permission(slug: 'cccms:crontab:logs', title: '任务执行日志')]
    public function logs(Request $request): Response
    {
        return $this->ok(CrontabLogic::logs($request->get()));
    }
}
