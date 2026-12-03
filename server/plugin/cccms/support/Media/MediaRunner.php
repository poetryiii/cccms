<?php

declare(strict_types=1);

namespace plugin\cccms\support\Media;

/**
 * 外部媒体命令的执行器：`proc_open` + **数组 argv**（不经 shell）。
 *
 * ## 为什么不照抄下沉前的 `shell_exec` + `escapeshellarg` 拼接
 *
 * 拼接字符串总能被某个奇怪的路径（含引号、含换行、含 `%`）绕过去；
 * 数组 argv 则由 PHP 直接 `execve`，没有 shell 解释这一层，注入面为零。
 * 项目里已有成熟范式（`support/Terminal` 的白名单命令、`DbBackup/Dumper::exec()`），
 * 这一层做的是「同一件事的通用版」：不绑命令白名单，但只允许**代码构造**的 argv。
 *
 * ## 为什么永不抛异常
 *
 * 媒体处理全部是**增强能力**（封面、时长、缩略图）：失败的正确姿态是「这条视频没有封面」，
 * 而不是「整批视频传不上去」。调用方只需要看返回值决定降级，不需要 try/catch。
 */

final class MediaRunner
{
    /**
     * 执行一条命令。
     *
     * @param  array<int,string> $argv          完整命令（含可执行文件，第一项）
     * @param  int|null          $timeout       秒；null = 读配置（默认 30）
     * @param  int|null          $outputLimit   单流输出上限（字节）；null = 读配置
     * @return array{exit_code:int,stdout:string,stderr:string,timed_out:bool,truncated:bool}
     */
    public static function run(array $argv, ?int $timeout = null, ?int $outputLimit = null): array
    {
        $argv = array_values(array_map(static fn ($part): string => (string)$part, $argv));

        $result = [
            'exit_code' => -1,
            'stdout'    => '',
            'stderr'    => '',
            'timed_out' => false,
            'truncated' => false,
        ];

        if ($argv === [] || !function_exists('proc_open')) {
            return $result;
        }

        $timeout     = $timeout ?? (int)config('plugin.cccms.media.timeout', 30);
        $outputLimit = $outputLimit ?? (int)config('plugin.cccms.media.output_limit', 65536);

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        // array 形式：Windows 上不会经过 cmd.exe，Posix 上不会经过 /bin/sh
        $process = @proc_open($argv, $descriptors, $pipes, null, null, ['bypass_shell' => true]);
        if (!is_resource($process)) {
            return $result;
        }

        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $start = microtime(true);

        while (true) {
            foreach ([1, 2] as $index) {
                $key  = $index === 1 ? 'stdout' : 'stderr';
                $chunk = fread($pipes[$index], 8192);
                if ($chunk === false || $chunk === '') {
                    continue;
                }
                if (strlen($result[$key]) >= $outputLimit) {
                    $result['truncated'] = true;
                    continue;
                }
                $result[$key] .= substr($chunk, 0, $outputLimit - strlen($result[$key]));
            }

            $status = proc_get_status($process);
            if (!$status['running']) {
                // 退出码只在进程结束后的第一次读取有效，先存下来
                $result['exit_code'] = (int)$status['exitcode'];
                break;
            }

            if ($timeout > 0 && microtime(true) - $start > $timeout) {
                proc_terminate($process, 9);
                $result['timed_out'] = true;
                $result['exit_code'] = -1;
                break;
            }

            usleep(20_000);
        }

        // 进程退出后管道里可能还有残留（尤其被 kill 时）
        foreach ([1, 2] as $index) {
            $key = $index === 1 ? 'stdout' : 'stderr';
            $rest = stream_get_contents($pipes[$index]);
            if (is_string($rest) && $rest !== '') {
                $room = $outputLimit - strlen($result[$key]);
                if ($room <= 0) {
                    $result['truncated'] = true;
                } else {
                    $result[$key] .= substr($rest, 0, $room);
                }
            }
            fclose($pipes[$index]);
        }

        proc_close($process);

        return $result;
    }
}
