<?php

declare(strict_types=1);

namespace plugin\cccms\command;

use plugin\cccms\support\PermScanner;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * 权限注解校验（**只校验、不写库**，供提交前 / CI 门禁使用）。
 *
 * 写库（同步按钮节点）统一走 `cccms:refresh --scope=perm`，与后台「系统同步」按钮
 * 共用 `MaintenanceLogic`，避免「命令写一遍、界面写一遍」出现两套结果。
 *
 * 本命令只有一个行为：校验并返回退出码。没有开关参数 —— 门禁命令不应该有「跳过」开关。
 */
#[AsCommand('cccms:perm-scan', '校验权限注解（只校验不写库；写库请用 cccms:refresh --scope=perm）')]
class PermScanCommand extends Command
{
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $items = PermScanner::scanAllPlugins();

        $output->writeln('<info>扫描到 ' . count($items) . ' 个方法</info>');

        $errors = PermScanner::validate($items);
        foreach ($errors as $e) {
            $output->writeln("<error>{$e}</error>");
        }
        if ($errors) {
            $output->writeln('<error>校验失败，共 ' . count($errors) . ' 处错误</error>');

            return Command::FAILURE;
        }

        // `#[NoAuth]` 的氛围检查：只提示、不阻断（理由见 PermScanner::auditNoAuth）
        $warnings = PermScanner::auditNoAuth($items);
        foreach ($warnings as $warning) {
            $output->writeln("<comment>{$warning}</comment>");
        }
        if ($warnings) {
            $output->writeln('<comment>提示：' . count($warnings) . ' 个登录即可的接口缺少「为什么」注释（不阻断）</comment>');
        }

        $output->writeln('<info>校验通过</info>（本命令不写库；同步按钮节点请用 cccms:refresh --scope=perm）');

        return Command::SUCCESS;
    }
}
