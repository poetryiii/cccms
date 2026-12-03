<?php

declare(strict_types=1);

namespace plugin\cccms\command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * 生成「跑起来就能过 cccms:doctor」的最小插件骨架。
 *
 * ## 为什么需要
 *
 * 代码生成器（`app/logic/GeneratorLogic`）产出的是「表 → 六件套」，前提是**插件已经存在**；
 * 而新建一个插件要手抄的样板（app/route/middleware/menu/lang/baseline）恰恰是
 * 最容易抄漏的部分：漏 `db/menu.php` 这个插件就不进权限体系（所有接口 fail-closed
 * 或者干脆没有权限节点），漏 `middleware.php` 就没有登录与权限校验 —— 而且都不会报错，
 * 只会在上线后表现为「这个插件的接口谁都能调」。
 *
 * 这里把骨架固化成命令：产物**默认就带**正确的中间件链、菜单声明、权限注解、
 * 写入白名单与静态分析 baseline，新人不需要理解全部约定也能起一个不违规的插件。
 *
 * ## 生成什么
 *
 * ```
 * plugin/{name}/
 *   config/app.php            插件开关 + 显示名
 *   config/route.php          显式路由（禁用默认路由），管理端挂 /v1
 *   config/middleware.php     与内置插件一致的中间件链
 *   db/menu.php               目录 + 菜单声明（按钮由 perm-scan 自动生成）
 *   lang/{zh-CN,en-US}/menu.php   菜单标题
 *   lang/{zh-CN,en-US}/apidoc.php 接口文档里的插件名
 *   app/controller/ItemController.php  #[Permission] + #[Restrict(fields:...)]
 * tests/cases/{Name}PluginTest.php     结构自检（菜单 slug / 注解齐备）
 * phpstan-{name}.neon       空 baseline（新插件必须零新增问题）
 * frontend/src/pages/{name}/item/index.vue  最小列表页（可点进去、不报错）
 * frontend/src/api/{name}.ts                与页面配套的 api 封装
 * ```
 *
 * 生成后仍需两步（命令会打印）：
 *   1. `php webman cccms:refresh --scope=menu` 把菜单同步进库；
 *   2. 在 `phpstan.neon` 的 paths / includes 里登记新插件（保持静态分析覆盖）。
 */
#[AsCommand('cccms:make-plugin', '生成最小插件骨架（含中间件、菜单、语言包、权限注解、测试与 phpstan baseline）')]
class MakePluginCommand extends Command
{
    /** 插件名：小写字母开头，只允许小写字母 / 数字 / 下划线（与目录名、命名空间一致） */
    private const NAME_PATTERN = '/^[a-z][a-z0-9_]{1,31}$/';

    protected function configure(): void
    {
        $this
            ->addArgument('name', InputArgument::REQUIRED, '插件名（小写，如 shop）')
            ->addOption('title', null, InputOption::VALUE_REQUIRED, '插件显示名（默认取插件名首字母大写）')
            ->addOption('force', null, InputOption::VALUE_NONE, '目标目录已存在时覆盖同名文件');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $name = strtolower(trim((string)$input->getArgument('name')));
        if (preg_match(self::NAME_PATTERN, $name) !== 1) {
            $output->writeln('<error>插件名非法：需小写字母开头，仅含小写字母 / 数字 / 下划线，长度 2~32</error>');

            return Command::FAILURE;
        }

        $title = trim((string)($input->getOption('title') ?? '')) ?: ucfirst($name);
        $force = (bool)$input->getOption('force');

        $pluginDir = base_path() . '/plugin/' . $name;
        $frontendDir = dirname(base_path()) . '/frontend/src';
        if (is_dir($pluginDir) && !$force && $this->hasContent($pluginDir)) {
            $output->writeln('<error>plugin/' . $name . ' 已存在（加 --force 覆盖同名文件）</error>');

            return Command::FAILURE;
        }

        $files = $this->templates($name, $title);

        // 前端目录不存在时（纯后端仓库）跳过前端产物，而不是只生成一半
        if (!is_dir($frontendDir)) {
            $files = array_filter($files, static fn (string $path): bool => !str_starts_with($path, 'frontend/'));
        }

        $written = [];
        foreach ($files as $relative => $content) {
            $target = $this->resolve($relative);
            if (is_file($target) && !$force) {
                $output->writeln('<comment>跳过（已存在）：' . $relative . '</comment>');
                continue;
            }
            if (!is_dir(dirname($target)) && !mkdir(dirname($target), 0o755, true) && !is_dir(dirname($target))) {
                $output->writeln('<error>无法创建目录：' . dirname($relative) . '</error>');

                return Command::FAILURE;
            }
            if (file_put_contents($target, $content) === false) {
                $output->writeln('<error>写入失败：' . $relative . '</error>');

                return Command::FAILURE;
            }
            $written[] = $relative;
        }

        foreach ($written as $path) {
            $output->writeln('  <info>+</info> ' . $path);
        }

        $output->writeln('');
        $output->writeln('下一步：');
        $output->writeln('  1. php webman cccms:refresh --scope=menu     # 菜单同步进库并生成按钮节点');
        $output->writeln('  2. 在 server/phpstan.neon 的 paths 加入 plugin/' . $name
            . '，includes 加入 phpstan-' . $name . '.neon');
        $output->writeln('  3. php webman cccms:doctor                   # 应当全绿');

        return Command::SUCCESS;
    }

