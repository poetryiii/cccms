<?php

declare(strict_types=1);

namespace plugin\cccms\command;

use plugin\cccms\app\logic\MediaBackfillLogic;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * 存量附件回填：给媒体能力上线之前入库的附件补时长 / 宽高 / 封面 / 缩略图。
 *
 * 为什么需要手动跑：回填要读回对象并逐条解码，几千条附件一次性做完会长时间占满 CPU，
 * 所以做成「有上限、可续跑」的命令，而不是挂在启动流程里。
 *
 * 用法：
 *   php webman cccms:media-backfill --dry-run        # 先看量级与失败原因
 *   php webman cccms:media-backfill --limit=200      # 跑一轮
 *   php webman cccms:media-backfill --type=video     # 只补视频
 *
 * 可重复执行：只处理「四列里有空值」的行，已补齐的不会再碰，也不会重生成已有的封面/缩略图
 * （重生成会换 URL，前端缓存和外部引用都会失效）。
 */
#[AsCommand('cccms:media-backfill', '为存量附件回填时长/宽高/封面/缩略图（可重复执行）')]
class MediaBackfillCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addOption('dry-run', null, InputOption::VALUE_NONE, '只统计，不写库')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, '单轮处理行数', (string)MediaBackfillLogic::DEFAULT_LIMIT)
            ->addOption('after-id', null, InputOption::VALUE_REQUIRED, '从哪个 id 之后开始（分轮续跑）', '0')
            ->addOption('type', null, InputOption::VALUE_REQUIRED, 'all / video / image', 'all');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $dryRun = (bool)$input->getOption('dry-run');

        try {
            $result = MediaBackfillLogic::run(
                $dryRun,
                (int)$input->getOption('limit'),
                (int)$input->getOption('after-id'),
                (string)$input->getOption('type')
            );
        } catch (Throwable $e) {
            $output->writeln('<error>回填失败：' . $e->getMessage() . '</error>');

            return Command::FAILURE;
        }

        foreach ($result['messages'] as $message) {
            $output->writeln('  <comment>' . $message . '</comment>');
        }

        $output->writeln(sprintf(
            '%s扫描 %d 行；补元数据 %d；补封面 %d；补缩略图 %d；跳过 %d；失败 %d',
            $dryRun ? '<comment>[dry-run]</comment> ' : '<info></info>',
            $result['scanned'],
            $result['meta'],
            $result['covers'],
            $result['thumbs'],
            $result['skipped'],
            $result['failed']
        ));

        try {
            // 与本次扫描同一口径（含 --type）：否则只补视频时提示的数字永不下降
            $remaining = MediaBackfillLogic::remaining((string)$input->getOption('type'));
        } catch (Throwable) {
            $remaining = -1;
        }

        if ($remaining > 0) {
            $output->writeln(sprintf(
                '  <comment>还有 %d 行待处理，可用 --after-id=%d 续跑（不带参数再跑一次也行）</comment>',
                $remaining,
                $result['last_id']
            ));
        }

        return $result['failed'] > 0 ? Command::FAILURE : Command::SUCCESS;
    }
}
