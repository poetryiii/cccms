<?php

declare(strict_types=1);

/**
 * 上游代码同步配置（后台「系统设置 → 自动升级」页面使用）。
 *
 * CCCMS 是「框架 + 插件」结构：业务在独立插件里演进，框架本身也会持续更新。
 * 本配置决定从哪些仓库同步、同步哪些范围，以及本地状态与备份放在哪里。
 *
 * 核心思路：不覆盖「本地改过」的文件。判定依据是三份哈希比对
 * （基线 / 本地 / 上游），详见 plugin/cccms/support/Upgrader.php 类注释。
 */
/*
 * 总开关：**默认关闭**，需要时显式打开（`CCCMS_UPGRADE_ENABLE=true`）。
 *
 * 为什么默认关：这个能力会用上游仓库的文件覆盖本地源码，属供应链风险。
 * 它不是"看不到就不用管"的开关，而是"要用就必须在环境里写一行"的显式授权。
 *
 * 第二道边界是目录自检 + `APP_ENV=production` 否决：frontend/package.json、frontend/src、
 * .git 三项齐全才允许执行 —— 线上是「已构建」形态（前端产物在 public 下、无前端源码、
 * 无版本库），会被自动拦住。判定入口统一为 `Environment::blockedBy('upgrade')`，
 * 与代码生成器等危险功能共用同一口径。
 */
$raw       = getenv('CCCMS_UPGRADE_ENABLE');
$upgradeOn = ($raw === false || trim((string)$raw) === '')
    ? false
    : (bool)filter_var($raw, FILTER_VALIDATE_BOOL);

return [
    'enable' => $upgradeOn,

    // 同步源：可配多个镜像，命令用 --source、页面用下拉切换。
    // 基线记录的是「内容哈希」，与源无关，因此换源不需要重建基线。
    'remotes' => [
        'gitee'  => [
            'label' => 'Gitee（国内镜像）',
            'url'   => getenv('CCCMS_UPGRADE_URL_GITEE') ?: 'https://gitee.com/poetryiii/cccms.git',
        ],
        'github' => [
            'label' => 'GitHub（国外）',
            'url'   => getenv('CCCMS_UPGRADE_URL_GITHUB') ?: 'https://github.com/poetryiii/cccms.git',
        ],
    ],

    // 默认同步源（上面 remotes 的 key），页面上可随时切换；配置无效时退化为第一个可用源。
    // 公开仓库可匿名拉取，默认取国内镜像（gitee），一般不需要单独配置。
    'default_source' => getenv('CCCMS_UPGRADE_SOURCE') ?: 'gitee',

    // 跟踪目标：分支名 / tag / commit。页面与命令都可以临时指定其它版本
    'track' => getenv('CCCMS_UPGRADE_TRACK') ?: 'main',

    // 基线版本：首次初始化时记录「当前代码基于上游哪个发布」，取 `git describe --tags`。
    // 用标签当唯一事实来源：写死的版本号每发一次版都要人工同步，漏改就会拿错基线
    // （上游的新文件被当成"本地改过"而跳过覆盖）。环境变量可显式覆盖，
    // 无 .git 的已构建形态回落到 `Version::FALLBACK`（见 support/Version.php）。
    'base' => \plugin\cccms\support\Version::base(),

    // 同步范围：留空 = 同步全仓库（推荐）；填写后只同步这些路径前缀
    'include' => [],

    // 永不覆盖 / 删除的路径（相对项目根）。上游清单里命中这些前缀的文件一律忽略。
    // 这里只能**追加**：`Upgrader::SAFETY_EXCLUDE`（密钥 / 依赖 / 运行时 / 构建产物）
    // 与「任何一个 `.env*` 文件」无条件排除，删掉下面的条目也不会放开它们。
    'exclude' => [
        '.git',
        '.github',
        'server/.env',
        'server/vendor',
        'server/runtime',
        'server/tests/tmp',
        'frontend/.env',
        'frontend/.env.local',
        'frontend/.env.production',
        'frontend/node_modules',
        'frontend/dist',
    ],

    // 运行时目录（相对 server 根）：上游仓库缓存（按源分目录）/ 基线状态 / 覆盖前备份
    'cache_dir'  => 'runtime/cccms-upgrade/repo',
    'state_file' => 'runtime/cccms-upgrade/state.json',
    'backup_dir' => 'runtime/cccms-upgrade/backups',

    // git 可执行文件（不在 PATH 里时可写绝对路径）
    'git' => getenv('CCCMS_UPGRADE_GIT') ?: 'git',
];
