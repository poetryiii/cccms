<?php

declare(strict_types=1);

use plugin\cccms\support\Environment;
use plugin\cccms\support\Upgrader;

return static function (): void {
    suite('危险功能统一门禁（P2-8）');

    test('注册表登记了在线升级与代码生成器', function (): void {
        ok(isset(Environment::DANGEROUS['upgrade']), 'upgrade 必须登记在 Environment::DANGEROUS');
        ok(isset(Environment::DANGEROUS['generator']), 'generator 必须登记在 Environment::DANGEROUS');
    });

    test('未登记的功能名被拒绝（不静默放行）', function (): void {
        try {
            Environment::blockedBy('unregistered_feature');
            fail('未登记的危险功能必须抛 InvalidArgumentException');
        } catch (InvalidArgumentException) {
            ok(true);
        }
    });

    test('blockedBy 只返回三种状态，且与目录自检一致', function (): void {
        $blocked = Environment::blockedBy('upgrade');
        ok(in_array($blocked, ['', 'environment', 'switch'], true), "非法返回值：{$blocked}");

        // 部署形态（三项特征不齐）下必须是硬拦截，开关打开也不放行
        if (!Environment::isDevLayout()) {
            same('environment', $blocked, '非开发布局必须报环境闸');
            same(false, Environment::featureEnabled('upgrade'), '非开发布局不能让危险功能可用');
        }
    });

    /*
     * APP_ENV 一票否决：整仓部署（git pull / 镜像里带前端源码）时目录特征齐全，
     * 单靠 marker 判断会误判成开发环境，必须留一条运维可用的硬开关。
     *
     * 缓存按 APP_ENV 取值分桶，所以 putenv 之后无需等 TTL 就能生效 ——
     * 这条用例同时覆盖了「改完环境变量要立刻生效」这个行为。
     */
    $withEnv = static function (array $vars, callable $fn): void {
        $backup = [];
        foreach ($vars as $key => $value) {
            $backup[$key] = getenv($key);
            putenv($value === null ? $key : $key . '=' . $value);
        }
        try {
            $fn();
        } finally {
            foreach ($backup as $key => $value) {
                putenv($value === false ? $key : $key . '=' . $value);
            }
        }
    };

    test('APP_ENV=production 一票否决：目录特征齐全也按线上处理', function () use ($withEnv): void {
        $withEnv(['APP_ENV' => 'production'], function (): void {
            same(true, Environment::isProdForced(), 'APP_ENV=production 必须被识别');
            same(false, Environment::isDevLayout(), '显式生产不允许判成开发布局');
            same('environment', Environment::blockedBy('upgrade'), '显式生产必须报环境闸');
            same(false, Environment::featureEnabled('upgrade'), '显式生产不能让在线升级可用');
            same(false, Environment::featureEnabled('generator'), '显式生产不能让代码生成器可用');
        });
    });

    test('APP_ENV 写 development 不会额外放开危险功能', function () use ($withEnv): void {
        $withEnv(['APP_ENV' => 'development'], function (): void {
            same(false, Environment::isProdForced(), 'development 不算强制生产');
            same(
                Environment::missingMarkers() === [],
                Environment::isDevLayout(),
                '开发布局仍由三项目录特征决定，环境名不能替代它'
            );
        });
    });

    test('开发布局判定 = 三项特征齐全且未被否决', function (): void {
        same(
            Environment::missingMarkers() === [] && !Environment::isProdForced(),
            Environment::isDevLayout(),
            'isDevLayout 必须与 missingMarkers / isProdForced 保持一致'
        );
    });

    /*
     * 开关三态：未配置（null）= 自动，只在开发布局下放行；显式 false 必须仍然关闭。
     *
     * 自动模式的安全性来自「环境闸在前」—— 非开发布局时 featureEnabled() 直接返回 false，
     * 根本走不到开关判断，所以线上不会因为「忘了配一行」而打开写文件能力。
     */
    test('生成器开关未配置时按开发布局自动放行', function (): void {
        // 测试进程只加载了 config/、没有加载 plugin 配置，所以该键天然是「未配置」；
        // 若某个环境显式配过它，这条用例不适用（下面的三态用例覆盖解析本身）
        if (config('plugin.cccms.generator.enable') !== null) {
            return;
        }

        same(
            Environment::isDevLayout(),
            Environment::featureEnabled('generator'),
            '未配置 = 自动：开发布局下启用，其余一律禁用'
        );
        same(
            Environment::isDevLayout() ? '' : 'environment',
            Environment::blockedBy('generator'),
            '自动模式下不应再报开关闸'
        );
    });

    test('升级开关：未配置默认关闭，true/false 为显式声明', function () use ($withEnv): void {
        $file = dirname(__DIR__, 2) . '/plugin/cccms/config/upgrade.php';

        $withEnv(['CCCMS_UPGRADE_ENABLE' => null], function () use ($file): void {
            same(false, (require $file)['enable'], '未配置 = 关闭（覆盖源码属供应链风险，必须显式授权）');
        });

        $withEnv(['CCCMS_UPGRADE_ENABLE' => ''], function () use ($file): void {
            same(false, (require $file)['enable'], '空串同样视为未配置');
        });

        $withEnv(['CCCMS_UPGRADE_ENABLE' => 'false'], function () use ($file): void {
            same(false, (require $file)['enable'], 'false = 显式关闭');
        });

        $withEnv(['CCCMS_UPGRADE_ENABLE' => 'true'], function () use ($file): void {
            same(true, (require $file)['enable'], 'true = 显式开启');
        });
    });



    test('生成器开关三态解析：未配置=自动，true/false=显式', function () use ($withEnv): void {
        $file = dirname(__DIR__, 2) . '/plugin/cccms/config/generator.php';

        $withEnv(['CCCMS_GENERATOR_ENABLE' => null], function () use ($file): void {
            same(null, (require $file)['enable'], '未配置 = null（自动）');
        });

        $withEnv(['CCCMS_GENERATOR_ENABLE' => ''], function () use ($file): void {
            same(null, (require $file)['enable'], '空串同样视为未配置');
        });

        $withEnv(['CCCMS_GENERATOR_ENABLE' => 'false'], function () use ($file): void {
            same(false, (require $file)['enable'], 'false = 显式关闭');
        });

        $withEnv(['CCCMS_GENERATOR_ENABLE' => 'true'], function () use ($file): void {
            same(true, (require $file)['enable'], 'true = 显式开启');
        });
    });
};
