<?php

declare(strict_types=1);

namespace plugin\cccms\app\controller;

use plugin\cccms\app\logic\DeptLogic;
use plugin\cccms\app\logic\MemberLogic;
use plugin\cccms\basic\BaseController;
use plugin\cccms\support\attribute\Permission;
use plugin\cccms\support\attribute\Restrict;
use plugin\cccms\support\I18n;
use plugin\cccms\support\input\DeptSaveInput;
use plugin\cccms\support\Rest;
use Webman\Http\Request;
use Webman\Http\Response;

class DeptController extends BaseController
{
    /** 可写列（与 DeptLogic::FIELDS 同一份口径） */
    private const WRITABLE = ['parent_id', 'name', 'leader', 'phone', 'email', 'sort', 'status'];

    /** 更新用：可写列 + 行标识 id（更新入口的 id 也在请求体里） */
    private const WRITABLE_UPDATE = ['parent_id', 'name', 'leader', 'phone', 'email', 'sort', 'status', 'id'];

    #[Permission(slug: 'cccms:dept:tree', title: '部门树')]
    public function tree(Request $request): Response
    {
        // trashed=1 → 回收站视图（平铺已删部门）
        return $this->ok(DeptLogic::tree((bool)$request->get('trashed', false)));
    }

    #[Permission(slug: 'cccms:dept:save', title: '新增部门')]
    #[Restrict(methods: ['POST'], fields: self::WRITABLE)]
    public function save(Request $request): Response
    {
        $input = DeptSaveInput::fromRequest($request);

        return $this->ok(['id' => DeptLogic::create($input->toArray())], I18n::t('common.created'));
    }

    #[Permission(slug: 'cccms:dept:update', title: '更新部门')]
    #[Restrict(methods: ['PUT', 'PATCH'], fields: self::WRITABLE_UPDATE)]
    public function update(Request $request): Response
    {
        DeptLogic::update(Rest::id($request), $request->post());
        return $this->ok(null, I18n::t('common.updated'));
    }

    #[Permission(slug: 'cccms:dept:delete', title: '删除部门')]
    #[Restrict(methods: ['DELETE'], fields: ['id'])]
    public function delete(Request $request): Response
    {
        DeptLogic::delete(Rest::id($request));
        return $this->ok(null, I18n::t('common.deleted'));
    }

    /*
     * 成员管理的 4 个接口各有独立权限点。
     *
     * 以前它们复用 `cccms:dept:tree` / `cccms:dept:update`，好处是「能管部门的人顺手管成员」，
     * 坏处是权限树上看不出来、也没法单独授权（HR 只管人不管部门结构的场景做不到）。
     * 现在按接口拆开：成员列表 / 候选 / 加入 / 移出 —— 四个是**成组**使用的，
     * 授权时要么一起给（推荐），要么「加入 / 移出」对应「候选」也得给，否则选人弹窗搜不出人。
     */

    /** 部门成员（分页，支持关键字） */
    #[Permission(slug: 'cccms:dept:member', title: '部门成员')]
    public function users(Request $request): Response
    {
        return $this->ok(MemberLogic::paginate('dept', (int)$request->input('id', 0), $request->get()));
    }

    /** 候选成员（人员选择弹窗的远程搜索，已排除当前部门下的人） */
    #[Permission(slug: 'cccms:dept:member_candidate', title: '部门成员候选')]
    public function userCandidates(Request $request): Response
    {
        return $this->ok(MemberLogic::candidates('dept', (int)$request->input('id', 0), $request->get()));
    }

    /** 加入成员：**增量**（已存在的跳过），不会清掉这些人原有的其它部门 */
    #[Permission(slug: 'cccms:dept:member_add', title: '添加部门成员')]
    #[Restrict(methods: ['POST'], fields: ['id', 'ids'])]
    public function addUsers(Request $request): Response
    {
        $result = MemberLogic::attach('dept', (int)$request->input('id', 0), (array)$request->post('ids', []), $request->user);
        return $this->ok($result, I18n::t('common.member_added', ['count' => $result['affected']]));
    }

    /** 移出成员：只删部门关联，用户本身不动 */
    #[Permission(slug: 'cccms:dept:member_remove', title: '移除部门成员')]
    #[Restrict(methods: ['POST'], fields: ['id', 'ids'])]
    public function removeUsers(Request $request): Response
    {
        $result = MemberLogic::detach('dept', (int)$request->input('id', 0), (array)$request->post('ids', []), $request->user);
        return $this->ok($result, I18n::t('common.member_removed', ['count' => $result['affected']]));
    }
}
