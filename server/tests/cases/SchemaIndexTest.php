<?php

declare(strict_types=1);

use plugin\cccms\support\IndexChecker;

/**
 * 索引命名 / 覆盖门禁（审查 §3.4）回归。
 *
 * 这条检查器的价值全在「真的在扫 schema」：
 *   - 正则写错（表块提取不到 / 索引行没匹配上）→ 永远返回空 → 门禁形同虚设；
 *   - 规则写错（把唯一键也要求改名）→ 一上来就红一片，下一个人只能把检查关掉。
 * 所以两头都要锁：现有 schema 必须通过，构造的违规 schema 必须被抓到。
 *
 * §3.4 的原始诉求是「索引命名不统一」；逐个改名要重建几十张表的索引，
 * 收益远小于风险，这里改成**用门禁固化规则**，存量差异保留。
 */
return static function (): void {
    suite('索引命名与覆盖（§3.4）');

    test('现有 schema 必须全部通过', static function (): void {
        $errors = array_values(array_filter(
            IndexChecker::check(),
            static fn (array $one): bool => $one['level'] === 'error'
        ));

        ok(
            $errors === [],
            '索引门禁报错（新增表 / 新索引照着改）：' . implode('；', array_column($errors, 'msg'))
        );
    });

    test('违规 schema 的错误必须都能报出来', static function (): void {
        $sql = <<<'SQL'
CREATE TABLE IF NOT EXISTS `bad_demo` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(64) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  KEY `name_idx` (`name`),
  KEY `name_idx` (`name`),
  KEY `idx_name_copy` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
SQL;

        $file = sys_get_temp_dir() . '/cccms_index_demo_' . getmypid() . '.sql';
        file_put_contents($file, $sql);
        try {
            $msgs = implode('；', array_column(IndexChecker::check([$file]), 'msg'));
        } finally {
            @unlink($file);
        }

        ok(str_contains($msgs, '应以 idx_ 开头'), '索引名不带约定前缀：必须报错');
        ok(str_contains($msgs, '同名索引'), '同名索引：必须报错');
        ok(str_contains($msgs, '列完全相同'), '列完全相同的冗余索引：必须报错');
    });

    test('主键与唯一键命名合规时不报错', static function (): void {
        $sql = <<<'SQL'
CREATE TABLE IF NOT EXISTS `good_demo` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(64) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_name` (`name`),
  KEY `idx_name` (`name`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
SQL;

        $file = sys_get_temp_dir() . '/cccms_index_demo_ok_' . getmypid() . '.sql';
        file_put_contents($file, $sql);
        try {
            $findings = IndexChecker::check([$file]);
        } finally {
            @unlink($file);
        }

        ok($findings === [], '合规索引不该报错：' . implode('；', array_column($findings, 'msg')));
    });
};
