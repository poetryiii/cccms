<?php

declare(strict_types=1);

namespace plugin\cccms\command;

use plugin\cccms\app\logic\MaintenanceLogic;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * 同步运行期元数据：菜单 / 按钮权限节点 / 业务插件表结构 / 缓存。
 *
 * 与后台「系统同步」按钮**共用同一份实现**（`MaintenanceLogic::refresh()`），
 * 所以「界面点一下」和「命令行跑一遍」的结果完全一致 —— 这里只是 CLI 入口。
 *
 * 用法：
 *   php webman cccms:refresh                  # 全部（menu + perm + schema + cache）
 *   php webman cccms:refresh --scope=menu     # 只同步 db/menu.php 的目录 / 菜单
 *   php webman cccms:refresh --scope=perm     # 只同步 #[Permission] 按钮节点
 *   php webman cccms:refresh --scope=schema   # 只执行各插件 db/schema.sql（幂等）
 *   php webman cccms:refresh --scope=cache    # 只清配置 / 权限缓存
 *
 * 只校验不写库用 `cccms:perm-scan`（CI / 提交前门禁）。
 */
#[AsCommand('cccms:refresh', '同步菜单 / 权限节点 / 插件表结构 / 缓存（替代 menu-sync + perm-scan）')]
class RefreshCommand extends Command
{
    protected function configure(): void
    {
        $this->addOption('scope', null, InputOption::VALUE_REQUIRED, '同步范围：all（默认）| menu | perm | schema | cache');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $scope = (string)($input->getOption('scope') ?: 'all');

        try {
            $result = MaintenanceLogic::refresh($scope);
        } catch (Throwable $e) {
            $output->writeln('<error>同步失败：' . $e->getMessage() . '</error>');

            return Command::FAILURE;
        }

        foreach ($result as $name => $detail) {
            if ($name === 'cost') {
                continue;
            }
            $output->writeln("  <info>{$name}</info> " . json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }

        $output->writeln('<info>同步完成</info> 耗时 ' . (int)($result['cost']['total'] ?? 0) . ' ms');

        return Command::SUCCESS;
    }
}
