<?php

declare(strict_types=1);

use plugin\cccms\app\middleware\UploadTmpGuard;
use plugin\cccms\support\UploadBootstrap;
use Webman\Http\Request;
use Webman\Http\Response;
use Workerman\Protocols\Http;

return static function (): void {
    suite('上传临时目录兜底（UploadBootstrap）');

    /**
     * `apply()` 改的是 `Http::$uploadTmpDir` 这个进程级静态属性，
     * 用例之间会互相污染 —— 每条都还原，跑完不影响后续上传相关断言。
     */
    $withRestore = static function (callable $fn): void {
        $before = Http::uploadTmpDir();
        try {
            $fn();
        } finally {
            Http::uploadTmpDir($before);
        }
    };

    test('默认候选：挑中的目录真能落临时文件，且设置真正生效', function () use ($withRestore): void {
        $withRestore(function (): void {
            $picked = UploadBootstrap::apply();

            ok($picked !== '', '必须挑出一个目录');
            same($picked, Http::uploadTmpDir(), '挑中的目录要写回 workerman，不能只返回不设置');

            $probe = tempnam($picked, 'verify.');
            ok($probe !== false, '挑中的目录必须能创建临时文件');

            // tempnam 在目标目录写不进时会偷偷回退系统临时目录，落点必须核对
            $landed = realpath(dirname((string)$probe));
            $target = realpath($picked);
            ok($landed !== false && $target !== false && strcasecmp($landed, $target) === 0, '临时文件必须落在选中的目录里');

            @unlink((string)$probe);
        });
    });

    test('候选是普通文件时跳过，落到下一个可用目录', function () use ($withRestore): void {
        $file = runtime_path() . '_probe_not_dir';
        file_put_contents($file, 'x');

        try {
            $withRestore(function () use ($file): void {
                $picked = UploadBootstrap::apply([$file, (string)sys_get_temp_dir()]);

                ok(strcasecmp((string)sys_get_temp_dir(), $picked) === 0, '不可用的候选必须跳过，继续试下一个');
            });
        } finally {
            @unlink($file);
        }
    });

    test('目录不存在时自己建出来（runtime 被整个清空的场景）', function () use ($withRestore): void {
        $dir = runtime_path() . 'upload-tmp-test' . DIRECTORY_SEPARATOR . 'nested';

        try {
            $withRestore(function () use ($dir): void {
                $picked = UploadBootstrap::apply([$dir]);

                same($dir, $picked, '应当创建并选中该目录');
                ok(is_dir($dir), '目录必须真的被创建，而不是只改了配置');
            });
        } finally {
            @rmdir($dir);
            @rmdir(dirname($dir));
        }
    });

    test("全局中间件必须注册在 '@' 键上（写成 '' 只对无插件的请求生效）", function (): void {
        $config = (array)require base_path() . '/config/middleware.php';

        // webman 里真正"所有插件都吃"的插槽是 instances['']['@']；'' 是各插件自己的链，
        // 写错位置的表现是「中间件注册成功但永远不执行」，且不会报任何错。
        ok(isset($config['@']), "config/middleware.php 必须用 '@' 键，不能是 ''");
        ok(
            in_array(UploadTmpGuard::class, (array)$config['@'], true),
            "'@' 全局链里必须登记 UploadTmpGuard"
        );
    });

    test('中间件只在 multipart 请求上修目录，且本次请求即生效', function () use ($withRestore): void {
        $dead = runtime_path() . '_dead_upload_dir';
        file_put_contents($dead, 'x'); // 用普通文件冒充"坏目录"，跨平台表现一致

        try {
            $withRestore(function () use ($dead): void {
                $mw = new UploadTmpGuard();

                // 非 multipart：不解析 body，也就不该碰上传临时目录
                Http::uploadTmpDir($dead);
                $calls = 0;
                $mw->process(
                    new Request("POST /v1/x HTTP/1.1\r\nHost: a\r\nContent-Type: application/json\r\n\r\n"),
                    static function () use (&$calls): Response {
                        $calls++;

                        return new Response(200);
                    }
                );
                same($dead, Http::uploadTmpDir(), '普通请求不该触碰上传临时目录');
                same(1, $calls, '中间件必须继续执行后续链路');

                // multipart：必须当场把目录换掉，而不是等下一次巡检
                $mw->process(
                    new Request("POST /v1/x HTTP/1.1\r\nHost: a\r\nContent-Type: multipart/form-data; boundary=x\r\n\r\n"),
                    static fn (): Response => new Response(200)
                );
                ok(Http::uploadTmpDir() !== $dead, 'multipart 请求必须当场修好目录');
                ok(@is_dir(Http::uploadTmpDir()), '修好后的目录必须真实存在');
            });
        } finally {
            @unlink($dead);
        }
    });

    test('所有候选都不可用时不改动现有设置，让第一次上传如实报错', function () use ($withRestore): void {
        $a = runtime_path() . '_probe_a';
        $b = runtime_path() . '_probe_b';
        file_put_contents($a, 'x');
        file_put_contents($b, 'x');

        try {
            $withRestore(function () use ($a, $b): void {
                $before = Http::uploadTmpDir();
                $picked = UploadBootstrap::apply([$a, $b]);

                same($before, $picked, '没有可用目录时应原样返回当前设置');
                same($before, Http::uploadTmpDir(), '没有可用目录时不要改设置');
            });
        } finally {
            @unlink($a);
            @unlink($b);
        }
    });
};
