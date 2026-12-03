<?php

declare(strict_types=1);

namespace plugin\cccms\command;

use plugin\cccms\support\ChangeLog;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * 按资源查看变更时间线（「这条数据被改成了什么」）。
 *
 * 为什么先给命令而不是页面：留痕的价值在**排障与追责**，这两件事发生在终端和事后，
 * 不在业务页面里。等有第二个消费方（比如订单详情要展示变更历史）再补接口与组件，
 * 避免为一处需求先造一套通用 UI。
 */
#[AsCommand('cccms:change-log', '按资源查看变更时间线（改前 / 改后）')]
class ChangeLogListCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addOption('resource', 'r', InputOption::VALUE_REQUIRED, '资源类型，如 cccms:dict_item')
            ->addOption('id', null, InputOption::VALUE_REQUIRED, '资源 ID', '0')
            ->addOption('limit', 'l', InputOption::VALUE_REQUIRED, '最多显示多少条', '20');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $resource = trim((string)$input->getOption('resource'));
        if ($resource === '') {
            $output->writeln('<error>缺少 --resource（例如 --resource=cccms:dict_item --id=12）</error>');

            return Command::INVALID;
        }

        try {
            $items = ChangeLog::timeline($resource, (int)$input->getOption('id'), (int)$input->getOption('limit'));
        } catch (Throwable $e) {
            $output->writeln('<error>查询失败：' . $e->getMessage() . '</error>');

            return Command::FAILURE;
        }

        if ($items === []) {
            $output->writeln('<comment>没有找到变更记录</comment>');

            return Command::SUCCESS;
        }

        foreach ($items as $item) {
            $output->writeln(sprintf(
                '<info>#%d %s</info> %s  %s  %s%s',
                $item['id'],
                $item['action'],
                $item['create_time'],
                $item['operator_name'] !== '' ? $item['operator_name'] : '-',
                $item['key'] !== '' ? '「' . $item['key'] . '」' : '',
                $item['reason'] !== '' ? ' 理由：' . $item['reason'] : ''
            ));

            foreach ($item['fields'] as $field) {
                $output->writeln(sprintf(
                    '    %s: %s → %s',
                    $field['field'],
                    self::cell($field['before']),
                    self::cell($field['after'])
                ));
            }
        }

        return Command::SUCCESS;
    }

    private static function cell(mixed $value): string
    {
        if ($value === null) {
            return '(空)';
        }

        return is_scalar($value) ? (string)$value : (string)json_encode($value, JSON_UNESCAPED_UNICODE);
    }
}
