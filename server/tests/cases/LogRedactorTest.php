<?php

declare(strict_types=1);

use plugin\cccms\support\LogRedactor;

return static function (): void {
    suite('日志脱敏：插件配置键（命名空间 / 组合词）');

    test('带命名空间的插件凭证键会被脱敏', function (): void {
        $out = LogRedactor::redact([
            'plugin.demo.secret'          => 'a',
            'callback_secret'                    => 'b',
            'plugin.demo.ticket_key'        => 'c',
            'upload.cos_secret_key'              => 'd',
            'upload.oss_access_key_secret'       => 'e',
            'mail.password'                      => 'f',
        ]);

        same('******', $out['plugin.demo.secret'], '插件 secret 必须脱敏');
        same('******', $out['callback_secret'], '订阅任务的回调验证密钥必须脱敏');
        same('******', $out['plugin.demo.ticket_key'], 'HMAC 票据密钥必须脱敏');
        same('******', $out['upload.cos_secret_key'], 'cos SecretKey 必须脱敏');
        same('******', $out['upload.oss_access_key_secret'], 'oss AK Secret 必须脱敏');
        same('******', $out['mail.password'], 'SMTP 密码必须脱敏');
    });

    test('无分隔写法同样拦住（accesskeysecret / callbacksecret）', function (): void {
        ok(LogRedactor::isSensitive('accesskeysecret'));
        ok(LogRedactor::isSensitive('callbacksecret'));
        ok(LogRedactor::isSensitive('AppPassword'));
        ok(!LogRedactor::isSensitive('keyword'), 'keyword 不是 key');
        ok(!LogRedactor::isSensitive('keys'), 'keys 不是 key');
    });

    test('开关 / 过期时间这类"含敏感词但不是凭证"的键保留原值', function (): void {
        $out = LogRedactor::redact([
            'plugin.demo.token_encrypt_required' => '1',
            'access_token_expires_at'                   => '2026-11-07 12:00:00',
            'token_type'                                => 'Bearer',
        ]);

        same('1', $out['plugin.demo.token_encrypt_required'], '开关必须保留，否则排查时分不清开没开');
        same('2026-11-07 12:00:00', $out['access_token_expires_at']);
        same('Bearer', $out['token_type']);
    });

    test('嵌套结构递归脱敏，普通字段不动', function (): void {
        $out = LogRedactor::redact([
            'values' => [
                'plugin.demo.rate_limit' => '60',
                'plugin.demo.secret'      => 'x',
                'nested'                         => ['app_secret' => 'y', 'name' => 'ok'],
            ],
        ]);

        same('60', $out['values']['plugin.demo.rate_limit']);
        same('******', $out['values']['plugin.demo.secret']);
        same('******', $out['values']['nested']['app_secret']);
        same('ok', $out['values']['nested']['name']);
    });

    test('redactJson 只处理合法 JSON，纯文本原样返回', function (): void {
        same(null, LogRedactor::redactJson(null));
        same('plain text', LogRedactor::redactJson('plain text'), '非 JSON 不能强行正则替换');

        $json = LogRedactor::redactJson('{"plugin.demo.ticket_key":"k","page":1}');
        contains('******', (string)$json);
        contains('"page":1', (string)$json, '普通字段保留');
        ok(!str_contains((string)$json, '"k"'), '密钥值不能出现在结果里');
    });
};
