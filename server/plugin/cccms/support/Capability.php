<?php

declare(strict_types=1);

namespace plugin\cccms\support;

use plugin\cccms\support\OpenApi\Naming;
use ReflectionClass;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

/**
 * 能力清单：一次导出「有哪些接口、要什么权限、参数是什么、是不是写」以及「有哪些命令与工具」。
 *
 * ## 为什么从 OpenApi 派生而不是另建一张表
 *
 * 另建一张「能力表」就等于把接口信息抄第二遍：路由改了、注解改了，表不会自己跟着变，
 * 最后两处不一致时没人知道该信哪个。这里的唯一事实源是**路由表 + 权限注解**（`OpenApi`），
 * 本类只做「换一种排布 + 补命令/工具两段」。所以它**不落库**，产物是一份 Markdown。
 *
 * ## 命令与工具为什么要一起列
 *
 * 二次开发时真正要查的是「这个能力有没有现成的实现」：接口之外还有控制台命令（建库、
 * 同步权限、体检、归档）与 `support/` 里的公共工具（分页、脱敏、导出、加解密……）。
 * 三者散在目录里时，新人只能靠 grep 猜名字；列在一起才看得出「哪些应该复用、不该重造」。
 *
 * 工具说明直接读类注释首行（不反射：以免加载全部 support 类时碰到依赖运行时的类）。
 */
final class Capability
{
    /**
     * 结构化能力清单（供命令 / 测试使用）。
     *
     * @return array{
     *     operations:int,writes:int,reads:int,slugs:int,plugins:array<string,array{title:string,groups:array<int,array{key:string,title:string,operations:array<int,array<string,mixed>>}>}>,
     *     commands:array<int,array{name:string,summary:string,plugin:string}>,
     *     tools:array<int,array{class:string,summary:string}>
     * }
     */
    public static function manifest(): array
    {
        $operations = OpenApi::operations();

        $plugins = [];
        $slugs   = [];
        $writes  = 0;
        foreach ($operations as $item) {
            $plugin = (string)$item['plugin'];
            $group  = (string)$item['group'];

            $plugins[$plugin] ??= ['title' => Naming::pluginTitle($plugin), 'groups' => []];
            $plugins[$plugin]['groups'][$group] ??= [
                'key' => $group,
                'title' => Naming::groupTitle($group),
                'operations' => [],
            ];

            if ($item['slug'] !== null) {
                $slugs[(string)$item['slug']] = true;
            }
            if ($item['write']) {
                $writes++;
            }

            $plugins[$plugin]['groups'][$group]['operations'][] = [
                'id' => (string)$item['id'],
                'method' => (string)$item['method'],
                'path' => (string)$item['path'],
                'summary' => (string)$item['summary'],
                'slug' => $item['slug'],
                'write' => (bool)$item['write'],
                'params' => count($item['params']),
                'table' => $item['table'],
            ];
        }

        // 插件内分组按 key 排序：分组 key 就是权限点的前两段，排好后同模块的接口挨在一起
        foreach ($plugins as &$plugin) {
            ksort($plugin['groups']);
            $plugin['groups'] = array_values($plugin['groups']);
        }
        unset($plugin);

        return [
            'operations' => count($operations),
            'writes' => $writes,
            'reads' => count($operations) - $writes,
            'slugs' => count($slugs),
            'plugins' => $plugins,
            'commands' => self::commands(),
            'tools' => self::tools(),
        ];
    }

    /** Markdown 产物：概览 + 接口能力 + 控制台命令 + 公共工具 */
    public static function markdown(): string
    {
        $data  = self::manifest();
        $lines = [
            '# 能力清单',
            '',
            '> 由 `php webman cccms:capability:export` 生成，**不要手改**：改接口/注解后重新生成。',
            '> 数据源是「路由表 + 权限注解」与目录扫描，和 `/apidoc` 页面同一套口径。',
            '',
            '## 概览',
            '',
            '| 项 | 数量 |',
            '|---|---|',
            '| 接口 | ' . $data['operations'] . ' |',
            '| 写接口 | ' . $data['writes'] . ' |',
            '| 读接口 | ' . $data['reads'] . ' |',
            '| 权限节点 | ' . $data['slugs'] . ' |',
            '| 插件 | ' . count($data['plugins']) . ' |',
            '| 控制台命令 | ' . count($data['commands']) . ' |',
            '| 公共工具类 | ' . count($data['tools']) . ' |',
            '',
            '「是否写」与运行时闸门同源（`ReadOnlyGate::isWrite()`）：GET/HEAD/OPTIONS 与声明了',
            '`readLike` 的 POST（预览、导出模板）算读，其余算写。导出脱敏、只读角色都按这一列判。',
            '',
        ];

        foreach ($data['plugins'] as $plugin => $info) {
            $lines[] = '## 插件 ' . $info['title'] . '（`' . $plugin . '`）';
            $lines[] = '';
            foreach ($info['groups'] as $group) {
                $lines[] = '### ' . $group['title'] . '（`' . $group['key'] . '`）';
                $lines[] = '';
                $lines[] = '| 接口 | 权限节点 | 读写 | 参数 | 主表 | 说明 |';
                $lines[] = '|---|---|---|---|---|---|';
                foreach ($group['operations'] as $op) {
                    $lines[] = '| `' . self::cell($op['method'] . ' ' . $op['path']) . '`'
                        . ' | ' . ($op['slug'] !== null ? '`' . self::cell((string)$op['slug']) . '`' : '—')
                        . ' | ' . ($op['write'] ? '写' : '读')
                        . ' | ' . $op['params']
                        . ' | ' . ($op['table'] !== null ? '`' . self::cell((string)$op['table']) . '`' : '—')
                        . ' | ' . self::cell($op['summary'])
                        . ' |';
                }
                $lines[] = '';
            }
        }

        $lines[] = '## 控制台命令';
        $lines[] = '';
        $lines[] = '| 命令 | 说明 | 插件 |';
        $lines[] = '|---|---|---|';
        foreach ($data['commands'] as $command) {
            $lines[] = '| `' . self::cell($command['name']) . '` | ' . self::cell($command['summary'])
                . ' | ' . $command['plugin'] . ' |';
        }
        $lines[] = '';

        $lines[] = '## 公共工具（`support/`）';
        $lines[] = '';
        $lines[] = '| 类 | 说明 |';
        $lines[] = '|---|---|';
        foreach ($data['tools'] as $tool) {
            $lines[] = '| `' . self::cell($tool['class']) . '` | ' . self::cell($tool['summary']) . ' |';
        }
        $lines[] = '';

        return implode("\n", $lines);
    }

