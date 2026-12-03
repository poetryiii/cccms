<?php

declare(strict_types=1);

/**
 * 代码生成器配置。
 *
 * 代码生成会**直接写入项目文件**（Model / Logic / Controller / 路由 / 前端页面），
 * 与「在线升级」同级风险：一旦在生产被调用，等于给了服务端任意文件写入能力。
 * 因此与 `config/upgrade.php` 共用同一道环境闸：
 *
 *   1. 目录自检（`Environment::isDevLayout()`）：仓库根必须**同时**存在
 *      frontend/package.json、frontend/src、.git，说明是完整源码仓库；线上「已构建」
 *      形态（只有 public 下的产物）会被自动拦住。`APP_ENV=production` 可再一票否决。
 *   2. **本开关不需要配置**：默认自动 —— 过了环境闸即可用。要临时禁用再显式写 false。
 *
 * 判定入口统一为 `Environment::blockedBy('generator')`。
 * 新增危险功能时请在 `Environment::DANGEROUS` 登记，未登记的功能名会被直接拒绝。
 */

/*
 * 开关三态（`Environment::featureEnabled()` 按 null 区分「未配置」）：
 *   - 未配置 / 空串 → null = 自动：本地开发布局下启用，线上仍被环境闸拦住；
 *   - true / false   → 显式开关，用于临时禁用或排查「为什么打不开」。
 *
 * 为什么不再要求「必须显式开启」：这个开关对线上毫无意义（环境闸先拦住），
 * 对本地却是一次多余的配置动作 —— 每台开发机 clone 完都要记得加一行，忘了就 403，
 * 报错还看不出是「没开开关」还是「环境不对」。
 */
$raw         = getenv('CCCMS_GENERATOR_ENABLE');
$generatorOn = ($raw === false || trim((string)$raw) === '')
    ? null
    : (bool)filter_var($raw, FILTER_VALIDATE_BOOL);

return [
    'enable' => $generatorOn,
];
