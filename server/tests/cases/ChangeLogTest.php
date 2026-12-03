<?php

declare(strict_types=1);

use plugin\cccms\app\logic\DictLogic;
use plugin\cccms\support\ApiException;
use plugin\cccms\support\ChangeLog;
use think\facade\Db;

/**
 * 业务变更事实（序号 36 / 90）：改前、改后、差异、理由，按资源可回溯。
 *
 * 前三条是纯函数（差异计算、脱敏、动作校验），不依赖库；
 * 后两条是真实写入 + 字典项留痕的端到端校验。
 */
return static function (): void {
    suite('变更事实');

    test('差异只记真的变了的字段，且不把 "1" 和 1 当变化', function (): void {
        $diff = ChangeLog::diff(
            ['label' => '男', 'sort' => 1, 'status' => 1, 'gone' => 'x'],
            ['label' => '男', 'sort' => '1', 'status' => 0, 'added' => 'y']
        );

        ok(!isset($diff['label']), '值没变的字段不该进差异');
        ok(!isset($diff['sort']), '1 与 "1" 应视为同一个值（库与表单类型常不一致）');
        same(1, $diff['status']['before']);
        same(0, $diff['status']['after']);
        ok(isset($diff['gone']) && $diff['gone']['after'] === null, '消失的字段也算变化');
        ok(isset($diff['added']) && $diff['added']['before'] === null, '新增的字段也算变化');
    });

    test('脱敏：凭据类列只留占位，忽略列不进流水', function (): void {
        $row = ChangeLog::sanitize([
            'id' => 7,
            'label' => '男',
            'password_hash' => '$2y$10$abc',
            'smtp_password' => 'hunter2',
            'api_token' => 'tk_123',
            'private_key' => 'MIIE...',
            'create_time' => '2026-01-01 00:00:00',
            'update_time' => '2026-01-02 00:00:00',
            'config' => ['a' => 1],
        ]);

        ok(!isset($row['id']), '主键不进流水');
        ok(!isset($row['create_time']) && !isset($row['update_time']), '时间戳不进流水');
        same(ChangeLog::REDACTED, $row['password_hash'], '密码哈希必须脱敏');
        same(ChangeLog::REDACTED, $row['smtp_password'], '按列名包含匹配，smtp_password 也要脱敏');
        same(ChangeLog::REDACTED, $row['api_token']);
        same(ChangeLog::REDACTED, $row['private_key']);
        same('男', $row['label'], '普通字段原样保留');
        same('{"a":1}', $row['config'], '数组列压成 JSON 字符串');
    });

    test('动作白名单：传错动作直接抛，不写无法解释的流水', function (): void {
        $threw = false;
        try {
            ChangeLog::record('test:thing', 1, 'modify', ['a' => 1], ['a' => 2]);
        } catch (ApiException) {
            $threw = true;
        }
        ok($threw, '非 create/update/delete 的动作必须被拒绝');
    });

    test('写库：新建 / 修改 / 删除各留一条，且只有变化的字段', function (): void {
        $resource = 'itest:change';
        $id = 90210;

        try {
            $createId = ChangeLog::record($resource, $id, ChangeLog::ACTION_CREATE, [], ['label' => '男', 'sort' => 1, 'status' => 1], ['key' => '男']);
            ok($createId !== null && $createId > 0, '新建应写入流水');

            $updateId = ChangeLog::record(
                $resource,
                $id,
                ChangeLog::ACTION_UPDATE,
                ['label' => '男', 'sort' => 1, 'status' => 1],
                ['label' => '男性', 'sort' => 1, 'status' => 1],
                ['key' => '男性', 'reason' => '文案统一']
            );
            ok($updateId !== null, '修改应写入流水');

            // 一个字都没改：不该产生噪音
            $noChange = ChangeLog::record($resource, $id, ChangeLog::ACTION_UPDATE, ['label' => '男性'], ['label' => '男性']);
            same(null, $noChange, '无差异的修改不该写流水');

            ChangeLog::record($resource, $id, ChangeLog::ACTION_DELETE, ['label' => '男性', 'sort' => 1], [], ['key' => '男性']);

            $timeline = ChangeLog::timeline($resource, $id, 10);
            same(3, count($timeline), '应有新建 / 修改 / 删除三条');
            same('delete', $timeline[0]['action'], '最近的在最前');
            same('update', $timeline[1]['action']);
            same('create', $timeline[2]['action']);

            $fields = $timeline[1]['fields'];
            same(1, count($fields), '只有 label 变了');
            same('label', $fields[0]['field']);
            same('男', $fields[0]['before']);
            same('男性', $fields[0]['after']);
            same('文案统一', $timeline[1]['reason'], '理由要能读回来');

            // 新建只有改后、删除只有改前
            foreach ($timeline[2]['fields'] as $field) {
                ok($field['before'] === null, '新建行的改前应为空');
            }
            foreach ($timeline[0]['fields'] as $field) {
                ok($field['after'] === null, '删除行的改后应为空');
            }
        } finally {
            Db::name('change_log')->where('resource', $resource)->delete();
        }
    }, true);

    test('字典项增删改自动留痕（序号 90 的覆盖口径）', function (): void {
        $typeCode = 'itest_chg_' . substr(bin2hex(random_bytes(4)), 0, 8);
        $typeId = (int)Db::name('dict_type')->insertGetId([
            'category_id' => 0,
            'name' => $typeCode,
            'type' => $typeCode,
            'status' => 1,
            'create_time' => date('Y-m-d H:i:s'),
            'update_time' => date('Y-m-d H:i:s'),
        ]);

        $dataId = 0;
        try {
            $dataId = DictLogic::dataCreate([
                'type_id' => $typeId,
                'label' => '选项A',
                'value' => 'a',
                'sort' => 1,
                'status' => 1,
                'remark' => '',
            ]);

            DictLogic::dataUpdate($dataId, ['label' => '选项B', 'sort' => 2, 'status' => 0]);
            DictLogic::dataDelete($dataId);

            $timeline = ChangeLog::timeline('cccms:dict_item', $dataId, 10);
            same(3, count($timeline), '新增 / 修改 / 删除都要留痕');

            $update = $timeline[1];
            same('update', $update['action']);
            $byField = [];
            foreach ($update['fields'] as $field) {
                $byField[$field['field']] = $field;
            }
            ok(isset($byField['label']) && $byField['label']['before'] === '选项A', '标签改前值要留存');
            ok(isset($byField['sort']) && (int)$byField['sort']['after'] === 2, '排序变化要留存');
            ok(isset($byField['status']) && (int)$byField['status']['after'] === 0, '启停变化要留存');
            ok(!isset($byField['type_id']), '没动的字段不进差异');
        } finally {
            Db::name('change_log')->where('resource', 'cccms:dict_item')->where('resource_id', $dataId)->delete();
            if ($dataId > 0) {
                Db::name('dict_data')->where('id', $dataId)->delete();
            }
            Db::name('dict_type')->where('id', $typeId)->delete();
        }
    }, true);
};
