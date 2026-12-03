<?php

declare(strict_types=1);

use plugin\cccms\support\SecretProvider;

/**
 * 密钥来源（文件挂载 / Vault）的解析与注入。
 *
 * 只测纯逻辑与文件读取：真连 Vault 需要起服务，属于部署验收项；
 * 而「KV v1 / v2 的响应体长得不一样」「密钥文件末尾换行要不要去掉」这类
 * 一旦写错就会导致「密钥明明配了却校验失败」的问题，必须在这里钉死。
 */
return static function (): void {
    suite('密钥来源');

    test('Vault KV v2 从 data.data 取键', function (): void {
        $body = ['data' => ['data' => ['JWT_SECRET' => 'a', 'DB_PASSWORD' => 'b'], 'metadata' => ['version' => 1]]];

        same(['JWT_SECRET' => 'a', 'DB_PASSWORD' => 'b'], SecretProvider::parseVaultPayload($body, 2));
    });

    test('Vault KV v1 从 data 直接取键', function (): void {
        $body = ['data' => ['JWT_SECRET' => 'a', 'DATA_ENCRYPT_KEY' => 'c']];

        same(['JWT_SECRET' => 'a', 'DATA_ENCRYPT_KEY' => 'c'], SecretProvider::parseVaultPayload($body, 1));
    });

    test('只接管白名单键，忽略数组值与未登记键', function (): void {
        $body = ['data' => ['data' => [
            'JWT_SECRET' => 'a',
            'UNKNOWN_KEY' => 'x',          // 不在白名单
            'DB_PASSWORD' => ['nested'],   // 不是标量
        ]]];

        same(['JWT_SECRET' => 'a'], SecretProvider::parseVaultPayload($body, 2));
    });

    test('密钥文件只去掉行尾换行，保留前导空格', function (): void {
        $file = tempnam(sys_get_temp_dir(), 'secret_');
        file_put_contents($file, "  spaced-secret  \n");

        try {
            same('  spaced-secret', SecretProvider::readSecretFile($file), '前导空格属于密钥本身');
        } finally {
            @unlink($file);
        }
    });

    test('文件不存在时报错（不静默返回空串）', function (): void {
        $thrown = false;

        try {
            SecretProvider::readSecretFile(sys_get_temp_dir() . '/cccms-not-exists-' . bin2hex(random_bytes(4)));
        } catch (RuntimeException) {
            $thrown = true;
        }

        ok($thrown, '读不到密钥文件必须抛异常：静默返回空串会表现成"密钥未配置"，排查方向就偏了');
    });

    test('`*_FILE` 挂载能被识别（值取自文件而非同名环境变量）', function (): void {
        $file = tempnam(sys_get_temp_dir(), 'secret_');
        file_put_contents($file, "from-file\n");

        $before = getenv('JWT_SECRET');
        putenv('JWT_SECRET=from-env');
        putenv('JWT_SECRET_FILE=' . $file);

        try {
            $sources = SecretProvider::fromFiles();
            same('from-file', $sources['JWT_SECRET'] ?? '', '挂载文件的值必须覆盖 .env 里那份');
        } finally {
            putenv('JWT_SECRET_FILE');
            putenv('JWT_SECRET' . ($before === false ? '' : '=' . $before));
            @unlink($file);
        }
    });

    test('未配置 VAULT_ADDR 时不做事（本地开发零配置）', function (): void {
        $before = getenv('VAULT_ADDR');
        putenv('VAULT_ADDR');

        try {
            ok(!SecretProvider::vaultEnabled(), '未配置即为关闭');
            same([], SecretProvider::fromVault());
        } finally {
            if ($before !== false) {
                putenv('VAULT_ADDR=' . $before);
            }
        }
    });
};
