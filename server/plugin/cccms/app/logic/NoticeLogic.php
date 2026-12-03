<?php

declare(strict_types=1);

namespace plugin\cccms\app\logic;

use plugin\cccms\support\ErrorCode;
use plugin\cccms\app\model\Dept;
use plugin\cccms\app\model\Notice;
use plugin\cccms\app\model\NoticeRead;
use plugin\cccms\app\model\NoticeTarget;
use plugin\cccms\app\model\Role;
use plugin\cccms\app\model\User;
use plugin\cccms\app\model\UserDept;
use plugin\cccms\app\model\UserRole;
use plugin\cccms\support\ApiException;
use plugin\cccms\support\AuthService;
use plugin\cccms\support\FilterInput;
use plugin\cccms\support\I18n;
use plugin\cccms\support\Notify\Notification;
use plugin\cccms\support\Notify\Notifier;
use plugin\cccms\support\Notify\Recipient;
use plugin\cccms\support\OnlineSession;
use plugin\cccms\support\PageInput;
use plugin\cccms\support\PageQuery;
use plugin\cccms\support\SortInput;
use plugin\cccms\support\Tree;
use plugin\cccms\support\UserContext;
use think\db\BaseQuery;
use think\db\Raw;
use think\facade\Db;
use Throwable;

/**
 * 通知公告。
 *
 * 两套入口：
 *   - **管理侧**（需权限节点 `cccms:notice:*`）：全量增删改查 + 已读回执报表；
 *   - **阅读侧**（登录即可）：只看「已发布 + 未过期 + 投放给自己」的，并维护已读状态。
 *
 * 定向投放（`scope` + `sys_notice_target`）：
 *   - `scope = 0` 全部用户；`1` 指定部门（含下级）；`2` 指定角色（含后代）；`3` 指定用户；
 *   - 阅读侧只看「投放给自己」的公告，未命中则既看不到、也标不了已读。
 *
 * 「已读人数」用 `sys_notice.read_count` 冗余计数（列表不必实时 count），
 * 只有在「首次已读」时才 +1，避免重复自增。
 */
final class NoticeLogic
{
    use NoticeReadTrait;
    use NoticeTargetTrait;
    use NoticeContentTrait;

    /** 管理侧可写字段白名单 */
    private const FIELDS = ['title', 'type', 'level', 'content', 'status', 'scope', 'publish_at', 'expire_at'];

    /** scope → 目标类型映射（notice_target.target_type） */
    private const SCOPE_TYPES = [
        1 => 'dept',
        2 => 'role',
        3 => 'user',
    ];

    /** 正文净化的标签白名单（与前端 ArtRichEditor 工具栏、utils/richText.ts 保持一致） */
    private const CONTENT_TAGS = [
        'p', 'br', 'strong', 'b', 'em', 'i', 'u', 's', 'del', 'strike',
        'h1', 'h2', 'h3', 'h4',
        'ul', 'ol', 'li',
        'blockquote', 'code', 'pre',
        'a', 'img', 'hr', 'span',
    ];

    /** 正文净化的属性白名单：只有链接与图片需要带属性，其余标签一律无属性 */
    private const CONTENT_ATTRS = [
        'a'   => ['href', 'target', 'rel', 'title'],
        'img' => ['src', 'alt', 'title'],
    ];

    // ------------------------------------------------------------------
    // 管理侧
    // ------------------------------------------------------------------

    /** 列头可排序列：前端 prop => 真实列名（未登记的列回落默认排序） */
    private const SORTABLE = [
        // 只留「时间 + 阅读量」：标题/类型/级别/状态/范围排序对运营没有意义
        'publish_at' => 'publish_at',
        'expire_at'  => 'expire_at',
        'read_count' => 'read_count',
    ];

