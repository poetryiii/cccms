<?php

declare(strict_types=1);

namespace plugin\cccms\command;

use plugin\cccms\support\LogAnchor;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * 生成 / 校验审计链的库外锚点。
 *
 * 用法：
 *   php webman cccms:log-anchor             # 生成当日锚点（幂等）
 *   php webman cccms:log-anchor --verify    # 校验锚点目录的签名 / 串联 / 链尾单调性
 *
 * 锚点文件在 `runtime/anchors/`，**必须由运维同步到库外**（独立主机 / 只追加对象存储）。
 * 留在同一台机器上只能防「误操作」，防不住拿下整机的攻击者。
 */
#[AsCommand('cccms:log-anchor', '生成 / 校验审计链库外锚点')]
class LogAnchorCommand extends Command
{
    protected function configure(): void
    {
        $this->addOption('verify', null, InputOption::VALUE_NONE, '校验锚点目录而不是生成当日锚点');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            if ($input->getOption('verify')) {
                $problems = LogAnchor::verify();
                if ($problems !== []) {
                    foreach ($problems as $problem) {
                        $output->writeln('<error>' . $problem . '</error>');
                    }

                    return Command::FAILURE;
                }

                $output->writeln('<info>锚点校验通过</info>：' . LogAnchor::dir());

                return Command::SUCCESS;
            }

            $anchor = LogAnchor::daily();
            $output->writeln(sprintf(
                '<info>已生成锚点</info> %s，链尾 id=%d hash=%s…',
                (string)$anchor['date'],
                (int)$anchor['tail_id'],
                substr((string)$anchor['tail_hash'], 0, 12)
            ));

            return Command::SUCCESS;
        } catch (Throwable $e) {
            $output->writeln('<error>锚点操作失败：' . $e->getMessage() . '</error>');

            return Command::FAILURE;
        }
    }
}
