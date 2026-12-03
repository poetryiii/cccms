<?php

declare(strict_types=1);

namespace plugin\cccms\support;

/**
 * SQL 文本切分（schema.sql / seed.sql / migrations 共用）。
 *
 * ## 为什么不能 `explode(';')`
 *
 * 分号在引号里是**普通字符**：`COMMENT '变更前(节点为空; 档位为旧值)'` 是完全合法的
 * 列注释，按裸分号切开后会把一条 CREATE TABLE 拆成两半，MySQL 报的是
 * 1064 语法错误，位置指向注释里的中文（`near ''变更前(节点为空'`）——
 * 报错信息与真实原因（切分器不认引号）完全对不上，线上排查时极易误判成「字符集问题」。
 *
 * 所以这里按字节扫描并跟踪状态：引号（`'` / `"` / `` ` ``，含 `''`、`""`、`` `` ``、
 * `\'` 转义）内不切分；注释（`--` / `#` / 块注释）整段丢弃，只留换行作为空白，
 * 避免把前后两个 token 粘在一起。
 *
 * ## 边界
 *
 * - 不处理 `DELIMITER`、`CREATE PROCEDURE/TRIGGER ... BEGIN ... END`：本项目 SQL 文件
 *   不含存储过程，需要时再扩展（届时必须先认 DELIMITER，否则按分号切必错）。
 * - 不处理 MySQL 的可执行注释（`/*!` 开头那种，内容会被丢弃）：本项目的 SQL 不使用它。
 * - 只按 `\r\n|\n|\r` 认行尾，不用 PCRE 的 `\R`（0x85 是常用汉字的尾字节，
 *   见 `Migrator` 里同类注释）。
 */
final class SqlStatements
{
    /**
     * 把一段 SQL 文本切成语句（已 trim，去空片段；注释已剔除）。
     *
     * 返回的是**裸语句**，不校验首关键字 —— 那是调用方的事
     * （`SqlFileRunner` / `Migrator` 的白名单口径不同，见各自的 `ALLOWED`）。
     *
     * @return string[]
     */
    public static function split(string $sql): array
    {
        $chunks = [];
        $buffer = '';
        $len    = strlen($sql);
        $i      = 0;

        while ($i < $len) {
            $ch = $sql[$i];

            // 行注释：丢到行尾，换行本身留在原地当空白
            if ($ch === '#' || ($ch === '-' && ($sql[$i + 1] ?? '') === '-' && self::isDashComment($sql, $i))) {
                while ($i < $len && $sql[$i] !== "\n" && $sql[$i] !== "\r") {
                    $i++;
                }
                continue;
            }

            // 块注释：整段丢弃，用一个空格顶替（`a/*x*/b` 不能粘连成 `ab`）
            if ($ch === '/' && ($sql[$i + 1] ?? '') === '*') {
                $end = strpos($sql, '*/', $i + 2);
                if ($end === false) {
                    $i = $len;
                    break;
                }
                $i = $end + 2;
                $buffer .= ' ';
                continue;
            }

            // 引号内的一切原样保留：分号、`--`、`#` 在字符串里都不是语法符号
            if ($ch === "'" || $ch === '"' || $ch === '`') {
                $start = $i++;
                while ($i < $len) {
                    if ($sql[$i] === '\\' && $ch !== '`') {
                        $i += 2;      // \' / \" 转义（NO_BACKSLASH_ESCAPES 关闭时的默认行为）
                        continue;
                    }
                    if ($sql[$i] === $ch) {
                        if (($sql[$i + 1] ?? '') === $ch) {
                            $i += 2;  // '' / "" / `` 双写转义
                            continue;
                        }
                        $i++;
                        break;
                    }
                    $i++;
                }
                $buffer .= substr($sql, $start, min($i, $len) - $start);
                continue;
            }

            if ($ch === ';') {
                $chunks[] = $buffer;
                $buffer   = '';
                $i++;
                continue;
            }

            $buffer .= $ch;
            $i++;
        }

        $chunks[] = $buffer;

        $out = [];
        foreach ($chunks as $chunk) {
            $chunk = trim($chunk);
            if ($chunk !== '') {
                $out[] = $chunk;
            }
        }

        return $out;
    }

    /**
     * 这个 `--` 是不是注释开头。
     *
     * MySQL 只认「`--` 后跟空白/控制字符」，`a--b` 里的 `--` 是运算符；但 SQL 文件里
     * 也常写紧凑的 `--说明`（`^[ \t]*--` 的老实现是按整行注释剥掉的），行首这种情况
     * 仍按注释处理，避免升级后出现「注释内容被当成语句」的新问题。
     */
    private static function isDashComment(string $sql, int $i): bool
    {
        $next = $sql[$i + 2] ?? '';
        if ($next === '' || $next === ' ' || $next === "\t" || $next === "\n" || $next === "\r") {
            return true;
        }

        return self::atLineStart($sql, $i);
    }

    /** 该位置之前（到行首）是否只有空白 */
    private static function atLineStart(string $sql, int $i): bool
    {
        for ($j = $i - 1; $j >= 0; $j--) {
            $c = $sql[$j];
            if ($c === "\n" || $c === "\r") {
                return true;
            }
            if ($c !== ' ' && $c !== "\t") {
                return false;
            }
        }

        return true;
    }
}
