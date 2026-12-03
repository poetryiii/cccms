<?php

declare(strict_types=1);

return [
    'enable'  => true,

    /*
     * 插件的 debug 开关。
     *
     * 框架读的是 `plugin.{插件}.app.debug`（`Webman\App::config($plugin, 'app.debug')`），
     * 插件这一层缺这个 key 就是 `null` —— 而 `resolveInject()` 的参数声明是 `bool $debug`，
     * 于是**任何带路由参数的接口**（`GET /v1/user/{id}`）都会 500：
     * `resolveInject(): Argument #4 ($debug) must be of type bool, null given`。
     * 本项目在 REST 化之前没有任何 `{id}` 路由，所以这个坑一直没被踩到。
     */
    'debug' => (bool)filter_var(getenv('APP_DEBUG') ?: 'false', FILTER_VALIDATE_BOOLEAN),

    // 框架版本号，与上游仓库的 git tag 对应。后台「自动升级」页用它提示是否落后
    'version' => 'v0.0.1',

    // 国际化：默认语言与可用语言（I18n::locale() 的最终回落值；前端 /config/ui 也下发它）
    'locale'  => 'zh-CN',
    'locales' => ['zh-CN', 'en-US'],
];
