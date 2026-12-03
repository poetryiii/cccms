<?php

declare(strict_types=1);

/**
 * 文案长度门禁：后端中文提示 ≤ 30 字。
 *
 * 判据来自 `docs/1120优化建议.md` §4：文案只回答「发生了什么 / 什么后果 / 下一步做什么」，
 * 超出的部分是读者不需要的噪音 —— 它不影响任何分支，只会让错误提示变得没人读。
 *
 * 为什么是 30 字：移动端/窄屏的一行走不完，超过就要折行，用户开始跳读。
 * 为什么只查后端：前端语言包还留着历史长文案（见文档剩余项），先锁住已清理的一侧。
 */
return static function (): void {
    suite('文案长度（后端中文 ≤ 30 字）');

    test('语言包里的中文提示不超过 30 字', static function (): void {
        $violations = [];

        foreach (glob(dirname(__DIR__, 2) . '/plugin/*/lang/zh-CN/*.php') ?: [] as $file) {
            foreach ((array)require $file as $key => $value) {
                if (!is_string($value) || !preg_match('/[\x{4e00}-\x{9fa5}]/u', $value)) {
                    continue;
                }

                $len = mb_strlen($value, 'UTF-8');
                if ($len > 30) {
                    $violations[] = basename(dirname($file, 3)) . '/' . basename($file) . " {$key}（{$len} 字）：{$value}";
                }
            }
        }

        same([], $violations, "以下文案超出 30 字，请压成「发生了什么 + 后果 + 下一步」：\n  - "
            . implode("\n  - ", $violations));
    });
};
