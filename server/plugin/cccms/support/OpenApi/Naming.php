<?php

declare(strict_types=1);

namespace plugin\cccms\support\OpenApi;

use Throwable;
use plugin\cccms\support\I18n;
use plugin\cccms\support\Slug;

/**
 * 接口文档的命名口径：插件归属、分组 key、标题、operationId，以及「是否受权限注解约束」。
 *
 * 这些规则的共同点是**与权限菜单同源** —— 标题取 `menu.{slug}`、分组取按钮归属的菜单，
 * 所以判定标准必须与 `PermScanner` / `MenuLogic` 保持一致；散落在 `OpenApi` 里时
 * 没人会注意到两处口径已经开始分叉。
 */
final class Naming
{
    /**
     * 插件显示名缓存：`语言` => `插件名` => 标题。
     *
     * 解析要 include 配置文件，别每个分组都来一次；**但必须按语言分开缓存** ——
     * webman worker 常驻，`I18n::locale()` 是按请求现算的，只按插件名缓存会把
     * 第一个请求的语言固化成整个进程的语言。
     *
     * @var array<string, array<string, string>>
     */
    private static array $pluginTitles = [];

    /**
     * 该控制器是否属于「受权限注解约束」的插件。
     *
     * 判定标准与 `PermScanner::pluginScanners()` 完全一致：插件根目录下有 `db/menu.php`
     * 才算 CCCMS 业务插件。两处口径必须同步，否则会出现「perm-scan 通过、openapi-check 失败」。
     */
    public static function guarded(string $controller): bool
    {
        $parts = explode('\\', $controller);
        if (($parts[0] ?? '') !== 'plugin' || !isset($parts[1])) {
            return false;
        }

        return is_file(base_path() . '/plugin/' . $parts[1] . '/db/menu.php');
    }

    /** 控制器属于哪个插件（`plugin\cccms\app\controller\UserController` → `cccms`） */
    public static function plugin(string $controller): string
    {
        $parts = explode('\\', $controller);
        if (($parts[0] ?? '') === 'plugin' && isset($parts[1]) && $parts[1] !== '') {
            return $parts[1];
        }

        return 'app';
    }

    /**
     * 插件在文档里显示的名字（三层树的第一层）。
     *
     * 取不到「人话」就退回插件目录名，绝不空着。来源依次为：
     * ① `apidoc.plugin_{插件}` —— **任何一个插件**的语言包都可以声明（`I18n` 会汇总
     *    所有 `plugin/{插件}/lang/{locale}/apidoc.php`，cccms 的内置名只是其中一份），
     *    新插件自建 `lang/{locale}/apidoc.php` 即可中英文各一份，不用改 cccms；
     * ② `plugin/{插件}/config/app.php` 的 `title`（单语言兜底，脚手架生成的插件可声明）；
     * ③ `plugin/{插件}/db/menu.php` 第一个一级菜单标题（业务插件通常就是业务名，如「商城」）。
     */
    public static function pluginTitle(string $plugin): string
    {
        return self::$pluginTitles[I18n::locale()][$plugin] ??= self::resolvePluginTitle($plugin);
    }

    /**
     * 分组 key（左侧树的第二层，同时是 spec 的 tag）。
     *
     * ① 注解声明了 `group` 就用它 —— 这是**按钮归属菜单**，与 `PermScanner::resolveParent()`
     *    同口径：`cccms:job:*` 挂在「定时任务」下、`cccms:recycle:*` 挂在「系统设置」下，
     *    文档若按 slug 前缀另起 `cccms:job` / `cccms:recycle` 分组，这两个 key 在语言包里
     *    根本没有对应菜单（菜单只有 `cccms:crontab` / `cccms:setting`），标题只能退回 key 原文，
     *    界面里就露出 `cccms:job`。
     * ② 没声明 group 时取权限 slug 前两段（`cccms:user:index` → `cccms:user`）。
     * ③ 公开接口（无 slug）按控制器归组，后续再并入同控制器下的业务分组（见 `OpenApi::operations()`）。
     */
    public static function groupKey(string $controller, ?string $slug, ?string $group = null): string
    {
        if ($group !== null && $group !== '') {
            return $group;
        }

        if ($slug !== null) {
            return Slug::groupOf($slug);
        }

        return 'common:' . self::shortName($controller);
    }

