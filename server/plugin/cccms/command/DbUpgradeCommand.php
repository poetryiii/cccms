<?php

declare(strict_types=1);

namespace plugin\cccms\command;

use plugin\cccms\support\Migrator;
use plugin\cccms\support\SqlFileRunner;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * 初始化数据库结构与种子数据（幂等，可重复执行）。
 *
 * 执行顺序（顺序有意义）：
 *   1. 核心 `db/schema.sql`（基线结构：CREATE TABLE IF NOT EXISTS）+ 全新库的基线迁移登记
 *   2. 各业务插件 `db/schema.sql`
 *   3. 结构迁移 `db/migrations/*.sql`（版本化，见 `Migrator`：只跑待执行的增量）
 *   4. 核心 `db/seed.sql`（INSERT IGNORE / WHERE NOT EXISTS）
 *   5. 各业务插件 `db/seed.sql`
 *
 * 结构变更的**发布**写法是新增一条迁移（`db/migrations/YYYYMMDDHHMMSS_描述.sql`）。
 * 若同时把该结构也写进 `schema.sql`，必须同步抬升文件里的 `@schema-baseline`（规则见文件头）。
 * 迁移在种子之前：种子里的 INSERT 可能依赖迁移新增的列，顺序颠倒会在全新库上失败。
 *
 * ## 全新库为什么要登记基线
 *
 * `@schema-baseline` 覆盖范围内的结构与初始数据已全部合并进 `schema.sql` / `seed.sql`。
 * 全新库按它们建出来的表已经有这些列，再重放对应迁移的 ADD COLUMN 必然报 1060。
 * 所以本命令在**建表之前**判断是不是全新库（核心表 `sys_config` 不存在），是则让
 * `Migrator::markBaseline()` 把 `@schema-baseline` 覆盖范围内的迁移直接登记为已执行。
 * 运行中实例的库不参与这条捷径，仍按原逻辑重放 pending 迁移。
 *
 * 本命令把 1~3 串起来，是为了让「全新安装」仍然只需一条命令；
 * 已部署环境的结构升级走 `cccms:db-migrate`（同一套迁移内核，只跑待执行的部分）。
 */
#[AsCommand('cccms:db-upgrade', '初始化数据库结构与种子数据（幂等，可重复执行）')]
class DbUpgradeCommand extends Command
{
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        // 1. 核心建表
        $base = base_path() . '/plugin/cccms/db/';

        // 判定必须放在建表之前：schema.sql 一跑完 sys_config 就存在了。
        // 只有「全新库 + 声明了基线」才走登记捷径，已部署库一概按原逻辑重放 pending 迁移。
        $baseline = Migrator::schemaBaseline();
        $freshInstall = $baseline !== null
            && !Migrator::tableExists(Migrator::physicalTable('config'));

        try {
            $n = SqlFileRunner::run($base . 'schema.sql');
            $output->writeln("  <info>核心 SQL</info> schema.sql（{$n} 条）");
        } catch (Throwable $e) {
            $output->writeln("  <error>核心 SQL 失败</error> schema.sql：{$e->getMessage()}");

            return Command::FAILURE;
        }

        if ($baseline !== null && $freshInstall) {
            try {
                $marked = Migrator::markBaseline($baseline);
                if ($marked !== []) {
                    $output->writeln(
                        "  <info>基线迁移登记</info> 共 " . count($marked)
                        . " 条（≤ {$baseline}，结构已在 schema.sql 中）"
                    );
                }
            } catch (Throwable $e) {
                $output->writeln("  <error>基线迁移登记失败</error> {$e->getMessage()}");

                return Command::FAILURE;
            }
        }

        // 2. 业务插件建表
        $pluginStatements = 0;
        foreach (SqlFileRunner::pluginSchemaFiles() as $file) {
            $plugin = SqlFileRunner::pluginNameOf($file);
            try {
                $n = SqlFileRunner::run($file);
                $pluginStatements += $n;
                $output->writeln("  <info>插件 schema</info> {$plugin}（{$n} 条）");
            } catch (Throwable $e) {
                $output->writeln("  <error>插件 schema 失败</error> {$plugin}：{$e->getMessage()}");

                return Command::FAILURE;
            }
        }
        if ($pluginStatements > 0) {
            $output->writeln("<info>业务插件表结构：共执行 {$pluginStatements} 条语句</info>");
        }

        // 3. 结构迁移（版本化：只有未执行的才会跑；结构性变更已折叠进各插件 schema.sql，
        //    全新库由 @schema-baseline 标记为已执行，运行中的实例在此增量补齐）
        try {
            $skipped    = [];
            $migrations = Migrator::up(false, $skipped);
            foreach ($skipped as $item) {
                $output->writeln("  <comment>结构迁移已对齐，跳过</comment> {$item}");
            }
            if ($migrations === []) {
                $output->writeln('  <info>结构迁移</info> 无待执行迁移');
            }
            foreach ($migrations as $item) {
                $output->writeln("  <info>结构迁移</info> {$item}");
            }
        } catch (Throwable $e) {
            $output->writeln("  <error>结构迁移失败</error> {$e->getMessage()}");

            return Command::FAILURE;
        }

        // 4. 核心种子
        try {
            $n = SqlFileRunner::run($base . 'seed.sql');
            $output->writeln("  <info>核心 SQL</info> seed.sql（{$n} 条）");
        } catch (Throwable $e) {
            $output->writeln("  <error>核心 SQL 失败</error> seed.sql：{$e->getMessage()}");

            return Command::FAILURE;
        }

        // 5. 业务插件种子数据
        $pluginSeeds = 0;
        foreach (SqlFileRunner::pluginSeedFiles() as $file) {
            $plugin = SqlFileRunner::pluginNameOf($file);
            try {
                $n = SqlFileRunner::run($file);
                $pluginSeeds += $n;
                $output->writeln("  <info>插件 seed</info> {$plugin}（{$n} 条）");
            } catch (Throwable $e) {
                $output->writeln("  <error>插件 seed 失败</error> {$plugin}：{$e->getMessage()}");

                return Command::FAILURE;
            }
        }
        if ($pluginSeeds > 0) {
            $output->writeln("<info>业务插件种子数据：共执行 {$pluginSeeds} 条语句</info>");
        }

        return Command::SUCCESS;
    }
}
