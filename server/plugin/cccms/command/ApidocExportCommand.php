<?php

declare(strict_types=1);

namespace plugin\cccms\command;

use plugin\cccms\support\OpenApi;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * 导出 OpenAPI 规范为静态文件。
 *
 * 为什么需要：`/apidoc` 只能在服务跑起来、库连得上时看。没有文件产物时，
 *   - 接口变更进不了 PR diff（评审时看不到"这次动了哪些接口"）；
 *   - 客户端 codegen、第三方对接、离线交付文档都拿不到稳定契约。
 *
 * 产物入库（`docs/openapi.json`），CI 重新生成后与仓库比对：不一致说明改了接口却没更新文档。
 *
 * 因此它是**开发/CI 专用**命令：产物写在站点根之外的仓库根 `docs/`，
 * 线上跑没有意义，还会在部署目录上一级凭空建出 `docs/`，故默认按 `APP_DEBUG` 拦截。
 */
#[AsCommand('cccms:apidoc:export', '导出 OpenAPI 规范到 docs/openapi.json')]
class ApidocExportCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addOption('out', null, InputOption::VALUE_REQUIRED, '输出路径（相对项目根目录）', 'docs/openapi.json')
            ->addOption('server', null, InputOption::VALUE_REQUIRED, 'servers[0].url（前端请求前缀，含 /api）', '/api')
            ->addOption('force', null, InputOption::VALUE_NONE, '非调试环境（APP_DEBUG=false）也允许写入');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        // 线上部署只有 `server/`，没有仓库根的 `docs/`：拦住误跑，避免往部署目录上一级写文件。
        if (!(bool)config('app.debug', false) && !$input->getOption('force')) {
            $output->writeln('<error>已拒绝：当前环境未开启 APP_DEBUG。</error>');
            $output->writeln('该命令只用于本地 / CI 生成入库的接口契约文件；确实要在此环境执行请加 <comment>--force</comment>。');

            return Command::FAILURE;
        }

        try {
            $spec = OpenApi::build((string)$input->getOption('server'));
        } catch (Throwable $e) {
            $output->writeln('<error>生成失败：' . $e->getMessage() . '</error>');

            return Command::FAILURE;
        }

        $relative = (string)$input->getOption('out');
        // 与 `CapabilityExportCommand` 同口径：Windows 下拼路径要用真实分隔符，
        // 否则会得到 `D:\app/docs/openapi.json` 这种混合分隔符。
        $target = (str_starts_with($relative, '/') || preg_match('#^[A-Za-z]:[\\\\/]#', $relative) === 1)
            ? $relative
            : dirname(base_path()) . DIRECTORY_SEPARATOR . ltrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $relative), DIRECTORY_SEPARATOR);

        $dir = dirname($target);
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            $output->writeln('<error>无法创建目录：' . $dir . '</error>');

            return Command::FAILURE;
        }

        $json = json_encode($spec, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if ($json === false) {
            $output->writeln('<error>序列化失败：' . json_last_error_msg() . '</error>');

            return Command::FAILURE;
        }

        if (file_put_contents($target, $json . "\n") === false) {
            $output->writeln('<error>写入失败：' . $target . '</error>');

            return Command::FAILURE;
        }

        $count = is_array($spec['paths'] ?? null) ? count($spec['paths']) : 0;
        $output->writeln('<info>已导出</info> ' . $target . '（' . $count . ' 个路径）');

        return Command::SUCCESS;
    }
}