    /**
     * 接口标题（详情页 h3、树节点搜索词、spec 的 operation.summary）。
     *
     * 注解里的 `title` 是**中文原文**（写库与操作日志的兜底值），直接下发会让英文界面里
     * 全是「作业队列列表」「删除作业」这类中文。口径与 `MenuLogic::localizeTitles()` 一致：
     * 有权限节点的走 `menu.{slug}` 命中语言包才覆盖，管理员自建 / 未登记节点原样返回。
     */
    public static function summary(?string $slug, ?string $title, string $action): string
    {
        if ($slug !== null) {
            $key = 'menu.' . $slug;
            if (I18n::has($key)) {
                return I18n::t($key);
            }
        }

        return $title ?: $action;
    }

    /**
     * 分组标题：业务分组（`{插件}:{模块}`）走 **该插件自己的** `menu.{slug}`
     * （`plugin/{插件}/lang/{locale}/menu.php`，key 就是菜单 slug）；公开接口的
     * `common:{控制器}` 分组先找同名菜单，再找 `apidoc.group_{控制器小写}`。都取不到才退回 key / 控制器名。
     */
    public static function groupTitle(string $group, ?string $fallback = null): string
    {
        if (!str_starts_with($group, 'common:')) {
            return I18n::has('menu.' . $group) ? I18n::t('menu.' . $group) : ($fallback ?? $group);
        }

        // 纯公开接口（Auth / Home / Observability 这类控制器没有权限节点）没有菜单可挂，
        // 标题放本模块语言包，避免中文界面里冒出英文控制器名。
        // 先按 `cccms:{控制器}` 找菜单标题（Dashboard 这类接口本身就是菜单），再退回本模块语言包。
        $short    = substr($group, 7);
        $menuSlug = 'cccms:' . strtolower($short);
        if (I18n::has('menu.' . $menuSlug)) {
            return I18n::t('menu.' . $menuSlug);
        }

        $key = 'apidoc.group_' . strtolower($short);

        return I18n::has($key) ? I18n::t($key) : $short;
    }

    /** 控制器短名（去掉命名空间与 `Controller` 后缀：`UserController` → `User`） */
    public static function shortName(string $controller): string
    {
        $name = substr($controller, (int)strrpos($controller, '\\') + 1);

        return preg_replace('/Controller$/', '', $name) ?: $name;
    }

    /**
     * spec 的 operationId：`get:cccms:user:index`。
     *
     * 有权限节点就用 slug（跨插件唯一），没有则退回「控制器.方法」，避免公开接口互相覆盖。
     *
     * @param array<string,mixed> $item
     */
    public static function operationId(array $item): string
    {
        $slug = $item['slug'] ?: self::shortName((string)$item['controller']) . '.' . $item['action'];

        return strtolower((string)$item['method']) . ':' . $slug;
    }

    /** @see pluginTitle() */
    private static function resolvePluginTitle(string $plugin): string
    {
        $key = 'apidoc.plugin_' . $plugin;
        if (I18n::has($key)) {
            return I18n::t($key);
        }

        $dir = base_path() . '/plugin/' . $plugin;

        $appConfig = $dir . '/config/app.php';
        if (is_file($appConfig)) {
            try {
                $config = (array)include $appConfig;
                if (isset($config['title']) && is_string($config['title']) && $config['title'] !== '') {
                    return $config['title'];
                }
            } catch (Throwable) {
                // 配置里写了会抛异常的逻辑：忽略，继续往下找
            }
        }

        $menuFile = $dir . '/db/menu.php';
        if (is_file($menuFile)) {
            try {
                foreach ((array)include $menuFile as $node) {
                    $title = is_array($node) ? ($node['title'] ?? '') : '';
                    if (is_string($title) && $title !== '' && empty($node['remove'])) {
                        return $title;
                    }
                }
            } catch (Throwable) {
                // 同上：菜单声明异常不应让文档页挂掉
            }
        }

        return $plugin;
    }
}
