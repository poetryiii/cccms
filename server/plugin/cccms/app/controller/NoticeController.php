<?php

declare(strict_types=1);

namespace plugin\cccms\app\controller;

use plugin\cccms\app\logic\NoticeLogic;
use plugin\cccms\basic\BaseController;
use plugin\cccms\support\attribute\NoAuth;
use plugin\cccms\support\attribute\Permission;
use plugin\cccms\support\attribute\Restrict;
use plugin\cccms\support\I18n;
use plugin\cccms\support\input\NoticeSaveInput;
use plugin\cccms\support\Rest;
use plugin\cccms\support\input\NoticeUpdateInput;
use Webman\Http\Request;
use Webman\Http\Response;

/**
 * 通知公告。
 *
 * 管理侧需要权限节点；阅读侧（我的消息、未读数、标记已读）只要登录即可 ——
 * 这几个接口只返回**当前用户自己的**数据，不涉及全量，符合「NoAuth 不下放给全量查询」的约定。
 */
class NoticeController extends BaseController
{
    /** 可写列（与 NoticeLogic::FIELDS 同一份口径）+ 定向投放目标 */
    private const WRITABLE = [
        'title', 'type', 'level', 'content', 'status', 'scope', 'publish_at', 'expire_at', 'target_ids',
    ];

    /** 更新用：可写列 + 行标识 id（更新入口的 id 也在请求体里） */
    private const WRITABLE_UPDATE = [
        'title', 'type', 'level', 'content', 'status', 'scope', 'publish_at', 'expire_at', 'target_ids', 'id',
    ];

    // ---------------- 管理侧 ----------------

    #[Permission(slug: 'cccms:notice:index', title: '通知公告列表')]
    public function index(Request $request): Response
    {
        return $this->ok(NoticeLogic::paginate($request->get()));
    }

    #[Permission(slug: 'cccms:notice:read', title: '通知公告详情')]
    public function read(Request $request): Response
    {
        // 行标识优先取路径参数（`GET /notice/{id}`），旧写法（`?id=`）由 Rest 兜底
        return $this->ok(NoticeLogic::read(Rest::id($request)));
    }

    #[Permission(slug: 'cccms:notice:save', title: '新增通知公告')]
    #[Restrict(methods: ['POST'], fields: self::WRITABLE)]
    public function save(Request $request): Response
    {
        $input = NoticeSaveInput::fromRequest($request);
        $id    = NoticeLogic::create($input->toArray(), $request->user);

        return $this->ok(['id' => $id], I18n::t('common.created'));
    }

    #[Permission(slug: 'cccms:notice:update', title: '更新通知公告')]
    #[Restrict(methods: ['PUT', 'PATCH'], fields: self::WRITABLE_UPDATE)]
    public function update(Request $request): Response
    {
        $input = NoticeUpdateInput::fromRequest($request);
        NoticeLogic::update($input->id, $input->toArray());

        return $this->ok(null, I18n::t('common.updated'));
    }

    #[Permission(slug: 'cccms:notice:delete', title: '删除通知公告')]
    #[Restrict(methods: ['DELETE'], fields: ['id'])]
    public function delete(Request $request): Response
    {
        NoticeLogic::delete(Rest::id($request));

        return $this->ok(null, I18n::t('common.deleted'));
    }

    #[Permission(slug: 'cccms:notice:report', title: '通知公告已读回执报表')]
    public function report(Request $request): Response
    {
        return $this->ok(NoticeLogic::readReport((int)$request->get('id', 0), $request->get()));
    }

    #[Permission(slug: 'cccms:notice:options', title: '通知公告投放候选')]
    public function options(): Response
    {
        return $this->ok(NoticeLogic::options());
    }

    #[Permission(slug: 'cccms:notice:users', title: '通知公告用户搜索')]
    public function users(Request $request): Response
    {
        $ids = $request->get('ids', []);
        $ids = is_array($ids) ? $ids : explode(',', (string)$ids);

        return $this->ok(NoticeLogic::searchUsers((string)$request->get('keyword', ''), $ids));
    }

    // ---------------- 阅读侧（登录即可） ----------------

    #[NoAuth(title: '我的消息')]
    public function my(Request $request): Response
    {
        return $this->ok(NoticeLogic::myPaginate($request->user->id, $request->get()));
    }

    #[NoAuth]
    public function unread(Request $request): Response
    {
        return $this->ok(['count' => NoticeLogic::unreadCount($request->user->id)]);
    }

    #[NoAuth(title: '标记消息已读')]
    #[Restrict(methods: ['POST'], fields: ['id'])]
    public function markRead(Request $request): Response
    {
        NoticeLogic::markRead($request->user->id, (int)$request->post('id', 0));

        return $this->ok(null, I18n::t('common.marked_read'));
    }

    #[NoAuth(title: '全部标记已读')]
    #[Restrict(methods: ['POST'])]
    public function markAllRead(Request $request): Response
    {
        return $this->ok(['count' => NoticeLogic::markAllRead($request->user->id)], I18n::t('common.marked_all_read'));
    }
}
