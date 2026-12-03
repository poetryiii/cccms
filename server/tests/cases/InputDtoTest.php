<?php

declare(strict_types=1);

use plugin\cccms\app\controller\CrontabController;
use plugin\cccms\app\controller\DeptController;
use plugin\cccms\app\controller\DictController;
use plugin\cccms\app\controller\FileController;
use plugin\cccms\app\controller\NoticeController;
use plugin\cccms\app\controller\PostController;
use plugin\cccms\app\controller\RoleController;
use plugin\cccms\app\controller\UserController;
use plugin\cccms\support\ApiException;
use plugin\cccms\support\attribute\Restrict;
use plugin\cccms\support\ErrorCode;
use plugin\cccms\support\input\CategorySaveInput;
use plugin\cccms\support\input\CategoryUpdateInput;
use plugin\cccms\support\input\CrontabSaveInput;
use plugin\cccms\support\input\CrontabUpdateInput;
use plugin\cccms\support\input\DeptSaveInput;
use plugin\cccms\support\input\DictTypeSaveInput;
use plugin\cccms\support\input\DictTypeUpdateInput;
use plugin\cccms\support\input\FileMoveInput;
use plugin\cccms\support\input\FilePublicInput;
use plugin\cccms\support\input\NoticeSaveInput;
use plugin\cccms\support\input\NoticeUpdateInput;
use plugin\cccms\support\input\PostSaveInput;
use plugin\cccms\support\input\RoleSaveInput;
use plugin\cccms\support\input\UserSaveInput;
use plugin\cccms\support\input\UserUpdateInput;
use Webman\Http\Request;

/**
 * 入参值对象（`support/input`）。
 *
 * 覆盖三件事：
 *   1. 合法输入的 `toArray()` 形状与**类型**（id / status 是 int、布尔语义的枚举是 int、
 *      关联数组是 int[]、权限节点是 string[]）；
 *   2. 缺必填 / 类型非法 / 枚举越界 → `ApiException` 且业务码是 `PARAM_INVALID`；
 *   3. 白名单外的键不会出现在 `toArray()`（`Restrict(fields:)` 之后的第二道兜底）。
 *
 * 请求对象按真实表单体构造（`application/x-www-form-urlencoded`），走的是
 * `$request->post()` 那条真实解析路径，而不是直接喂数组给 `fromArray()`。
 */
$formRequest = static function (array $data, string $path = '/test'): Request {
    $body = http_build_query($data);

    return new Request(
        'POST ' . $path . " HTTP/1.1\r\nHost: localhost\r\n"
        . "Content-Type: application/x-www-form-urlencoded\r\n"
        . 'Content-Length: ' . strlen($body) . "\r\n\r\n" . $body
    );
};

/** 断言调用一定抛 PARAM_INVALID（其它异常照常冒泡，避免断言把错误吞成通过） */
$expectParamInvalid = static function (callable $fn, string $label): void {
    try {
        $fn();
    } catch (ApiException $e) {
        same(ErrorCode::PARAM_INVALID, $e->getCode(), $label . '（业务码）');

        return;
    }

    fail($label . '（应抛 ApiException）');
};

