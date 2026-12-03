<?php

declare(strict_types=1);

use plugin\cccms\app\logic\LogLogic;
use plugin\cccms\support\AuthService;
use plugin\cccms\support\DataScope;
use think\facade\Db;

/**
 * P2-5 回归：导出文件必须受字段级数据权限约束。
 *
 * 现状是「隐式生效」：`LogLogic::exportToFile()` 用 `OperationLog::newScopedQuery()
 * ->select()->toArray()` 取行，`BaseModel::toArray()` 里挂了
 * `DataScope::applyFieldRules()`，所以 mask/hidden 恰好生效。
 *
 * 隐患：导出层本身没有任何显式防线。只要有人把取数改成 `Db::table(...)->select()`
 * （`think\Collection` 裸数组，不经过模型 `toArray()`），或像
 * 像业务插件那样补查维度表，规则就整体失效 —— 且没人会发现。
 * 这条用例把「配了 mask 的字段，导出 CSV 里不能出现原值」钉成契约。
 */
return static function (): void {
    suite('导出字段脱敏');

    test('配置了 mask 的字段，导出 CSV 里不能出现原值', static function (): void {
        $suffix = bin2hex(random_bytes(4));
        $now    = date('Y-m-d H:i:s');
        $secret = '__itest__export_secret_' . $suffix;

        $roleId = (int)Db::name('role')->insertGetId([
            'name' => '__itest__export_' . $suffix,
            'code' => '__itest__export_' . $suffix,
            'parent_id' => 0, 'sort' => 0, 'status' => 1, 'data_scope' => 1,
            'create_time' => $now, 'update_time' => $now,
        ]);
        $userId = (int)Db::name('user')->insertGetId([
            'username' => '__itest__export_' . $suffix,
            'password' => password_hash('test123', PASSWORD_BCRYPT),
            'nickname' => 'export test', 'status' => 1,
            'create_time' => $now, 'update_time' => $now,
        ]);
        $logId  = 0;
        $ruleId = 0;
        $file   = tempnam(sys_get_temp_dir(), 'itest_export_');

        try {
            Db::name('user_role')->insert(['user_id' => $userId, 'role_id' => $roleId]);
            $logId = (int)Db::name('log')->insertGetId([
                'user_id' => $userId,
                'username' => $secret,
                'title' => '__itest__export_title_' . $suffix,
                'create_time' => $now,
            ]);
            // `log` 是 seed 里已登记的受控表，绑定表的规则才会命中
            $ruleId = (int)Db::name('data_rule')->insertGetId([
                'name'       => '__itest__export_' . $suffix,
                'role_id'    => $roleId,
                'bind_mode'  => 'or',
                'table_name' => 'log',
                'field'      => 'username',
                'action'     => 'mask',
                'create_time' => $now, 'update_time' => $now,
            ]);

            $user = AuthService::buildContext($userId);
            ok($user !== null, '导出申请人上下文应构建成功');
            ok(!$user->isSuperAdmin(), '测试用户不能是超管（超管会旁路字段规则）');

            $count = DataScope::runAs(
                $user,
                static fn (): int => LogLogic::exportToFile((string)$file, [])
            );
            ok($count > 0, '导出应至少产出一行（含本次插入的日志）');

            $csv = (string)file_get_contents((string)$file);
            contains('__itest__export_title_' . $suffix, $csv, '测试日志行确实进了 CSV');
            ok(!str_contains($csv, $secret), 'mask 后的 username 不应以明文出现在导出文件里');
            contains('*', $csv, '导出文件里应出现掩码字符');

            // 超管身份下规则旁路，作为对照组证明「不是数据本身没写进去」
            $superFile = tempnam(sys_get_temp_dir(), 'itest_export_super_');
            try {
                DataScope::runAs(
                    new plugin\cccms\support\UserContext(1, 'root', superAdmin: true),
                    static fn (): int => LogLogic::exportToFile((string)$superFile, [])
                );
                contains($secret, (string)file_get_contents((string)$superFile), '超管导出应看到原值（对照组）');
            } finally {
                @unlink((string)$superFile);
            }
        } finally {
            @unlink((string)$file);
            if ($ruleId > 0) {
                Db::name('data_rule')->where('id', $ruleId)->delete();
            }
            if ($logId > 0) {
                Db::name('log')->where('id', $logId)->delete();
            }
            Db::name('user_role')->where('user_id', $userId)->delete();
            Db::name('user')->where('id', $userId)->delete();
            Db::name('role')->where('id', $roleId)->delete();
        }
    }, true);

    test('导出取数不得改用不带模型的裸查询（静态契约）', static function (): void {
        $file = dirname(__DIR__, 2) . '/plugin/cccms/app/logic/LogLogic.php';
        $src  = (string)file_get_contents($file);
        // 只取 exportToFile 方法体，别把文件里其它位置的 Db:: 用法算进来
        $start = strpos($src, 'public static function exportToFile');
        $end   = strpos($src, '/**', $start + 10);
        $body  = substr($src, (int)$start, (int)($end - $start));

        ok($start !== false, '应能定位到 LogLogic::exportToFile');
        ok(!str_contains($body, 'Db::table(') && !str_contains($body, 'Db::name('),
            '导出取数必须走模型 select()->toArray()，否则字段规则会整体失效');
        contains('select()->toArray()', $body, '取数链路应保留模型集合转换');
    });
};
