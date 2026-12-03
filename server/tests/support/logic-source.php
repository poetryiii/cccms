<?php

declare(strict_types=1);

/**
 * 读取 Logic 类源码（**含它组合的 trait**）。
 *
 * 拆分超大文件后，实现可能落在同目录的 `XxxTrait.php` 里。断言「实现口径」的用例
 * 必须把主类与 trait 拼起来看：否则每拆一次文件就要改一堆用例，而口径其实没变。
 *
 * 放在全局命名空间（不并入 Fixture.php）是因为 Fixture.php 在 `Cccms\Test` 命名空间下，
 * 而用例文件都是全局的 —— 定义在命名空间里会变成 `Cccms\Test\oeLogicSource`，
 * 用例里裸调就找不到。
 */
function oeLogicSource(string $file): string
{
    $code = (string)file_get_contents($file);

    if (preg_match_all('/^\s*use\s+(\w+Trait);/m', $code, $matches) > 0) {
        foreach (array_unique($matches[1]) as $trait) {
            $traitFile = dirname($file) . '/' . $trait . '.php';
            if (is_file($traitFile)) {
                $code .= "\n" . (string)file_get_contents($traitFile);
            }
        }
    }

    return $code;
}
