<?php

declare(strict_types=1);

namespace plugin\cccms\support;

/**
 * 版本锚点：`git describe` 的结果，供升级基线与「当前版本」展示使用。
 *
 * 为什么不再写死：基线版本是「当前代码基于上游哪个发布」的锚点，写死后每次发版
 * 都要人工改配置，而漏改的后果是升级比对拿错基线（把上游的新文件当成"本地改过"，
 * 直接跳过不覆盖）。仓库里有 tag，就让 tag 当唯一事实来源。
 *
 * 取值顺序：
 *   1. `CCCMS_UPGRADE_BASE`（显式覆盖，给"离线部署 / 无 .git"的现场留口子）；
 *   2. `git describe --tags --always --dirty`（有 tag 时形如 `v0.1.0-3-gabc1234`）；
 *   3. 兜底常量（生产是「已构建」形态、没有 .git，也能给出一个稳定值）。
 *
 * 结果进程内缓存一次：配置加载期为每个请求调用，不能每次都 spawn git。
 */
final class Version
{
    /** 读不到 git 时的兜底版本（与首个正式 tag 对齐） */
    public const FALLBACK = 'v0.1.0';

    /** git 命令超时（秒）：仓库损坏时不能让配置加载卡住 */
    private const GIT_TIMEOUT = 1;

    private static ?string $resolved = null;

    public static function base(): string
    {
        if (self::$resolved !== null) {
            return self::$resolved;
        }

        $env = getenv('CCCMS_UPGRADE_BASE');
        if (is_string($env) && trim($env) !== '') {
            return self::$resolved = trim($env);
        }

        return self::$resolved = self::fromGit() ?? self::FALLBACK;
    }

    private static function fromGit(): ?string
    {
        // base_path() 是 server 目录（可能带尾斜杠），仓库根是它的上一级
        $root = dirname(rtrim(base_path(), '/\\'));
        if (!is_dir($root . '/.git')) {
            return null;
        }

        $git = (string)(getenv('CCCMS_UPGRADE_GIT') ?: 'git');

        // 不用 shell_exec：`shell_exec` 在部分生产环境被 disable_functions 禁掉，
        // 用 proc_open 可以拿到退出码并设置超时，失败时静默回落到兜底值。
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = @proc_open(
            [$git, '-C', $root, 'describe', '--tags', '--always', '--dirty'],
            $descriptors,
            $pipes
        );
        if (!is_resource($process)) {
            return null;
        }

        fclose($pipes[0]);
        $output = trim((string)stream_get_contents($pipes[1]));
        fclose($pipes[1]);
        fclose($pipes[2]);

        $deadline = microtime(true) + self::GIT_TIMEOUT;
        while (proc_get_status($process)['running'] === true) {
            if (microtime(true) > $deadline) {
                proc_terminate($process);
                proc_close($process);

                return null;
            }
            usleep(10_000);
        }

        return proc_close($process) === 0 && $output !== '' ? $output : null;
    }
}
