<?php

declare(strict_types=1);

namespace plugin\cccms\command;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * 后端语言包 key 对称校验。
 *
 * 为什么需要：`zh-CN` 加了 key、`en-US` 忘了加，运行时不会报错 ——
 * 英文用户看到的是 key 本身（`user.batch_assign`），只有切到英文才会发现。
 * 前端已有 `npm run i18n:check`，后端一直没有，这里补齐同一口径。
 *
 * 判定：以 `zh-CN` 为基准，逐文件比对 key 集合（递归展开嵌套数组）。
 * 只报差异，不校验值（不同语言的文案长度天然不同）。
 */
#[AsCommand('cccms:i18n-check', '校验后端语言包 key 对称（以 zh-CN 为基准）')]
class I18nCheckCommand extends Command
{
    private const BASE_LOCALE = 'zh-CN';

    private const LOCALES = ['zh-CN', 'en-US'];

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $root = base_path() . '/plugin';
        $problems = [];

        foreach (glob($root . '/*/lang/' . self::BASE_LOCALE, GLOB_ONLYDIR) ?: [] as $baseDir) {
            $plugin = basename(dirname(dirname($baseDir)));
            $baseKeys = $this->keysOf($baseDir);

            foreach (self::LOCALES as $locale) {
                if ($locale === self::BASE_LOCALE) {
                    continue;
                }
                $dir = dirname($baseDir) . '/' . $locale;
                if (!is_dir($dir)) {
                    $problems[] = "{$plugin}: 缺少 {$locale} 语言包目录";
                    continue;
                }

                $keys = $this->keysOf($dir);
                foreach (array_diff(array_keys($baseKeys), array_keys($keys)) as $missing) {
                    $problems[] = "{$plugin}/{$locale}: 缺少 key {$missing}（" . ($baseKeys[$missing] ?? '') . '）';
                }
                foreach (array_diff(array_keys($keys), array_keys($baseKeys)) as $extra) {
                    $problems[] = "{$plugin}/{$locale}: 多余 key {$extra}（" . ($keys[$extra] ?? '') . '）';
                }
            }
        }

        if ($problems === []) {
            $output->writeln('<info>通过</info>：语言包 key 对称');

            return Command::SUCCESS;
        }

        foreach ($problems as $problem) {
            $output->writeln('<error>✗</error> ' . $problem);
        }
        $output->writeln('');
        $output->writeln('共 ' . count($problems) . ' 处不一致（基准：' . self::BASE_LOCALE . '）');

        return Command::FAILURE;
    }

    /**
     * 取某语言包目录下所有 key（形如 `user.batch_assign` => 相对文件路径）。
     *
     * @return array<string,string>
     */
    private function keysOf(string $dir): array
    {
        $out = [];

        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($dir) + 1, -4));
            $data = require $file->getPathname();
            if (!is_array($data)) {
                continue;
            }

            foreach ($this->flatten($data) as $key) {
                $out[$key] = $relative . '.php';
            }
        }

        ksort($out);

        return $out;
    }

    /**
     * @param array<string,mixed> $data
     * @return string[]
     */
    private function flatten(array $data, string $prefix = ''): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            $path = $prefix === '' ? (string)$key : $prefix . '.' . $key;
            if (is_array($value)) {
                $out = array_merge($out, $this->flatten($value, $path));
                continue;
            }
            $out[] = $path;
        }

        return $out;
    }
}
