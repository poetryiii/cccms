<?php

declare(strict_types=1);

namespace plugin\cccms\command;

use Throwable;

/**
 * 体检 `env` 组：环境配置巡检（数据库账号、密钥默认值、调试开关）。
 *
 * 只报不修：体检命令改配置会把「检查」变成「变更」，CI 里尤其危险。
 *
 * 由 `DoctorCommand` 组合。
 */
trait DoctorEnvTrait
{
    /**
     * 环境与危险开关。这里只做"能静态判断"的部分：真实连通性由 /healthz 负责。
     *
     * @return array<int,array{level:string,file:string,line:int,msg:string}>
     */
    private static function checkEnv(): array
    {
        $findings = [];
        $production = strtolower((string)getenv('APP_ENV')) === 'production';

        // 三把密钥：缺失 / 占位符 / 过短都不可接受
        foreach (['JWT_SECRET' => 32, 'DATA_ENCRYPT_KEY' => 32, 'AUDIT_SIGNING_KEY' => 32] as $key => $min) {
            $value = (string)(getenv($key) ?: '');
            if ($value === '') {
                $findings[] = self::envFinding('error', $key . ' 未配置');
                continue;
            }
            if (str_starts_with($value, '__GENERATE')) {
                $findings[] = self::envFinding('error', $key . ' 仍是模板占位符，请执行 php -r "echo bin2hex(random_bytes(32));" 生成后填入');
                continue;
            }
            if (strlen($value) < $min) {
                $findings[] = self::envFinding('error', $key . ' 长度不足 ' . $min . ' 字节');
            }
        }

        $user = (string)(getenv('DB_USERNAME') ?: '');
        $pass = (string)(getenv('DB_PASSWORD') ?: '');
        if ($user === 'root' || $pass === '' || $pass === '123456' || $pass === '__CHANGE_ME__') {
            $findings[] = self::envFinding(
                $production ? 'error' : 'warn',
                '数据库账号使用了默认值（' . $user . '），生产必须改用最小权限账号与强口令'
            );
        }

        // 注：APP_DEBUG 的生产拦截已按系统所有者要求移除（生产也需可见错误详情），
        // 故此处不再就 production + APP_DEBUG 报错；但该组合会把 SQL/路径吐给客户端，
        // 仍属于风险提示范畴，可在需要时改为 warn 级提示。

        $cors = (string)(getenv('CORS_ORIGIN') ?: '');
        if ($production && $cors === '*') {
            $findings[] = self::envFinding('error', '生产环境 CORS_ORIGIN 不得为 *');
        }

        // 云存储 SDK 按需安装：启用但未安装时，报错会发生在「用户点了上传之后」，
        // 现场排查成本远高于在这里提前拦住
        try {
            $driver = \plugin\cccms\support\storage\StorageManager::current();
        } catch (\Throwable) {
            $driver = 'local'; // 配置源不可用时无法判断，交给其它分组
        }
        $sdk = \plugin\cccms\support\storage\StorageManager::sdk($driver);
        if ($sdk !== null && !class_exists($sdk['class'])) {
            $findings[] = self::envFinding(
                'error',
                "当前存储驱动 {$driver} 缺少 SDK：composer require {$sdk['package']}"
                    . '（或把「系统设置 → 上传 → 存储驱动」改回 local）'
            );
        }

        return $findings;
    }

    /** @return array{level:string,file:string,line:int,msg:string} */
    private static function envFinding(string $level, string $msg): array
    {
        return ['level' => $level, 'file' => 'server/.env', 'line' => 0, 'msg' => $msg];
    }

    private static function envBool(string $key): bool
    {
        $raw = strtolower(trim((string)(getenv($key) ?: '')));

        return in_array($raw, ['1', 'true', 'on', 'yes'], true);
    }

    /**
     * 把各检查器统一的 findings 结构收敛成本命令的结构（缺字段补默认值）。
     *
     * @param  array<int,array<string,mixed>> $findings
     * @return array<int,array{level:string,file:string,line:int,msg:string}>
     */
    private static function normalize(array $findings): array
    {
        return array_map(static fn (array $f): array => [
            'level' => (string)($f['level'] ?? 'error'),
            'file'  => (string)($f['file'] ?? ''),
            'line'  => (int)($f['line'] ?? 0),
            'msg'   => (string)($f['msg'] ?? ''),
        ], $findings);
    }
}