    /**
     * 控制台命令清单（名字与说明取 `#[AsCommand]`，不在本类重复维护）。
     *
     * @return array<int,array{name:string,summary:string,plugin:string}>
     */
    private static function commands(): array
    {
        $items = [];
        foreach (self::plugins() as $plugin) {
            foreach (self::phpFiles($plugin, 'command') as $file) {
                $class = self::classOf($plugin, 'command', $file);
                if ($class === null || !class_exists($class)) {
                    continue;
                }
                try {
                    $attrs = (new ReflectionClass($class))->getAttributes(AsCommand::class);
                    if ($attrs === []) {
                        continue;
                    }
                    $command = $attrs[0]->newInstance();
                    $items[] = [
                        'name' => $command->name,
                        'summary' => (string)($command->description ?? ''),
                        'plugin' => $plugin,
                    ];
                } catch (Throwable) {
                    // 单个命令反射失败不影响整份清单
                    continue;
                }
            }
        }

        usort($items, static fn (array $a, array $b): int => $a['name'] <=> $b['name']);

        return $items;
    }

    /**
     * 公共工具类清单：只看 `support/` 下的类文件，说明取类注释首行。
     *
     * 刻意不反射：`support/` 里有依赖容器 / 请求上下文的类，为了一份清单把它们全加载
     * 一遍不划算，而且一旦某个类在 CLI 下加载失败，整份清单就崩了。
     *
     * @return array<int,array{class:string,summary:string}>
     */
    private static function tools(): array
    {
        $items = [];
        foreach (self::plugins() as $plugin) {
            foreach (self::phpFiles($plugin, 'support') as $file) {
                $class = self::classOf($plugin, 'support', $file);
                if ($class === null) {
                    continue;
                }
                $items[] = ['class' => $class, 'summary' => self::summaryOf($file)];
            }
        }

        usort($items, static fn (array $a, array $b): int => $a['class'] <=> $b['class']);

        return $items;
    }

    /** @return array<int,string> */
    private static function plugins(): array
    {
        $names = [];
        foreach (glob(base_path() . '/plugin/*', GLOB_ONLYDIR) ?: [] as $dir) {
            $names[] = basename($dir);
        }
        sort($names);

        return $names;
    }

    /**
     * 某插件某目录下的全部 PHP 文件（含一级子目录）。
     *
     * @return array<int,string>
     */
    private static function phpFiles(string $plugin, string $dir): array
    {
        $base = base_path() . '/plugin/' . $plugin . '/' . $dir;
        if (!is_dir($base)) {
            return [];
        }

        $files = [];
        $walker = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($walker as $file) {
            if ($file->isFile() && strtolower($file->getExtension()) === 'php') {
                $files[] = $file->getPathname();
            }
        }
        sort($files);

        return $files;
    }

    /** 由文件路径还原类名；解析不到（抽象文件、片段）返回 null */
    private static function classOf(string $plugin, string $dir, string $file): ?string
    {
        $relative = str_replace('\\', '/', substr($file, strlen(base_path() . '/plugin/' . $plugin . '/')));

        return 'plugin\\' . $plugin . '\\' . str_replace('/', '\\', substr($relative, 0, -4));
    }

    /** 类注释首行（去掉 `/**`、`*` 与结尾句号噪声） */
    private static function summaryOf(string $file): string
    {
        $source = (string)@file_get_contents($file);
        if ($source === '' || preg_match('#/\*\*(.*?)\*/#s', $source, $m) !== 1) {
            return '—';
        }

        foreach (explode("\n", $m[1]) as $line) {
            $line = trim(ltrim(trim($line), '*'));
            if ($line !== '' && !str_starts_with($line, '@')) {
                return $line;
            }
        }

        return '—';
    }

    /** 表格单元格转义：竖线会截断列，换行会把一行拆成两行 */
    private static function cell(string $value): string
    {
        return str_replace(['|', "\r", "\n"], ['\\|', ' ', ' '], $value);
    }
}