return static function () use ($formRequest, $expectParamInvalid): void {
    suite('入参值对象（DTO）');

    // ------------------------------------------------------------------
    // 用户
    // ------------------------------------------------------------------

    test('用户新增：合法输入转成带类型的可写字段', function () use ($formRequest): void {
        $input = UserSaveInput::fromRequest($formRequest([
            'username' => '  alice  ',
            'password' => ' p@ss word ',
            'nickname' => 'Alice',
            'avatar'   => '/avatar/a.png',
            'email'    => 'a@b.c',
            'phone'    => '13800000000',
            'status'   => '1',
            'remark'   => '备注',
            'role_ids' => ['2', 3],
            'dept_ids' => '4',
            'post_ids' => '',
        ]));

        same('alice', $input->username, '账号两端的空白应被裁掉');
        same(' p@ss word ', $input->password, '密码是唯一不去空白的字段');
        same(1, $input->status, 'status 必须是 int');
        same([2, 3], $input->roleIds, 'role_ids 必须是 int[]');
        same([4], $input->deptIds, '单值应归一成单元素数组');
        same([], $input->postIds, '空串＝清空关联');

        same([
            'username' => 'alice',
            'password' => ' p@ss word ',
            'nickname' => 'Alice',
            'avatar'   => '/avatar/a.png',
            'email'    => 'a@b.c',
            'phone'    => '13800000000',
            'status'   => 1,
            'remark'   => '备注',
            'role_ids' => [2, 3],
            'dept_ids' => [4],
            'post_ids' => [],
        ], $input->toArray(), 'toArray 形状与类型');
    });

    test('用户新增：白名单外的键不会进入 toArray', function () use ($formRequest): void {
        $input = UserSaveInput::fromRequest($formRequest([
            'username'  => 'alice',
            'password'  => 'x',
            'not_allowed' => '9',
            'create_by'   => '1',
            'id'        => '99',
        ]));

        same(['username' => 'alice', 'password' => 'x'], $input->toArray(), '多余键必须被丢弃');
    });

    test('用户新增：缺必填 / 枚举越界 / 类型非法 → PARAM_INVALID', function () use ($formRequest, $expectParamInvalid): void {
        $expectParamInvalid(
            static fn () => UserSaveInput::fromRequest($formRequest(['password' => 'x'])),
            '缺 username'
        );
        $expectParamInvalid(
            static fn () => UserSaveInput::fromRequest($formRequest(['username' => 'alice'])),
            '缺 password'
        );
        $expectParamInvalid(
            static fn () => UserSaveInput::fromRequest($formRequest(['username' => 'alice', 'password' => 'x', 'status' => '2'])),
            'status 越界（只允许 0/1）'
        );
        $expectParamInvalid(
            static fn () => UserSaveInput::fromRequest($formRequest(['username' => 'alice', 'password' => 'x', 'role_ids' => ['abc']])),
            'role_ids 含非数字'
        );
    });

    test('用户编辑：只回填提交过的键，id 不进 toArray', function () use ($formRequest): void {
        $input = UserUpdateInput::fromRequest($formRequest(['id' => '7', 'nickname' => 'Bob']));

        same(7, $input->id, 'id 必须是 int');
        same(['nickname' => 'Bob'], $input->toArray(), '未提交的字段不能被凭空补上');
    });

    test('用户编辑：id 支持走查询串（与改造前 input() 同口径）', function () use ($formRequest): void {
        $input = UserUpdateInput::fromRequest($formRequest(['nickname' => 'Bob'], '/test?id=9'));

        same(9, $input->id);
        same(['nickname' => 'Bob'], $input->toArray());
    });

    test('用户编辑：缺 id → PARAM_INVALID', function () use ($formRequest, $expectParamInvalid): void {
        $expectParamInvalid(
            static fn () => UserUpdateInput::fromRequest($formRequest(['nickname' => 'Bob'])),
            '缺 id'
        );
    });

    // ------------------------------------------------------------------
    // 角色（nodes 是权限节点 slug，不是 id）
    // ------------------------------------------------------------------

    test('角色新增：nodes 保持字符串 slug，数值字段转 int', function () use ($formRequest): void {
        $input = RoleSaveInput::fromRequest($formRequest([
            'name'       => ' 运营 ',
            'code'       => 'ops',
            'data_scope' => '2',
            'parent_id'  => '0',
            'sort'       => '10',
            'status'     => '1',
            'remark'     => '',
            'nodes'      => ['cccms:user:index', ' cccms:user:save '],
            'id'         => '99',
            'not_allowed' => '9',
        ]));

        same('运营', $input->name);
        same(2, $input->dataScope);
        same(0, $input->parentId, '显式 parent_id=0 不能被当成「未提供」');
        same(10, $input->sort);
        same(['cccms:user:index', 'cccms:user:save'], $input->nodes);

        same([
            'name'       => '运营',
            'code'       => 'ops',
            'data_scope' => 2,
            'parent_id'  => 0,
            'sort'       => 10,
            'status'     => 1,
            'remark'     => '',
            'nodes'      => ['cccms:user:index', 'cccms:user:save'],
        ], $input->toArray(), '多余键（id / not_allowed）必须被丢弃');
    });

    test('角色新增：nodes 支持 JSON 串（编辑页回显会把数组序列化带回）', function () use ($formRequest): void {
        $input = RoleSaveInput::fromRequest($formRequest([
            'name'  => '运营',
            'code'  => 'ops',
            'nodes' => json_encode(['cccms:user:index', 'cccms:user:save']),
        ]));

        same(['cccms:user:index', 'cccms:user:save'], $input->nodes);
    });

    test('角色新增：缺 code / data_scope 越界 / nodes 含非标量 → PARAM_INVALID', function () use ($formRequest, $expectParamInvalid): void {
        $expectParamInvalid(
            static fn () => RoleSaveInput::fromRequest($formRequest(['name' => '运营'])),
            '缺 code'
        );
        $expectParamInvalid(
            static fn () => RoleSaveInput::fromRequest($formRequest(['name' => '运营', 'code' => 'ops', 'data_scope' => '9'])),
            'data_scope 越界（只允许 1..5）'
        );
        $expectParamInvalid(
            static fn () => RoleSaveInput::fromRequest($formRequest(['name' => '运营', 'code' => 'ops', 'nodes' => [['nested' => 'x']]])),
            'nodes 含数组项'
        );
    });

    // ------------------------------------------------------------------
    // 字典类型
    // ------------------------------------------------------------------

    test('字典类型新增：合法输入', function () use ($formRequest): void {
        $input = DictTypeSaveInput::fromRequest($formRequest([
            'category_id' => '0',
            'name'        => ' 性别 ',
            'type'        => 'sys_user_sex',
            'status'      => '1',
            'remark'      => '',
            'id'          => '5',
        ]));

        same(0, $input->categoryId);
        same('性别', $input->name);
        same('sys_user_sex', $input->type);
        same([
            'name'        => '性别',
            'type'        => 'sys_user_sex',
            'category_id' => 0,
            'status'      => 1,
            'remark'      => '',
        ], $input->toArray());
    });

    test('字典类型新增：缺必填 / status 越界 → PARAM_INVALID', function () use ($formRequest, $expectParamInvalid): void {
        $expectParamInvalid(
            static fn () => DictTypeSaveInput::fromRequest($formRequest(['name' => '性别'])),
            '缺 type'
        );
        $expectParamInvalid(
            static fn () => DictTypeSaveInput::fromRequest($formRequest(['name' => '性别', 'type' => 'sys_user_sex', 'status' => '9'])),
            'status 越界'
        );
    });

    test('字典类型编辑：id 与部分字段', function () use ($formRequest): void {
        $input = DictTypeUpdateInput::fromRequest($formRequest(['id' => '12', 'name' => '性别', 'status' => '0']));

        same(12, $input->id);
        same(['name' => '性别', 'status' => 0], $input->toArray(), 'id 不进可写字段');
    });

    test('字典类型编辑：缺 id → PARAM_INVALID', function () use ($formRequest, $expectParamInvalid): void {
        $expectParamInvalid(
            static fn () => DictTypeUpdateInput::fromRequest($formRequest(['name' => '性别'])),
            '缺 id'
        );
    });

    // ------------------------------------------------------------------
    // 部门 / 岗位
    // ------------------------------------------------------------------

    test('部门新增：合法输入', function () use ($formRequest): void {
        $input = DeptSaveInput::fromRequest($formRequest([
            'parent_id' => '3',
            'name'      => ' 研发部 ',
            'leader'    => '张三',
            'phone'     => '13800000000',
            'email'     => 'dev@example.com',
            'sort'      => '1',
            'status'    => '0',
            'ids'       => ['1', '2'],
        ]));

        same('研发部', $input->name);
        same(1, $input->sort);
        same(0, $input->status);
        same([
            'name'      => '研发部',
            'parent_id' => 3,
            'leader'    => '张三',
            'phone'     => '13800000000',
            'email'     => 'dev@example.com',
            'sort'      => 1,
            'status'    => 0,
        ], $input->toArray(), '多余键（ids）必须被丢弃');
    });

    test('部门新增：缺 name / sort 类型非法 → PARAM_INVALID', function () use ($formRequest, $expectParamInvalid): void {
        $expectParamInvalid(
            static fn () => DeptSaveInput::fromRequest($formRequest(['parent_id' => '0'])),
            '缺 name'
        );
        $expectParamInvalid(
            static fn () => DeptSaveInput::fromRequest($formRequest(['name' => '研发部', 'sort' => '1abc'])),
            'sort 非整数'
        );
    });

    test('岗位新增：合法输入与必填校验', function () use ($formRequest, $expectParamInvalid): void {
        $input = PostSaveInput::fromRequest($formRequest([
            'code'   => ' dev ',
            'name'   => '开发',
            'sort'   => '2',
            'status' => '1',
            'remark' => '多余键',
        ]));

        same('dev', $input->code);
        same(['code' => 'dev', 'name' => '开发', 'sort' => 2, 'status' => 1], $input->toArray());

        $expectParamInvalid(
            static fn () => PostSaveInput::fromRequest($formRequest(['name' => '开发'])),
            '缺 code'
        );
        $expectParamInvalid(
            static fn () => PostSaveInput::fromRequest($formRequest(['code' => 'dev'])),
            '缺 name'
        );
    });

    // ------------------------------------------------------------------
    // 注解与值对象的一致性
    // ------------------------------------------------------------------

    test('Restrict(fields:) 白名单与 DTO 真正读取的键一致', function () use ($formRequest): void {
        /**
         * 读控制器方法上的 `Restrict(fields: ...)`。
         *
         * @return list<string>
         */
        $whitelist = static function (string $controller, string $method): array {
            $attr = (new ReflectionMethod($controller, $method))->getAttributes(Restrict::class)[0] ?? null;
            ok($attr !== null, $controller . '::' . $method . ' 必须声明 Restrict(fields: ...)');

            return array_values((array)$attr->newInstance()->fields);
        };

        /** 注解声明顺序与 toArray() 顺序不必相同（注解按列分组，DTO 按表单语义分组） */
        $sorted = static function (array $keys): array {
            sort($keys);

            return $keys;
        };

        $cases = [
            'UserController::save'        => [$whitelist(UserController::class, 'save'), array_keys(UserSaveInput::fromRequest($formRequest([
                'username' => 'alice', 'password' => 'x', 'nickname' => 'n', 'avatar' => '/a', 'email' => 'a@b.c',
                'phone' => '1', 'status' => '1', 'remark' => 'r',
                'role_ids' => ['1'], 'dept_ids' => ['2'], 'post_ids' => ['3'],
            ]))->toArray())],
            'UserController::update'      => [$whitelist(UserController::class, 'update'), array_merge(['id'], array_keys(UserUpdateInput::fromRequest($formRequest([
                'id' => '7', 'username' => 'alice', 'password' => 'x', 'nickname' => 'n', 'avatar' => '/a',
                'email' => 'a@b.c', 'phone' => '1', 'status' => '1', 'remark' => 'r',
                'role_ids' => ['1'], 'dept_ids' => ['2'], 'post_ids' => ['3'],
            ]))->toArray()))],
            'RoleController::save'        => [$whitelist(RoleController::class, 'save'), array_keys(RoleSaveInput::fromRequest($formRequest([
                'name' => '运营', 'code' => 'ops', 'data_scope' => '2', 'is_readonly' => '1',
                'parent_id' => '0', 'sort' => '1', 'data_scope_map' => '{"file":1}',
                'status' => '1', 'remark' => 'r', 'nodes' => ['cccms:user:index'],
            ]))->toArray())],
            'DictController::save'        => [$whitelist(DictController::class, 'save'), array_keys(DictTypeSaveInput::fromRequest($formRequest([
                'category_id' => '0', 'name' => '性别', 'type' => 'sys_user_sex', 'status' => '1', 'remark' => 'r',
            ]))->toArray())],
            'DictController::update'      => [$whitelist(DictController::class, 'update'), array_merge(['id'], array_keys(DictTypeUpdateInput::fromRequest($formRequest([
                'id' => '12', 'category_id' => '0', 'name' => '性别', 'type' => 'sys_user_sex', 'status' => '1', 'remark' => 'r',
            ]))->toArray()))],
            'DeptController::save'        => [$whitelist(DeptController::class, 'save'), array_keys(DeptSaveInput::fromRequest($formRequest([
                'parent_id' => '0', 'name' => '研发部', 'leader' => '张三', 'phone' => '1', 'email' => 'a@b.c',
                'sort' => '1', 'status' => '1',
            ]))->toArray())],
            'PostController::save'        => [$whitelist(PostController::class, 'save'), array_keys(PostSaveInput::fromRequest($formRequest([
                'code' => 'dev', 'name' => '开发', 'sort' => '1', 'status' => '1',
            ]))->toArray())],
            'CrontabController::save'     => [$whitelist(CrontabController::class, 'save'), array_keys(CrontabSaveInput::fromRequest($formRequest([
                'name' => '清理日志', 'group_name' => 'system', 'expression' => '0 0 3 * * *', 'target' => 'App\\Task\\CleanLog',
                'params' => ['days' => 7], 'status' => '1', 'overlap' => 'skip', 'long_running' => '1',
                'timeout' => '300', 'retry_times' => '2', 'retry_interval' => '120', 'remark' => 'r',
            ]))->toArray())],
            'CrontabController::update'   => [$whitelist(CrontabController::class, 'update'), array_merge(['id'], array_keys(CrontabUpdateInput::fromRequest($formRequest([
                'id' => '9', 'name' => '清理日志', 'group_name' => 'system', 'expression' => '0 0 3 * * *', 'target' => 'App\\Task\\CleanLog',
                'params' => ['days' => 7], 'status' => '1', 'overlap' => 'skip', 'long_running' => '0',
                'timeout' => '300', 'retry_times' => '2', 'retry_interval' => '120', 'remark' => 'r',
            ]))->toArray()))],
            'NoticeController::save'      => [$whitelist(NoticeController::class, 'save'), array_keys(NoticeSaveInput::fromRequest($formRequest([
                'title' => '停机维护', 'type' => '1', 'level' => '2', 'content' => '<p>x</p>', 'status' => '1',
                'scope' => '3', 'publish_at' => '2026-11-05 10:00:00', 'expire_at' => '2026-11-06 10:00:00',
                'target_ids' => ['5'],
            ]))->toArray())],
            'NoticeController::update'    => [$whitelist(NoticeController::class, 'update'), array_merge(['id'], array_keys(NoticeUpdateInput::fromRequest($formRequest([
                'id' => '3', 'title' => '停机维护', 'type' => '1', 'level' => '2', 'content' => '<p>x</p>', 'status' => '1',
                'scope' => '3', 'publish_at' => '2026-11-05 10:00:00', 'expire_at' => '2026-11-06 10:00:00',
                'target_ids' => ['5'],
            ]))->toArray()))],
            'DictController::categorySave' => [$whitelist(DictController::class, 'categorySave'), array_keys(CategorySaveInput::fromRequest($formRequest([
                'parent_id' => '0', 'name' => '业务分类', 'sort' => '1', 'status' => '1', 'remark' => 'r',
            ]))->toArray())],
            'DictController::categoryUpdate' => [$whitelist(DictController::class, 'categoryUpdate'), array_merge(['id'], array_keys(CategoryUpdateInput::fromRequest($formRequest([
                'id' => '6', 'parent_id' => '0', 'name' => '业务分类', 'sort' => '1', 'status' => '1', 'remark' => 'r',
            ]))->toArray()))],
            'FileController::move'        => [$whitelist(FileController::class, 'move'), array_keys(FileMoveInput::fromRequest($formRequest([
                'ids' => ['1', '2'], 'category_id' => '3',
            ]))->toArray())],
            // FilePublicInput 的 toArray() 本身就含 id（它是行标识 + 公开位两个键的小 DTO），不再另行合并
            'FileController::setPublic'   => [$whitelist(FileController::class, 'setPublic'), array_keys(FilePublicInput::fromRequest($formRequest([
                'id' => '8', 'is_public' => '1',
            ]))->toArray())],
        ];

        foreach ($cases as $label => [$annotation, $read]) {
            same(
                $sorted($annotation),
                $sorted($read),
                $label . ' 的 Restrict(fields:) 与 DTO 读取的键不一致（多一个 = 放了不该放的键，少一个 = 入参会被裁掉）'
            );
        }
    });

    // ------------------------------------------------------------------
    // 第二批：定时任务 / 通知 / 租户 / 分类 / 附件
    // ------------------------------------------------------------------

    test('定时任务新增：json 参数收数组，重叠策略按枚举校验', function () use ($formRequest, $expectParamInvalid): void {
        $input = CrontabSaveInput::fromRequest($formRequest([
            'name'           => ' 清理日志 ',
            'expression'     => '0 0 3 * * *',
            'target'         => 'App\\Task\\CleanLog',
            'params'         => '{"days":7}',
            'status'         => '1',
            'overlap'        => 'allow',
            'timeout'        => '300',
            'retry_times'    => '2',
            'retry_interval' => '120',
            'remark'         => '多余键',
        ]));

        same('清理日志', $input->name);
        same(['days' => 7], $input->params, 'JSON 串应解成数组（json 列由 Logic 统一编码）');
        same('allow', $input->overlap);
        same(300, $input->timeout);
        same(['days' => 7], $input->toArray()['params']);
        ok(!isset($input->toArray()['others']));

        $expectParamInvalid(
            static fn () => CrontabSaveInput::fromRequest($formRequest([
                'name' => 'x', 'expression' => '0 0 3 * * *', 'overlap' => 'always',
            ])),
            'overlap 越界（拼写错误不能静默落库）'
        );
        $expectParamInvalid(
            static fn () => CrontabSaveInput::fromRequest($formRequest([
                'name' => 'x', 'expression' => '0 0 3 * * *', 'target' => 'App\\Task\\CleanLog', 'params' => '{days:7}',
            ])),
            'params 非法 JSON'
        );
        $expectParamInvalid(
            static fn () => CrontabSaveInput::fromRequest($formRequest(['name' => 'x', 'target' => 'App\\Task\\CleanLog'])),
            '缺 expression'
        );
    });

    test('定时任务编辑：部分更新，未提交的键不进 toArray', function () use ($formRequest, $expectParamInvalid): void {
        $input = CrontabUpdateInput::fromRequest($formRequest(['id' => '9', 'status' => '0', 'overlap' => 'skip']));

        same(9, $input->id);
        same(['status' => 0, 'overlap' => 'skip'], $input->toArray(), '只回填提交过的键');
        $expectParamInvalid(
            static fn () => CrontabUpdateInput::fromRequest($formRequest(['status' => '0'])),
            '缺 id'
        );
    });

    test('通知公告新增：投放范围与定向目标', function () use ($formRequest, $expectParamInvalid): void {
        $input = NoticeSaveInput::fromRequest($formRequest([
            'title' => ' 停机维护 ', 'type' => '2', 'level' => '1', 'content' => '<p>正文</p>',
            'status' => '0', 'scope' => '3', 'target_ids' => ['4', '5'],
        ]));

        same('停机维护', $input->title);
        same(2, $input->type);
        same(3, $input->scope);
        same([4, 5], $input->targetIds, 'target_ids 是 int 列表');
        same([4, 5], $input->toArray()['target_ids'], 'target_ids 原样下发（Logic 单独归一成投放行）');

        $expectParamInvalid(
            static fn () => NoticeSaveInput::fromRequest($formRequest(['title' => 'x', 'scope' => '9'])),
            'scope 越界（库表 CHECK 只有 0..3）'
        );
        $expectParamInvalid(
            static fn () => NoticeSaveInput::fromRequest($formRequest(['scope' => '1'])),
            '缺 title'
        );
    });

    test('分类新增（字典/附件共用）：合法输入与必填', function () use ($formRequest, $expectParamInvalid): void {
        $input = CategorySaveInput::fromRequest($formRequest([
            'parent_id' => '0', 'name' => ' 业务分类 ', 'sort' => '1', 'status' => '1', 'remark' => 'r',
        ]));

        same('业务分类', $input->name);
        same(0, $input->parentId);
        same(['name' => '业务分类', 'parent_id' => 0, 'sort' => 1, 'status' => 1, 'remark' => 'r'], $input->toArray());

        $update = CategoryUpdateInput::fromRequest($formRequest(['id' => '6', 'name' => '改名']));
        same(6, $update->id);
        same(['name' => '改名'], $update->toArray());

        $expectParamInvalid(
            static fn () => CategorySaveInput::fromRequest($formRequest(['parent_id' => '0'])),
            '缺 name'
        );
    });

    test('附件移动/公开位：ids 收 int 列表，布尔位收敛成真布尔', function () use ($formRequest, $expectParamInvalid): void {
        $move = FileMoveInput::fromRequest($formRequest(['ids' => '[1,"2",3]', 'category_id' => '3']));
        same([1, 2, 3], $move->ids, 'JSON 串 / 数字串统一收敛成 int 列表');
        same(3, $move->toArray()['category_id']);

        $moveRoot = FileMoveInput::fromRequest($formRequest(['ids' => ['1']]));
        same(0, $moveRoot->toArray()['category_id'], 'category_id 缺省移到根分类');

        same(true, FilePublicInput::fromRequest($formRequest(['id' => '8', 'is_public' => '1']))->isPublic);
        same(false, FilePublicInput::fromRequest($formRequest(['id' => '8', 'is_public' => 'false']))->isPublic);
        same(true, FilePublicInput::fromRequest($formRequest(['id' => '8', 'is_public' => true]))->isPublic);

        $expectParamInvalid(
            static fn () => FileMoveInput::fromRequest($formRequest(['category_id' => '3'])),
            '缺 ids（空移动是空操作，入口就 422）'
        );
        $expectParamInvalid(
            static fn () => FilePublicInput::fromRequest($formRequest(['id' => '8', 'is_public' => 'abc'])),
            'is_public 拼写错误（filter_var 会静默当成 false，这里必须报错）'
        );
        $expectParamInvalid(
            static fn () => FilePublicInput::fromRequest($formRequest(['is_public' => '1'])),
            '缺 id'
        );
    });
};
