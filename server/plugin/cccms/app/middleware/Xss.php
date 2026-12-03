<?php

declare(strict_types=1);

namespace plugin\cccms\app\middleware;

use support\Log;
use Webman\Http\Request;
use Webman\Http\Response;
use Webman\MiddlewareInterface;

/**
 * 入参危险片段的**检测**（不修改数据）。
 *
 * 说明：主防线是前端渲染（Vue 默认转义）+ JSON 输出；这一层只做观测，
 * 命中时写一条 warning（路径 + 字段名），用于发现扫描器载荷与脏数据来源。
 *
 * 为什么不改写：改写属于"静默篡改数据" —— Markdown 里的 `<style>` 示例、
 * 代码片段里的 `javascript:` 会被一起吞掉，而用户完全无感，事后也无法追查。
 * 存储与输出环节保持"原样存、按需转义"：
 *   - Vue 模板默认转义，唯一的 `v-html` 处强制过 DOMPurify 白名单（`utils/richText.ts`），
 *     并由 ESLint `vue/no-v-html: error` 守住新增用法；
 *   - 服务端渲染 HTML 的地方一律 `htmlspecialchars`（如 OAuth 回调页）；
 *   - CSV 走 `Csv::safe()` 挡公式注入。
 *
 * 因此：**删掉这一层不会产生新的 XSS** —— 它的价值是"看得见"，不是"拦得住"。
 */
class Xss implements MiddlewareInterface
{
    /**
     * 不做清洗的字段（密码、富文本、结构化参数）。
     *
     * ⚠️ 这里的键名一律写成**归一化形式**（小写、无下划线），比较前也会把入参键名同样归一化，
     * 这样 `newPassword` 与 `new_password` 都能命中。早先按 `strtolower` 精确比较，
     * 驼峰键（前端提交口令、富文本时很常见）全部落空 —— 口令被当普通文本清洗，
     * 等于用户改了密码却登不上。
     */
    private const EXCEPT = [
        'password', 'oldpassword', 'newpassword', 'passwordconfirm',
        'content', 'richtext', 'html',
        // 结构化 / 机器参数：清洗只会引入歧义，且它们不参与任何回显
        'page', 'limit', 'sort', 'order', 'sortby', 'direction', 'timezone',
    ];

    private const DANGEROUS_TAGS = 'script|iframe|object|embed|applet|meta|link|style|base|form';

    public function process(Request $request, callable $handler): Response
    {
        // 只检测、不改写：改写入参属于"静默篡改数据"，会把合法内容（Markdown 里的
        // `<style>` 示例、代码片段里的 `javascript:`）一起吞掉，且用户完全无感。
        // 真正的防线在输出侧（Vue 转义 + DOMPurify 白名单 + Csv::safe），见类注释。
        $hits = [];

        foreach ([['post', $request->post()], ['get', $request->get()]] as [$where, $data]) {
            if (is_array($data) && $data !== []) {
                $this->inspect($data, '', $hits, $where);
            }
        }

        if ($hits !== []) {
            // 一次请求一条告警：用于观察扫描器载荷与真实的脏数据来源
            Log::warning('[xss] 入参命中危险片段（已保留原文）：' . $request->path() . ' ' . implode(',', $hits));
        }

        return $handler($request);
    }

    /**
     * 递归检查（不改写）：命中危险片段就把字段路径记下来。
     *
     * 豁免字段（口令、富文本）不参与检查：它们本来就允许包含标签与协议字样。
     *
     * @param array<string,mixed> $data
     * @param string[]            $hits
     */
    private function inspect(array $data, string $prefix, array &$hits, string $where): void
    {
        foreach ($data as $key => $value) {
            $path = $prefix === '' ? (string)$key : $prefix . '.' . $key;

            if (is_array($value)) {
                $this->inspect($value, $path, $hits, $where);
                continue;
            }
            if (!is_string($value) || $value === '' || self::except((string)$key)) {
                continue;
            }
            if ($this->sanitize($value) !== $value) {
                $hits[] = $where . ':' . $path;
            }
        }
    }

    /** 键名归一化后再比对：`newPassword` / `new_password` / `New_Password` 都算豁免 */
    private static function except(string $key): bool
    {
        return in_array(str_replace('_', '', strtolower($key)), self::EXCEPT, true);
    }

    private function sanitize(string $value): string
    {
        if ($value === '') {
            return '';
        }
        $tags = self::DANGEROUS_TAGS;

        // 成对标签整体移除
        $value = (string)preg_replace("#<\s*($tags)[^>]*>.*?<\s*/\s*\\1\s*>#is", '', $value);
        // 自闭合 / 未闭合标签
        $value = (string)preg_replace("#<\s*/?\s*($tags)[^>]*>#is", '', $value);
        // on* 事件属性
        $value = (string)preg_replace("#\son[a-z]+\s*=\s*(\"[^\"]*\"|'[^']*'|[^\s>]+)#is", '', $value);
        // javascript: / vbscript: 协议
        $value = (string)preg_replace('#(javascript|vbscript)\s*:#is', '', $value);

        return $value;
    }
}