    /**
     * 相对路径 → 绝对路径。
     *
     * 后端产物（plugin/ tests/ phpstan-*.neon）相对 `server/`；前端产物相对仓库根的
     * `frontend/`（`server/../frontend`）。两种根混在一起会让 `plugin/...` 被解析到
     * 仓库根的 `plugin/` 上 —— 目录不存在时不会报错，只会安静地少生成一层。
     */
    private function resolve(string $relative): string
    {
        if (str_starts_with($relative, 'frontend/')) {
            return dirname(base_path()) . '/' . $relative;
        }

        return base_path() . '/' . $relative;
    }

    /** 目录里是否有产物（空目录视为可写） */
    private function hasContent(string $dir): bool
    {
        foreach (new \DirectoryIterator($dir) as $item) {
            if (!$item->isDot()) {
                return true;
            }
        }

        return false;
    }

    /**
     * 全部模板：相对路径 => 内容。
     *
     * @return array<string,string>
     */
    private function templates(string $name, string $title): array
    {
        $module = 'item';
        $Module = 'Item';
        $files = [];

        $files['plugin/' . $name . '/config/app.php'] = <<<PHP
<?php

declare(strict_types=1);

/*
 * {$title}插件开关。
 *
 * enable=false 时 webman 不加载本插件：路由不注册、中间件与定时器都不生效。
 * 显示名同时用于接口文档的第一层（插件树）与菜单兜底标题。
 *
 * `debug` 必须给默认值：框架按 `plugin.{插件}.app.debug` 取开关，缺 key 就是 null，
 * 而 `resolveInject()` 的参数声明是 `bool` —— 任何带路由参数（`/item/{id}`）的接口
 * 都会 500。生成器把正确写法做成默认产物，才不会在第一次写 REST 接口时踩到。
 */
return [
    'enable' => true,
    'title'  => '{$title}',
    'debug'  => (bool)filter_var(getenv('APP_DEBUG') ?: 'false', FILTER_VALIDATE_BOOLEAN),
];

PHP;

        $files['plugin/' . $name . '/config/route.php'] = <<<PHP
<?php

declare(strict_types=1);

use plugin\\{$name}\\app\\controller\\{$Module}Controller;
use Webman\\Route;

// 禁用默认路由（/controller/action 自动路由），只允许本文件显式登记的路径
Route::disableDefaultRoute();

// 管理端接口统一挂 /v1（与内置插件同前缀，前端代理与网关规则都不用特例）
Route::group('/v1', static function (): void {

    // 插件状态：登录即可读，用来验证「插件已加载、中间件链已生效」
    Route::get('/{$name}/status', [{$Module}Controller::class, 'status']);

    // 业务示例：列表 + 写入。真实业务把 save 换成自己的动作，路径遵循
    // 「资源型复数 + 动作型加 /actions/」的约定（见 server/README.md 的「接口约定」）
    Route::get('/{$name}/{$module}', [{$Module}Controller::class, 'index']);
    Route::post('/{$name}/{$module}', [{$Module}Controller::class, 'save']);

});

PHP;

        $files['plugin/' . $name . '/config/middleware.php'] = <<<PHP
<?php

declare(strict_types=1);

use plugin\\cccms\\app\\middleware\\CheckAuth;
use plugin\\cccms\\app\\middleware\\CheckLogin;
use plugin\\cccms\\app\\middleware\\Cors;
use plugin\\cccms\\app\\middleware\\Idempotency;
use plugin\\cccms\\app\\middleware\\Maintenance;
use plugin\\cccms\\app\\middleware\\OperationLog;
use plugin\\cccms\\app\\middleware\\RateLimit;
use plugin\\cccms\\app\\middleware\\ResponseEncode;
use plugin\\cccms\\app\\middleware\\Xss;

/*
 * 中间件链（顺序不能随意调换，理由见 plugin/cccms/config/middleware.php）：
 *   Cors 落 trace/action/session 三个 ID → Xss 清洗入参 → CheckLogin 验登录
 *   → RateLimit 限流 → Maintenance 维护公告 → CheckAuth 权限点校验
 *   → Idempotency 写请求幂等 → ResponseEncode 统一信封 → OperationLog 审计落库。
 *
 * 少了 CheckAuth，本插件的接口就变成「登录即可调」；少了 OperationLog，写操作不留痕。
 */
return [
    '' => [
        Cors::class,
        Xss::class,
        CheckLogin::class,
        RateLimit::class,
        Maintenance::class,
        CheckAuth::class,
        Idempotency::class,
        ResponseEncode::class,
        OperationLog::class,
    ],
];

PHP;

        $files['plugin/' . $name . '/db/menu.php'] = <<<PHP
<?php

declare(strict_types=1);

/**
 * 菜单 / 目录声明（type=1 目录、type=2 菜单）。
 * 按钮（type=3）由控制器 #[Permission] 注解经 cccms:refresh --scope=perm 自动生成。
 *
 * 命名约定：{插件}:{模块}:{动作}
 *   目录 slug = {$name}
 *   菜单 slug = {$name}:{$module}
 *   按钮 slug = {$name}:{$module}:index / :save
 *   前端页面  = pages/{$name}/{$module}/index.vue
 *
 * 同步：php webman cccms:refresh --scope=menu
 */
return [
    [
        'slug'      => '{$name}',
        'title'     => '{$title}',
        'type'      => 1,
        'icon'      => 'icon-apps',
        'path'      => '/{$name}',
        'component' => '',
        'sort'      => 90,
        'children'  => [
            [
                'slug'      => '{$name}:{$module}',
                'title'     => '{$title}列表',
                'type'      => 2,
                'path'      => '/{$name}/{$module}',
                'component' => '{$name}/{$module}/index',
                'icon'      => 'icon-list',
                'sort'      => 1,
            ],
        ],
    ],
];

PHP;

        foreach (['zh-CN' => [$title, $title . '列表'], 'en-US' => [$title, $title . ' list']] as $locale => [$catalog, $menu]) {
            $files['plugin/' . $name . '/lang/' . $locale . '/menu.php'] = <<<PHP
<?php

declare(strict_types=1);

/*
 * 菜单标题（key = 菜单 / 按钮的 slug）。
 * 后端 `MenuLogic::localizeTitles()` 按本文件覆盖库里的中文标题，
 * 因此**中英文两份 key 必须完全一致**（`cccms:i18n-check` 会校验）。
 */
return [
    '{$name}' => '{$catalog}',
    '{$name}:{$module}' => '{$menu}',
    '{$name}:{$module}:index' => '{$menu}',
    '{$name}:{$module}:save' => '{$menu} - 保存',
];

PHP;

            $desc = $locale === 'zh-CN' ? $title : $title . ' plugin';
            $files['plugin/' . $name . '/lang/' . $locale . '/apidoc.php'] = <<<PHP
<?php

declare(strict_types=1);

/* 接口文档三层树的第一层（插件名） */
return [
    'plugin_{$name}' => '{$desc}',
];

PHP;
        }

        $files['plugin/' . $name . '/app/controller/' . $Module . 'Controller.php'] = <<<PHP
<?php

declare(strict_types=1);

namespace plugin\\{$name}\\app\\controller;

use plugin\\cccms\\basic\\BaseController;
use plugin\\cccms\\support\\attribute\\NoAuth;
use plugin\\cccms\\support\\attribute\\Permission;
use plugin\\cccms\\support\\attribute\\Restrict;
use Webman\\Http\\Request;
use Webman\\Http\\Response;

/**
 * {$title}示例控制器。
 *
 * 三个注解的用法（框架只认这一种写法，不要自创）：
 *   - #[Permission(slug, title)]：需登录 + 需权限，`cccms:refresh --scope=perm` 会自动
 *     生成按钮节点并挂到 `{$name}:{$module}` 菜单下；
 *   - #[NoAuth(title)]：需登录、不需要权限（所有角色都能调）；
 *   - #[NoLogin]：免登录（只给登录/回调这类没有用户上下文的入口用）。
 *
 * 写接口必须带 #[Restrict(methods: [...], fields: [...])]：`fields` 是**入参白名单**，
 * 白名单外的键（tenant_id / create_by / 任意列）不会进到业务层，是防 Mass Assignment 的第一道闸。
 */
class {$Module}Controller extends BaseController
{
    /** 插件状态：验证路由与中间件链已生效（登录即可调） */
    #[NoAuth(title: '插件状态')]
    public function status(Request \$request): Response
    {
        return \$this->ok([
            'plugin' => '{$name}',
            'title'  => '{$title}',
        ]);
    }

    /** 列表：骨架阶段返回空页，接入真实逻辑时改成 XxxLogic::paginate(\$request->get()) */
    #[Permission(slug: '{$name}:{$module}:index', title: '{$title}列表')]
    public function index(Request \$request): Response
    {
        return \$this->ok(['list' => [], 'total' => 0]);
    }

    /**
     * 保存：写入口的**标准形状**。
     *
     * 现在只做字段校验与回显；真实业务里把 Body 换成自己的 Logic 调用，
     * 但 `#[Restrict(fields: [...])]` 必须跟着字段一起改 —— 少写一个键，
     * 那个键就会被静默丢弃（比被写入更安全，但会表现成「保存后字段没变」）。
     */
    #[Permission(slug: '{$name}:{$module}:save', title: '保存{$title}')]
    #[Restrict(methods: ['POST'], fields: ['name'])]
    public function save(Request \$request): Response
    {
        \$name = trim((string)\$request->post('name', ''));
        if (\$name === '') {
            return \$this->fail('名称不能为空');
        }

        return \$this->ok(['name' => \$name], '保存成功');
    }
}

PHP;

        $files['phpstan-' . $name . '.neon'] = <<<NEON
# {$title}插件的「既有问题」冻结清单。
#
# **只减不增**：新代码必须过 level 6，不要往这里加条目。
# 需要忽略框架边界的误报时，写到 phpstan.neon 的 ignoreErrors 里并注明理由。
parameters:
    ignoreErrors: []
NEON;

        $files['tests/cases/' . ucfirst($name) . 'PluginTest.php'] = <<<PHP
<?php

declare(strict_types=1);

use plugin\\cccms\\support\\attribute\\Permission;
use plugin\\cccms\\support\\attribute\\Restrict;

/**
 * 插件骨架自检（生成后即可运行，无需数据库）。
 *
 * 守的是「骨架被改坏」这类最容易发生、又最晚被发现的问题：
 * 菜单 slug 撞车、控制器漏注解（fail-closed 会直接拒绝所有请求）、写入口漏 fields 白名单。
 */
return static function (): void {
    suite('{$title}插件骨架');

    test('菜单 slug 不重复且以插件名开头', function (): void {
        \$menu = (array)require base_path() . '/plugin/{$name}/db/menu.php';
        \$slugs = [];
        \$walk = static function (array \$nodes) use (&\$walk, &\$slugs): void {
            foreach (\$nodes as \$node) {
                \$slugs[] = (string)(\$node['slug'] ?? '');
                if (!empty(\$node['children'])) {
                    \$walk((array)\$node['children']);
                }
            }
        };
        \$walk(\$menu);

        same(count(\$slugs), count(array_unique(\$slugs)), '菜单 slug 不能重复');
        foreach (\$slugs as \$slug) {
            ok(str_starts_with(\$slug, '{$name}'), "菜单 slug 必须以插件名开头：{\$slug}");
        }
    });

    test('控制器每个 public 方法都有鉴权注解，写入口声明 fields 白名单', function (): void {
        \$class = 'plugin\\\\{$name}\\\\app\\\\controller\\\\{$Module}Controller';
        foreach ((new ReflectionClass(\$class))->getMethods(ReflectionMethod::IS_PUBLIC) as \$method) {
            if (\$method->getDeclaringClass()->getName() !== \$class) {
                continue;
            }
            \$attrs = \$method->getAttributes();
            \$names = array_map(static fn (\$a): string => \$a->getName(), \$attrs);
            ok(
                in_array(Permission::class, \$names, true)
                || in_array(plugin\\cccms\\support\\attribute\\NoAuth::class, \$names, true)
                || in_array(plugin\\cccms\\support\\attribute\\NoLogin::class, \$names, true),
                \$method->getName() . '() 必须声明 Permission / NoAuth / NoLogin'
            );

            \$restrict = \$method->getAttributes(Restrict::class)[0] ?? null;
            if (\$restrict !== null) {
                ok(\$restrict->newInstance()->fields !== null, \$method->getName() . '() 的 Restrict 必须带 fields 白名单');
            }
        }
    });
};

PHP;

        $files['frontend/src/pages/' . $name . '/' . $module . '/index.vue'] = <<<VUE
<template>
  <div class="art-fill">
    <el-card shadow="never">
      <template #header>{{ title }}</template>
      <p class="plugin-tip">{{ tip }}</p>
      <el-empty :description="tip" />
    </el-card>
  </div>
</template>

<script setup lang="ts">
/**
 * {$title}示例页（插件骨架）。
 *
 * 只做两件事：确认动态路由与菜单已生效、确认接口能通。
 * 真实业务把这里换成 `ArtTable` + `useTable`（见 pages/cccms/user/index.vue），
 * 组件 name 必须与菜单 slug 对应，keep-alive 才能按 name 命中缓存。
 */
import { onMounted, ref } from 'vue'
import { {$name}Status } from '@/api/{$name}'

defineOptions({ name: '{$name}:{$module}' })

const title = ref('{$title}')
const tip = ref('插件已加载，当前为骨架页面')

onMounted(async () => {
  try {
    const res = await {$name}Status()
    title.value = res.title || title.value
  } catch {
    // 接口失败由请求拦截器统一提示，这里不重复报错
  }
})
</script>

<style scoped>
.plugin-tip {
  margin: 0 0 12px;
  color: var(--el-text-color-secondary);
  font-size: 13px;
}
</style>

VUE;

        $files['frontend/src/api/' . $name . '.ts'] = <<<TS
import { http } from './request'
import type { PageResult } from './types'

/**
 * {$title}接口封装（插件骨架）。
 *
 * 约定：一个插件一个文件，函数名 = 模块 + 动作，参数与返回值都写显式 interface ——
 * 不写 `any`，前端类型检查与接口文档才对得上。
 */
export interface {$Module}Row {
  id: number
  name: string
}

export interface PluginStatus {
  plugin: string
  title: string
}

export function {$name}Status() {
  return http.get<PluginStatus>('/{$name}/status')
}

export function {$name}{$Module}List(params: Record<string, unknown> = {}) {
  return http.get<PageResult<{$Module}Row>>('/{$name}/{$module}', params)
}

export function {$name}{$Module}Save(data: { name: string }) {
  return http.post<null>('/{$name}/{$module}', data)
}
TS;

        return $files;
    }
}
