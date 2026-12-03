<?php

declare(strict_types=1);

namespace plugin\cccms\command;

use plugin\cccms\support\Capability;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * 导出「能力清单」为静态 Markdown（接口 / 权限节点 / 参数 / 是否写 + 命令 + 公共工具）。
 *
 * 与 `cccms:apidoc:export` 的分工：
 *   - `apidoc:export` 给**机器**（Apifox / codegen）——完整 OpenAPI 规范；
 *   - 本命令给**人和助手**——一页看完「有哪些能力、各自要什么权限、有没有现成命令/工具」。
 *
 * 产物入库（`docs/能力清单.md`），改了接口或新增命令后重新生成，评审时能直接看 diff。
 */
#[AsCommand('cccms:capability:export', '导出能力清单到 docs/能力清单.md')]
class CapabilityExportCommand extends Command
{
    protected function configure(): void
    {
        $this->addOption('out', null, InputOption::VALUE_REQUIRED, '输出路径（相对项目根目录）', 'docs/能力清单.md');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $markdown = Capability::markdown();
        } catch (Throwable $e) {
            $output->writeln('<error>生成失败：' . $e->getMessage() . '</error>');

            return Command::FAILURE;
        }

        $relative = (string)$input->getOption('out');
        // Windows 下拼路径要用真实分隔符，否则会得到 `D:\app/docs/x.md` 这种混合分隔符
        $target = (str_starts_with($relative, '/') || preg_match('#^[A-Za-z]:[\\\\/]#', $relative) === 1)
            ? $relative
            : dirname(base_path()) . DIRECTORY_SEPARATOR . ltrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $relative), DIRECTORY_SEPARATOR);

        $dir = dirname($target);
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            $output->writeln('<error>无法创建目录：' . $dir . '</error>');

            return Command::FAILURE;
        }

        if (file_put_contents($target, $markdown) === false) {
            $output->writeln('<error>写入失败：' . $target . '</error>');

            return Command::FAILURE;
        }

        $output->writeln('<info>已导出</info> ' . $target);

        return Command::SUCCESS;
    }
}