    /**
     * @param array<string, mixed> $params
     * @return array{list: list<array<string, mixed>>, total: int}
     */
    public static function paginate(array $params): array
    {
        $query = Notice::newScopedQuery();

        if (!empty($params['title'])) {
            $query->where('title', 'like', '%' . $params['title'] . '%');
        }
        // 以下枚举列头均支持多选，值形如 `1,0`
        $statuses = FilterInput::ints($params['status'] ?? null);
        if ($statuses !== []) {
            $query->whereIn('status', $statuses);
        }
        $types = FilterInput::ints($params['type'] ?? null);
        if ($types !== []) {
            $query->whereIn('type', $types);
        }
        $levels = FilterInput::ints($params['level'] ?? null);
        if ($levels !== []) {
            $query->whereIn('level', $levels);
        }
        $scopes = FilterInput::ints($params['scope'] ?? null);
        if ($scopes !== []) {
            $query->whereIn('scope', $scopes);
        }
        // 创建时间范围（列头时间筛选，值已归一化为 Y-m-d H:i:s）
        [$start, $end] = FilterInput::range($params['start'] ?? null, $params['end'] ?? null);
        if ($start !== '') {
            $query->where('create_time', '>=', $start);
        }
        if ($end !== '') {
            $query->where('create_time', '<=', $end);
        }
        // 发布时间范围：与创建时间各用一组 startKey / endKey，互不干扰
        [$publishStart, $publishEnd] = FilterInput::range(
            $params['publish_start'] ?? null,
            $params['publish_end'] ?? null
        );
        if ($publishStart !== '') {
            $query->where('publish_at', '>=', $publishStart);
        }
        if ($publishEnd !== '') {
            $query->where('publish_at', '<=', $publishEnd);
        }
        // 到期时间范围
        [$expireStart, $expireEnd] = FilterInput::range(
            $params['expire_start'] ?? null,
            $params['expire_end'] ?? null
        );
        if ($expireStart !== '') {
            $query->where('expire_at', '>=', $expireStart);
        }
        if ($expireEnd !== '') {
            $query->where('expire_at', '<=', $expireEnd);
        }

        SortInput::apply($query, $params, self::SORTABLE, 'level', 'desc');

        return PageQuery::paginate($query, $params);
    }

    /** @return array<string, mixed> */
    public static function read(int $id): array
    {
        $notice = Notice::where('id', $id)->find();
        if (!$notice) {
            throw new ApiException(I18n::t('notice.not_found'), ErrorCode::NOT_FOUND);
        }

        $row = $notice->toArray();
        $row['scope'] = (int)($row['scope'] ?? 0);
        $row['target_ids'] = $row['scope'] === 0
            ? []
            : array_map('intval', NoticeTarget::where('notice_id', $id)->column('target_id'));

        return $row;
    }

    /** @param array<string, mixed> $data */
    public static function create(array $data, UserContext $operator): int
    {
        $scope     = self::normalizeScope($data['scope'] ?? 0);
        $targetIds = self::normalizeTargetIds($scope, $data['target_ids'] ?? []);

        $payload = self::prepare($data);
        $payload['scope']      = $scope;
        $payload['create_by']  = $operator->id;
        $payload['read_count'] = 0;
        // 已发布但没填发布时间的，视为「立即发布」
        if ((int)$payload['status'] === 1 && empty($payload['publish_at'])) {
            $payload['publish_at'] = date('Y-m-d H:i:s');
        }

        // 公告与投放目标同成败：否则会出现「公告存在但谁都看不到」
        $id = (int)Db::transaction(static function () use ($payload, $scope, $targetIds): int {
            $id = (int)Notice::withoutGlobalScope()->insertGetId($payload);
            self::syncTargets($id, $scope, $targetIds);

            return $id;
        });

        self::notifyPublished($id);

        return $id;
    }

    /** @param array<string, mixed> $data */
    public static function update(int $id, array $data): void
    {
        self::read($id);
        $payload = self::prepare($data, true);
        if ((int)($payload['status'] ?? 0) === 1 && empty($payload['publish_at'])) {
            $payload['publish_at'] = date('Y-m-d H:i:s');
        }

        $hasScope = array_key_exists('scope', $data);
        $scope    = $hasScope ? self::normalizeScope($data['scope'] ?? 0) : 0;
        $targets  = $hasScope ? self::normalizeTargetIds($scope, $data['target_ids'] ?? []) : [];

        Db::transaction(static function () use ($id, $payload, $hasScope, $scope, $targets): void {
            Notice::where('id', $id)->update($payload);

            // 定向投放：只要传了 scope 就重设目标（scope=0 视为清空投放）
            if ($hasScope) {
                self::syncTargets($id, $scope, $targets);
            }
        });

        // 本次把状态改成「已发布」才推：只改正文不该再响一次
        if ((int)($payload['status'] ?? 0) === 1) {
            self::notifyPublished($id);
        }
    }

