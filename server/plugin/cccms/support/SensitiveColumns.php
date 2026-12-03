<?php

declare(strict_types=1);

namespace plugin\cccms\support;

/**
 * 敏感列的**机器可校验清单**。
 *
 * ## 为什么需要
 *
 * 「新增敏感列时要记得加 mask / encrypt」原本只写在 `docs/数据库设计.md` 里。
 * 文档靠人记：加了一个 `wechat_openid` 或 `bank_account` 列，忘了登记字段规则，
 * 接口就会原样下发 —— 而且**没有任何测试会失败**，因为它"只是多返回了一个字段"。
 *
 * 这里把清单变成代码，由 `cccms:doctor --only=fields` 强制：
 *   1. schema.sql 里凡是「名字像敏感字段 + 文本类型」的列，必须在本文件登记处理方式；
 *   2. 登记的列必须在 schema.sql 里真实存在（改了列名不回来改这里，会立刻报错）；
 *   3. 处理方式必须在白名单内。
 *
 * ## 为什么按「列名 + 类型」而不是按表
 *
 * 按表维护白名单会在新增表时静默漏掉。按列名匹配的误报（如 `token_valid`）
 * 由「必须是文本类型」这一条挡掉 —— 标志位是 tinyint，不会落进来。
 */
final class SensitiveColumns
{
    /** 允许的处理方式 */
    public const STRATEGIES = [
        // bcrypt 单向散列（永不出参）
        'hash',
        // AES-256-GCM 密文（`Cipher` / `TokenVault`），出参前必须解密或直接不下发
        'cipher',
        // 依赖 sys_data_rule 的字段级 mask 规则（按角色下发掩码值）
        'data_rule:mask',
        // 非个人敏感信息（如第三方授权账号的邮箱），允许明文
        'public',
    ];

    /** 名字里出现这些片段就认为「像敏感字段」 */
    private const NAME_PATTERN = '/(password|passwd|secret|token|credential|phone|mobile|id_card|idcard|email|api_key|private_key)/i';

    /** 只有文本族才可能是凭证 / 个人信息载体（排除 token_valid 这类标志位） */
    private const TEXT_TYPES = ['char', 'varchar', 'text', 'tinytext', 'mediumtext', 'longtext'];

    /**
     * 登记表：`表名.列名` => 处理方式 + 说明。
     *
     * 说明字段是给 Review 用的：只写 `cipher` 不说"谁负责解密"，下一个人照样可能把它下发。
     *
     * @return array<string,array{strategy:string,note:string}>
     */
    public static function registry(): array
    {
        return [
            'sys_user.password'       => ['strategy' => 'hash', 'note' => 'bcrypt；User::$hidden 含该列'],
            'sys_user.totp_secret'    => ['strategy' => 'cipher', 'note' => '第二因子本体：AES-256-GCM，仅在登录校验与绑定流程内解密'],
            'sys_api_key.secret_hash' => ['strategy' => 'hash', 'note' => '只存 sha256(secret)，明文仅创建时返回一次'],
            'sys_user.phone'          => ['strategy' => 'data_rule:mask', 'note' => '可选字段规则，按角色掩码下发'],
            'sys_user.email'          => ['strategy' => 'data_rule:mask', 'note' => '可选字段规则，按角色掩码下发'],
            'sys_dept.phone'          => ['strategy' => 'data_rule:mask', 'note' => '部门联系电话'],
            'sys_dept.email'          => ['strategy' => 'data_rule:mask', 'note' => '部门邮箱'],
        ];
    }

    /**
     * 校验结果（返回非空即有问题，供 doctor 汇总）。
     *
     * @return list<string>
     */
    public static function problems(): array
    {
        $columns = self::columns();
        if ($columns === []) {
            return ['未能从 plugin/*/db/schema.sql 解析出任何列，敏感列校验无法进行'];
        }

        $registry = self::registry();
        $problems = [];

        foreach ($columns as $key => [$type]) {
            if (!self::matches($key, $type)) {
                continue;
            }
            if (!isset($registry[$key])) {
                $problems[] = "{$key}（{$type}）看起来是敏感列，但未在 SensitiveColumns 登记处理方式"
                    . '（hash / cipher / data_rule:mask / public）';
            }
        }

        foreach ($registry as $key => $item) {
            if (!isset($columns[$key])) {
                $problems[] = "SensitiveColumns 登记了 {$key}，但 schema.sql 里没有这一列（改名后忘记同步？）";
                continue;
            }
            if (!in_array($item['strategy'], self::STRATEGIES, true)) {
                $problems[] = "{$key} 的处理方式 '{$item['strategy']}' 不在白名单内（"
                    . implode(' / ', self::STRATEGIES) . '）';
            }
            if (trim($item['note']) === '') {
                $problems[] = "{$key} 缺少处理说明（note），下一个人无法判断谁负责解密 / 掩码";
            }
        }

        return $problems;
    }

    /**
     * `表名.列名` => [类型]
     *
     * @return array<string,array{0:string}>
     */
    private static function columns(): array
    {
        $columns = [];

        foreach (glob(base_path() . '/plugin/*/db/schema.sql') ?: [] as $file) {
            $table = '';
            foreach ((array)file($file, FILE_IGNORE_NEW_LINES) as $line) {
                if (preg_match('/CREATE TABLE(?: IF NOT EXISTS)? `(\w+)`/', (string)$line, $m) === 1) {
                    $table = $m[1];
                    continue;
                }
                if ($table === '') {
                    continue;
                }
                // 表定义结束（`) ENGINE=...`）
                if (preg_match('/^\)\s*ENGINE/', (string)$line) === 1) {
                    $table = '';
                    continue;
                }
                if (preg_match('/^\s*`(\w+)`\s+([a-zA-Z]+)/', (string)$line, $m) === 1) {
                    $columns[$table . '.' . $m[1]] = [strtolower($m[2])];
                }
            }
        }

        return $columns;
    }

    /** 列名像敏感字段、且类型是文本族 */
    private static function matches(string $key, string $type): bool
    {
        $column = substr($key, (int)strrpos($key, '.') + 1);

        return in_array($type, self::TEXT_TYPES, true)
            && preg_match(self::NAME_PATTERN, $column) === 1;
    }
}
