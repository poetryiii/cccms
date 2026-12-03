<?php

declare(strict_types=1);

namespace plugin\cccms\command;

use plugin\cccms\support\Migrator;
use plugin\cccms\support\SchemaAligner;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * 数据库结构迁移（版本化）。
 *
 * 与 `cccms:db-upgrade` 的分工：
 *   - `db-upgrade`：**全新安装**。建表 + 种子数据，幂等，可重复执行；
 *   - `db-migrate`：**结构变更**。按 `plugin/{插件}/db/migrations/*.sql` 的顺序执行未应用的迁移，
 *     并写 `sys_migration` 记录（含 checksum，改动历史会被 status 检出）。
 *
 * 发布流程固定为两条命令，顺序不可交换：先 `db-upgrade`（保证基线存在），再 `db-migrate`。
 */
#[AsCommand('cccms:db-migrate', '执行数据库结构迁移（--status 查看状态 / --rollback 回滚最近批次）')]
class DbMigrateCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addOption('status', null, InputOption::VALUE_NONE, '只查看迁移状态（pending / applied / drifted / interrupted）')
            // 默认 false = 未传；传了 `--rollback` 不带值 = null（回滚 1 批）；`--rollback=2` = '2'
            ->addOption('rollback', null, InputOption::VALUE_OPTIONAL, '回滚最近 N 个批次（默认 1）', false)
            ->addOption('dry-run', null, InputOption::VALUE_NONE, '只打印将执行的语句，不改库')
            // DDL 隐式提交导致迁移中断时留下 batch=0 断点；人工补齐结构后显式确认
            ->addOption('ack', null, InputOption::VALUE_REQUIRED, '确认中断迁移已人工补齐并登记为已执行（plugin/name）')
            // 另一种出路：清掉 batch=0 断点后重放（已对齐的语句会自动跳过）
            ->addOption('resume', null, InputOption::VALUE_REQUIRED, '清掉中断断点并重放该迁移（plugin/name）')
            // 存量库补 CHECK 约束：schema.sql 里有、库里没有的那些（幂等，可重复执行）
            ->addOption('align', null, InputOption::VALUE_NONE, '把 schema.sql 里缺失的 CHECK 约束补齐到存量库');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            if ($input->getOption('status')) {
                return $this->showStatus($output);
            }

            $ack = $input->getOption('ack');
            if (is_string($ack) && $ack !== '') {
                Migrator::ack($ack);
                $output->writeln("<info>已确认中断迁移</info> {$ack}");

                return Command::SUCCESS;
            }

            $rollback = $input->getOption('rollback');
            $dryRun   = (bool)$input->getOption('dry-run');

            if ($input->getOption('align')) {
                return $this->align($output, $dryRun);
            }

            if ($rollback !== false) {
                $batches = is_string($rollback) && $rollback !== '' ? (int)$rollback : 1;
                $skipped = [];
                $done    = Migrator::down($batches, $dryRun, $skipped);
                $this->reportSkipped($output, $skipped);
                $this->report($output, $done, '已回滚');

                return Command::SUCCESS;
            }

            $resume = $input->getOption('resume');
            if (is_string($resume) && $resume !== '') {
                Migrator::resume($resume);
                $output->writeln("<comment>已清掉中断断点</comment> {$resume}，开始重放");
            }

            $skipped = [];
            $done    = Migrator::up($dryRun, $skipped);
            $this->reportSkipped($output, $skipped);
            $this->report($output, $done, '已执行');

            return Command::SUCCESS;
        } catch (Throwable $e) {
            $output->writeln('<error>迁移失败：' . $e->getMessage() . '</error>');

            return Command::FAILURE;
        }
    }

    /**
     * 补齐 schema.sql 里存在、但存量库缺失的 CHECK 约束。
     *
     * 存量库常见的状态是：schema.sql 一直在加 `ck_xxx`，但没有人写过对应 ALTER，
     * 依赖约束的工具（`SchemaMeta` → OpenAPI 值域、角色类型校验）就静默失效。
     * 只补 CHECK：新增约束会校验存量数据，失败当场报错，不会悄悄改数据。
     */
    private function align(OutputInterface $output, bool $dryRun): int
    {
        $result = SchemaAligner::alignChecks($dryRun);

        foreach ($result['added'] as $item) {
            $output->writeln(($dryRun ? '  <comment>将执行</comment> ' : '  <info>已补齐</info> ') . $item);
        }

        foreach ($result['failed'] as $item) {
            $output->writeln('  <error>失败</error> ' . $item);
        }

        $output->writeln(sprintf(
            '<info>已存在 %d 条；%s %d 条；失败 %d 条</info>',
            $result['skipped'],
            $dryRun ? '待补齐' : '本次补齐',
            count($result['added']),
            count($result['failed'])
        ));

        return $result['failed'] === [] ? Command::SUCCESS : Command::FAILURE;
    }

    private function showStatus(OutputInterface $output): int
    {
        $rows = Migrator::status();
        if ($rows === []) {
            $output->writeln('<comment>没有可用的迁移文件</comment>');

            return Command::SUCCESS;
        }

        foreach ($rows as $row) {
            $tag = match ($row['state']) {
                'applied'     => '<info>applied</info>',
                'drifted'     => '<error>drifted</error>',
                'interrupted' => '<error>interrupted</error>',
                default       => '<comment>pending</comment>',
            };
            $batch = $row['batch'] > 0 ? ' batch=' . $row['batch'] : '';
            $output->writeln("  {$tag}{$batch}  {$row['plugin']}/{$row['name']}");
        }

        $problems = Migrator::problems();
        foreach ($problems as $p) {
            $output->writeln('<error>' . $p . '</error>');
        }

        return $problems === [] ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * 打「已对齐、跳过」的语句。
     *
     * 这些语句不是失败：库里已经是目标结构（缺列 / 缺索引 / 重复键）。但必须可见 ——
     * 否则一次真正的键名写错也会被当成「已对齐」悄悄跳过。
     *
     * @param array<int,string> $skipped
     */
    private function reportSkipped(OutputInterface $output, array $skipped): void
    {
        foreach ($skipped as $item) {
            $output->writeln('  <comment>已对齐，跳过</comment> ' . $item);
        }
    }

    /** @param array<int,string> $done */
    private function report(OutputInterface $output, array $done, string $verb): void
    {
        if ($done === []) {
            $output->writeln('<info>没有需要处理的迁移</info>');

            return;
        }

        foreach ($done as $item) {
            $output->writeln("  <info>{$verb}</info> {$item}");
        }
        $output->writeln('<info>共 ' . count($done) . ' 条</info>');
    }
}
