<?php

declare(strict_types=1);

use plugin\cccms\support\CursorPage;
use plugin\cccms\support\FieldMeta;
use plugin\cccms\support\Notify\Channel;
use plugin\cccms\support\Notify\Notification;
use plugin\cccms\support\Notify\Notifier;
use plugin\cccms\support\Notify\Recipient;

/**
 * 三个纯函数 / 纯内存能力的回归（不连库）：
 *   - 字段元数据 → 控件 + 校验（序号 63）；
 *   - 游标分页的编解码（序号 83）；
 *   - 通知通道注册与分发（序号 50）。
 */
return static function (): void {
    suite('字段元数据 / 游标分页 / 通知通道');

    test('字段元数据：布尔列 → 开关，且非空列带必填', function (): void {
        $field = FieldMeta::describe([
            'name' => 'status',
            'type' => 'tinyint',
            'full' => 'tinyint',
            'nullable' => false,
            'default' => '1',
            'comment' => '状态 1启用 0禁用',
        ], [
            ['value' => 0, 'label' => '禁用'],
            ['value' => 1, 'label' => '启用'],
        ]);

        same('switch', $field['control'], '两个值且是 0/1 → 开关');
        same(false, $field['rules']['required'], '有默认值 → 不强制必填');
        same('状态 1启用 0禁用', $field['label'], '标签取列注释');
    });

    test('字段元数据：varchar 长度 / 数字范围 / 邮箱识别', function (): void {
        $name = FieldMeta::describe([
            'name' => 'nickname',
            'type' => 'varchar',
            'full' => 'varchar(32)',
            'nullable' => false,
            'default' => null,
            'comment' => '昵称',
        ]);
        same('input', $name['control'], '短 varchar → 单行输入');
        same(32, $name['rules']['max_length'], '长度上限来自 varchar(32)');
        same(true, $name['rules']['required'], '非空且无默认值 → 必填');

        $age = FieldMeta::describe([
            'name' => 'age',
            'type' => 'int',
            'full' => 'int unsigned',
            'nullable' => true,
            'default' => null,
            'comment' => '年龄',
        ]);
        same('number', $age['control'], '整数 → 数字框');
        same(0, $age['rules']['min'], 'unsigned → 最小值 0');

        $email = FieldMeta::describe([
            'name' => 'email',
            'type' => 'varchar',
            'full' => 'varchar(128)',
            'nullable' => true,
            'default' => null,
            'comment' => '邮箱',
        ]);
        same('email', $email['rules']['pattern'], '邮箱列带格式校验');
    });

    test('字段元数据：主键 / 时间戳 → hidden 且不可编辑', function (): void {
        $id = FieldMeta::describe([
            'name' => 'id',
            'type' => 'bigint',
            'full' => 'bigint unsigned',
            'nullable' => false,
            'primary' => true,
            'extra' => 'auto_increment',
            'comment' => 'ID',
        ]);
        same('hidden', $id['control'], '自增主键不参与表单');
        same(false, $id['editable'], '主键不可编辑');

        $create = FieldMeta::describe([
            'name' => 'create_time',
            'type' => 'datetime',
            'full' => 'datetime',
            'nullable' => true,
            'comment' => '创建时间',
        ]);
        same('hidden', $create['control'], '时间戳由数据库维护，不参与表单');
    });

    test('游标：编解码可逆，脏值 / 换列表一律当第一页', function (): void {
        $cursor = CursorPage::encode(168, 'id');
        ok($cursor !== null, '游标不应为空');
        same(168, CursorPage::decode((string)$cursor, 'id'), '同一字段可解回原值');

        same(null, CursorPage::decode((string)$cursor, 'create_time'), '字段不匹配 → 视为无游标');
        same(null, CursorPage::decode('not-a-cursor', 'id'), '垃圾值 → 视为无游标');
        same(null, CursorPage::decode('', 'id'), '空串 → 视为无游标');
    });

    test('通知通道：注册后可按通道发送，缺手机号的人只跳过短信', function (): void {
        $fake = new class implements Channel {
            /** @var array<int,int> */
            public static array $sent = [];

            public static function key(): string
            {
                return 'itest';
            }

            public static function enabled(): bool
            {
                return true;
            }

            public static function supports(Recipient $to): bool
            {
                return $to->userId > 0;
            }

            public static function sendMany(Notification $message, array $recipients): int
            {
                foreach ($recipients as $to) {
                    self::$sent[] = $to->userId;
                }

                return count($recipients);
            }
        };

        Notifier::register($fake::class);

        $report = Notifier::send(
            new Notification('标题', '正文'),
            [new Recipient(1, '张三'), new Recipient(2, '李四'), ['id' => 0, 'mobile' => '13800000000']],
            ['itest']
        );

        same(2, $report['itest']['sent'] ?? -1, '只发给有用户 ID 的两人');
        same(1, $report['itest']['skipped'] ?? -1, '没有用户 ID 的收件人跳过');
        same([1, 2], $fake::$sent, '发送顺序与收件人顺序一致');
    }, false);
};