    /**
     * 新公告推给「当前在线且属于投放范围」的用户（F9）。
     *
     * 只推在线：给全库用户逐个写 Redis 列表等于用推送制造垃圾；未在线的人下次打开页面
     * 靠 `unreadCount` 拉取 —— 公告本身已经落库，推送只负责让角标立刻变。
     *
     * 推送失败绝不影响发布（消息已在库里），因此整段包在 try 里。
     */
    private static function notifyPublished(int $noticeId): void
    {
        try {
            $notice = Notice::withoutGlobalScope()->where('id', $noticeId)->find();
            if (!$notice) {
                return;
            }

            $notice = $notice->toArray();
            if ((int)($notice['status'] ?? 0) !== 1) {
                return;
            }

            $online = OnlineSession::onlineUserIds();
            if ($online === []) {
                return;
            }

            $targets = array_values(array_intersect($online, array_map('intval', self::targetUserIds($notice))));
            if ($targets === []) {
                return;
            }

            // 走统一通道：公告现在只开「站内」，以后要加邮件 / IM 只需授权通道，
            // 这里不用改（见 Notifier 的注册机制）。
            Notifier::send(
                new Notification(
                    (string)($notice['title'] ?? ''),
                    '',
                    '',
                    'notice',
                    ['id' => $noticeId]
                ),
                array_map(static fn (int $id): Recipient => new Recipient($id), $targets),
                ['site']
            );
        } catch (Throwable) {
            // 静默：推送是加速层，不能反过来让发布失败
        }
    }

    public static function delete(int $id): void
    {
        self::read($id);
        Db::transaction(static function () use ($id): void {
            // 软删除：进回收站（见 RecycleLogic 的 notice 类型）
            Notice::destroy($id);
            NoticeTarget::where('notice_id', $id)->delete();
            NoticeRead::where('notice_id', $id)->delete();
        });
    }

    /**
     * 已读回执统计报表。
     *
     * 返回该公告的「应读 / 已读 / 未读」人数，以及明细列表：
     *   - `view=read`（默认）返回已读明细（含 read_time，按时间倒序）；
     *   - `view=unread` 返回未读明细（应读但尚未读的用户）。
     *
     * 应读用户口径与阅读侧 `targetedNoticeIds` 一致：
     *   全部用户 = 所有未删用户；指定部门 = 部门（含下级）下的用户；
     *   指定角色 = 该角色（含后代角色）下的用户；指定用户 = 直接指定的用户。
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public static function readReport(int $noticeId, array $params): array
    {
        $notice = Notice::where('id', $noticeId)->find();
        if (!$notice) {
            throw new ApiException(I18n::t('notice.not_found'), ErrorCode::NOT_FOUND);
        }
        $notice = $notice->toArray();

        $targetUserIds = self::targetUserIds($notice);
        $readUserIds   = array_map('intval', NoticeRead::where('notice_id', $noticeId)->column('user_id'));

        $view  = (string)($params['view'] ?? 'read');
        ['page' => $page, 'limit' => $limit] = PageInput::of($params);

        if ($view === 'unread') {
            $unreadIds = array_values(array_diff($targetUserIds, $readUserIds));
            $list      = self::userRows(array_slice($unreadIds, ($page - 1) * $limit, $limit));
        } else {
            $rows = NoticeRead::where('notice_id', $noticeId)
                ->order('read_time', 'desc')->order('id', 'desc')
                ->page($page, $limit)->select()->toArray();
            $list = self::readRows($rows);
        }

        return [
            'notice' => [
                'id'    => (int)$notice['id'],
                'title' => (string)$notice['title'],
                'scope' => (int)($notice['scope'] ?? 0),
            ],
            'total'  => count($targetUserIds),
            'read'   => count($readUserIds),
            'unread' => max(0, count($targetUserIds) - count($readUserIds)),
            'list'   => $list,
        ];
    }

    /**
     * 定向投放的「指定用户」候选（模糊搜索，默认无数据）。
     *
     * 规则配置、公告投放都属于系统配置界面（不是业务数据浏览），用户选择器需要全量候选，
     * 否则「看不到的用户既选不了、已绑定的也显示成空名字」。与 `DataRuleLogic::searchUsers`
     * 同一口径，直接复用。
     *
     * @param array<int|string> $ids
     * @return array<int,array<string,mixed>>
     */
    public static function searchUsers(string $keyword, array $ids = []): array
    {
        return DataRuleLogic::searchUsers($keyword, $ids);
    }

    /**
     * 投放目标候选：部门树（含下级语义）+ 角色树（含后代语义）。
     *
     * 用户候选不在此返回（可能成千上万），改由 `searchUsers()` 按关键词懒加载。
     * 候选一律取全量：投放属于系统配置动作，不能因为「看不见某个部门/角色」就选不了。
     *
     * @return array<string, mixed>
     */
    public static function options(): array
    {
        return [
            'depts' => DeptLogic::treeAll(),
            'roles' => RoleLogic::tree(),
        ];
    }

    // ------------------------------------------------------------------
    // 阅读侧（登录即可）
    // ------------------------------------------------------------------

    // ------------------------------------------------------------------
    // ------------------------------------------------------------------
    // 查询 / 目标范围 / 正文清洗见同目录 Notice*Trait
    // ------------------------------------------------------------------
}
