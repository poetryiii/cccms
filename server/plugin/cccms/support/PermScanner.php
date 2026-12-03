<?php

declare(strict_types=1);

namespace plugin\cccms\support;

use plugin\cccms\app\logic\RecycleLogic;
use plugin\cccms\app\model\Menu;
use plugin\cccms\support\attribute\NoAuth;
use plugin\cccms\support\attribute\NoLogin;
use plugin\cccms\support\attribute\Permission;
use plugin\cccms\support\attribute\Restrict;
use plugin\cccms\support\Scan\PluginFs;
use ReflectionClass;
use ReflectionMethod;
use think\facade\Db;

/**
 * 权限注解扫描器：扫描控制器 → 校验 → 同步 sys_menu 按钮节点（type=3）。
 */
final class PermScanner
{
    public const SLUG_PATTERN = '/^[a-z][a-z0-9_]*(:[a-z][a-z0-9_]*){2,}$/';

    private string $controllerDir;
    private string $namespace;

    public function __construct(?string $controllerDir = null, ?string $namespace = null)
    {
        $this->controllerDir = $controllerDir ?? base_path() . '/plugin/cccms/app/controller';
        $this->namespace = $namespace ?? 'plugin\cccms\app\controller';
    }

    /**
     * 为每个「CCCMS 业务插件」构造一个扫描器（cccms + 各业务插件）。
     *
     * 判定标准：插件提供 `db/menu.php`（声明式菜单）。公开前台插件没有菜单声明、
     * 控制器也不声明鉴权注解，因此天然被排除在权限校验之外。
     *
     * @return array<int,self>
     */
    public static function pluginScanners(): array
    {
        $scanners = [];
        // 插件目录口径统一由 PluginFs 提供（与 data-scope-check / write-guard-check 共用）
        foreach (PluginFs::pluginDirs() as $pluginDir) {
            $controllerDir = $pluginDir . '/app/controller';
            if (!is_dir($controllerDir)) {
                continue;
            }
            $plugin = basename($pluginDir);
            $scanners[] = new self($controllerDir, 'plugin\\' . $plugin . '\\app\\controller');
        }
        return $scanners;
    }

    /**
     * 扫描所有插件的控制器注解（cccms + 各业务插件）。
     *
     * @return list<array<string, mixed>>
     */
    public static function scanAllPlugins(): array
    {
        $items = [];
        foreach (self::pluginScanners() as $scanner) {
            foreach ($scanner->scan() as $item) {
                $items[] = $item;
            }
        }
        return $items;
    }

    /**
     * 扫描所有 BaseController 子类的方法声明。
     *
     * @return list<array<string, mixed>>
     */
    public function scan(): array
    {
        $items = [];
        foreach (ControllerScanner::scan($this->controllerDir, $this->namespace) as $controller) {
            $class = new ReflectionClass($controller);
            $classNoLogin = $class->getAttributes(NoLogin::class) !== [];
            foreach ($class->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                if ($method->getDeclaringClass()->getName() !== $controller || $method->isConstructor()) {
                    continue;
                }
                $action = $method->getName();
                $meta = PermissionMeta::of($controller, $action);
                $items[] = [
                    'controller' => $controller,
                    'action'     => $action,
                    'slug'       => $meta['slug'],
                    'title'      => $meta['title'],
                    'sort'       => $meta['sort'],
                    'group'      => $meta['group'],
                    'noAuth'     => $meta['noAuth'],
                    'noLogin'    => $meta['noLogin'],
                    'methods'    => $meta['methods'],
                    'encode'     => $meta['encode'],
                    'classNoLogin' => $classNoLogin,
                ];
            }
        }
        return $items;
    }

    /**
     * 纯代码校验（无需数据库、无实例状态，故为静态方法）。
     *
     * @param array<string, mixed> $items $items scan() / scanAllPlugins() 的结果
     * @param array<int, array<string, mixed>> $items
     * @param array<int, array<string, mixed>> $items
     * @return array<int,string> 错误信息列表
     */
    public static function validate(array $items): array
    {
        $errors = [];
        $seen = [];

        foreach ($items as $item) {
            $where = "{$item['controller']}::{$item['action']}";

            // 1. fail-closed：无任何鉴权属性
            if (!$item['noAuth'] && !$item['noLogin'] && $item['slug'] === null) {
                $errors[] = "[fail-closed] {$where} 未声明 #[Permission]/#[NoAuth]/#[NoLogin]";
                continue;
            }

            // 2. 类级 NoLogin 内不得有 Permission
            if ($item['classNoLogin'] && $item['slug'] !== null) {
                $errors[] = "[互斥] {$where} 所在类为 #[NoLogin]，方法不得再声明 #[Permission]";
            }

            // 3. slug 格式
            if ($item['slug'] !== null && !preg_match(self::SLUG_PATTERN, $item['slug'])) {
                $errors[] = "[格式] {$where} slug '{$item['slug']}' 非法（需 a:b:c 及以上，全小写）";
            }

            // 4. slug 全局唯一
            if ($item['slug'] !== null) {
                if (isset($seen[$item['slug']])) {
                    $errors[] = "[唯一] slug '{$item['slug']}' 重复：{$seen[$item['slug']]} 与 {$where}";
                }
                $seen[$item['slug']] = $where;
            }

            // 5. Restrict 取值合法
            foreach ($item['methods'] as $m) {
                if (!in_array($m, Restrict::METHODS, true)) {
                    $errors[] = "[Restrict] {$where} methods 含非法值 '{$m}'";
                }
            }
            if ($item['encode'] !== null) {
                foreach ($item['encode'] as $e) {
                    if (!in_array($e, Restrict::ENCODES, true)) {
                        $errors[] = "[Restrict] {$where} encode 含非法值 '{$e}'";
                    }
                }
            }

            /*
             * 6. 归属：节点必须挂在本插件的命名空间下（slug / group 的第一段 = 插件名）。
             *
             * 借别人的节点不会当场报错，而是**静默错位**：节点会挂到别的插件的菜单树下，
             * 「只授本插件菜单」的角色一进页面就 403，而报错里写的是别人的菜单名
             * （历史案例：账户页调 `cccms:dept:tree`、授权弹窗调 `cccms:app:options`），
             * 排查时完全想不到跟本插件有关。页面必备的读接口应该在本插件下另开节点 ——
             * `cccms:account:dept_options` / `:app_options` 就是这么补的。
             */
            if ($item['slug'] !== null) {
                $owner = self::pluginOf((string)$item['controller']);
                if ($owner !== '' && !Slug::belongsTo($item['slug'], $owner)) {
                    $errors[] = "[归属] {$where} slug '{$item['slug']}' 不属于插件 {$owner}（第一段必须是 {$owner}）"
                        . '：借用别的插件的节点会让「只授本插件菜单」的角色 403，且报错指向别人的菜单；'
                        . '页面必备的读接口请在本插件下另开节点';
                }
                if ($item['group'] !== null && $item['group'] !== ''
                    && $owner !== '' && !Slug::belongsTo((string)$item['group'], $owner)) {
                    $errors[] = "[归属] {$where} group '{$item['group']}' 不属于插件 {$owner}"
                        . "（第一段必须是 {$owner}）：跨菜单挂载也只能挂自己的菜单";
                }
            }
        }

        return $errors;
    }

    /**
     * 从控制器 FQCN 取插件名：`plugin\{name}\app\controller\...` → `{name}`。
     *
     * 取不到（框架 app/ 下的控制器）时返回空串 —— 这类控制器本就该被 `layer` 分组拦下，
     * 不在这里重复报错。
     */
    private static function pluginOf(string $controller): string
    {
        return preg_match('/^plugin\\\\([a-z0-9_]+)\\\\/i', $controller, $m) === 1 ? strtolower($m[1]) : '';
    }

    /**
     * `#[NoAuth]`（登录即可）清单的**氛围检查**：每个方法都要在注释里写明「为什么可以不校验节点」。
     *
     * 这不是权限校验 —— 这些接口本来就不需要节点；它防的是**新接口照抄 `#[NoAuth]`**：
     * 该注解意味着「任何登录用户都能调」，能否成立取决于「只返回本人数据」或
     * 「可见性交给数据权限」。把理由写在注释里，评审才有据可查；理由消失时
     * （例如后来改成返回全量），注释会先对不上，比等线上发现要早。
     *
     * 返回 **warning**（不阻断）：现有 28 条都是自洽的，直接报 error 会让门禁长期飘红。
     *
     * @param array<int,array<string,mixed>> $items `scan()` / `scanAllPlugins()` 的结果
     * @return list<string>
     */
    public static function auditNoAuth(array $items): array
    {
        $warnings = [];

        foreach ($items as $item) {
            if (empty($item['noAuth']) || !empty($item['noLogin'])) {
                continue;
            }

            try {
                $method = new ReflectionMethod((string)$item['controller'], (string)$item['action']);
                $doc    = (string)$method->getDocComment();
                // 类级注释常把「整个控制器为什么 NoAuth」写在一起（`ProfileController` 等），
                // 方法上就不再重复；两处任一有内容即视为已说明
                if (trim((string)preg_replace('#^\s*/\*\*|\*/\s*$#', '', $doc)) === '') {
                    $doc = (string)$method->getDeclaringClass()->getDocComment();
                }
            } catch (\ReflectionException) {
                continue;
            }

            // 只要求「有注释」：具体措辞交给 reviewer，
            // 机器能判定的是「有没有地方写过理由」，判不了「理由是否成立」
            if (trim((string)preg_replace('#^\s*/\*\*|\*/\s*$#', '', $doc)) === '') {
                $warnings[] = "[NoAuth] {$item['controller']}::{$item['action']} 是「登录即可」接口，但没有任何注释说明为什么可以不校验权限节点";
            }
        }

        return $warnings;
    }

    /**
     * 同步按钮节点到 sys_menu（只增不删；已存在的仅做「恢复软删」与「纠正归属菜单」，
     * 不覆盖管理员改过的 title / sort）。
     *
     * @param array<string, mixed> $items $items scan() 的结果
     * @param array<int, array<string, mixed>> $items
     * @param array<int, array<string, mixed>> $items
     * @return array{created:int,skipped:int}
     */
    public function sync(array $items): array
    {
        $buttons = array_values(array_filter(
            array_merge($items, self::extraButtons()),
            fn ($i) => $i['slug'] !== null,
        ));

        // 现有菜单节点（目录/菜单）的 node 列表：只用未删除的，
        // 否则新按钮会被挂到一个躺在回收站里的目录下（挂上了也看不见）
        $menuNodes = Menu::where('type', 'in', [1, 2])->column('node');
        /*
         * 按钮节点**必须含回收站**（withTrashed）。
         *
         * `sys_menu.uk_node` 是**表级**唯一键，已软删的行同样占着那个 node。
         * 不带 withTrashed() 就查不到它们，于是走到下面的 INSERT 直接撞唯一键：
         *   SQLSTATE[23000] 1062 Duplicate entry 'xxx' for key 'sys_menu.uk_node'
         * 而下面那段「恢复软删 + 纠正归属菜单」的逻辑**永远执行不到**。
         *
         * 触发场景很常见：某个功能下线（菜单连同其按钮被一起软删），过段时间又上线，
         * 重跑 perm-scan 就报这个错 —— 命令行报的是 SQL 约束冲突，看不出真实原因。
         */
        $existingNodes = Menu::withTrashed()->where('type', 3)->column('node');

        $created = 0;
        $skipped = 0;

        foreach ($buttons as $item) {
            $parentNode = $this->resolveParent($item['slug'], $item['group'], $menuNodes);
            if ($parentNode === null) {
                throw new ApiException("按钮 '{$item['slug']}' 找不到归属菜单，请补建菜单或使用 group 指定", ErrorCode::INTERNAL_ERROR);
            }
            $parentId = (int)Menu::where('node', $parentNode)->value('id');

            if (in_array($item['slug'], $existingNodes, true)) {
                /*
                 * 代码里仍声明该按钮 → 若它躺在回收站里，说明被重新启用，恢复之（不覆盖 title/sort）；
                 * 归属菜单以代码为准（菜单被挪走 / 删除后按钮要跟着换父节点，否则行还在、
                 * 但在角色授权树里根本看不见，表现为「权限静默失效」）。
                 *
                 * 这两句刻意用 `Db::name('menu')` 而不是 `Menu::withTrashed()`：
                 *  1) 要动的是**已删行**，模型默认排除已删数据；
                 *  2) 模型的 `ScopedQuery::update()` 在「影响 0 行且复核也查不到」时会抛
                 *     「目标记录已不存在或不在你的数据范围内」（业务更新的 409 语义）。
                 *     而这里 0 行是**正常状态**（节点没进回收站 / 归属本来就是对的），于是
                 *     第二次跑 perm-scan 必定失败 —— 表现为「后台系统同步按钮一直报错」。
                 */
                Db::name('menu')
                    ->where('node', $item['slug'])
                    ->whereNotNull('delete_time')
                    ->update(['delete_time' => null]);

                Db::name('menu')
                    ->where('node', $item['slug'])
                    ->where('parent_id', '<>', $parentId)
                    ->update(['parent_id' => $parentId]);
                $skipped++;
                continue;
            }

            $menu = new Menu();
            $menu->save([
                'parent_id' => $parentId,
                'type'      => 3,
                'title'     => $item['title'],
                'node'      => $item['slug'],
                'sort'      => $item['sort'],
                'status'    => 1,
            ]);
            $created++;
        }

        // 按钮节点即权限节点：同步后所有用户的权限集合都要重算
        PermissionCache::bump();

        return ['created' => $created, 'skipped' => $skipped];
    }

    /**
     * 查找按钮归属菜单 slug：group 优先，否则按最长前缀匹配。
     *
     * @param array<int,string> $menuSlugs
     */
    private function resolveParent(string $slug, ?string $group, array $menuSlugs): ?string
    {
        if ($group !== null && $group !== '' && in_array($group, $menuSlugs, true)) {
            return $group;
        }

        return Slug::longestOwner($slug, $menuSlugs);
    }

    /**
     * 由回收站注册表声明的按钮节点（每个有回收站的模块一对）。
     *
     * 为什么不在 `RecycleController` 上写 `#[Permission]`：一个接口服务所有模块，
     * 注解只能声明**一个** slug，表达不了「按 `type` 走不同权限」。节点改由
     * `RecycleLogic::permMenus()` 生成，控制器按 `type` 动态校验（见 assertAllowed）。
     *
     * 与控制器注解同一条流水线（`sync()` / `zombieNodes()` 都会并进来），
     * 所以仍然只增不删、仍然按 `group` 归到对应菜单下，不会变成「僵尸节点」。
     *
     * @return array<int,array{slug:string,title:string,group:string,sort:int}>
     */
    public static function recycleButtons(): array
    {
        $items = [];
        foreach (RecycleLogic::permMenus() as $menu) {
            $items[] = [
                'slug'  => $menu . ':restore',
                'title' => '恢复回收站数据',
                'group' => $menu,
                'sort'  => 90,
            ];
            $items[] = [
                'slug'  => $menu . ':force_delete',
                'title' => '彻底删除回收站数据',
                'group' => $menu,
                'sort'  => 91,
            ];
        }

        return $items;
    }

    /**
     * 所有「不绑定控制器方法」的按钮节点。
     *
     * 注解是「一个方法一个 slug」，表达不了这几种情况，但它们在控制器里被真实校验，
     * 没有节点就等于只有超管能用。与注解走同一条流水线（sync / zombieNodes 都并入）。
     *
     * @return array<int,array{slug:string,title:string,group:string,sort:int}>
     */
    public static function extraButtons(): array
    {
        return array_merge(self::recycleButtons(), [
            [
                // 终端 `run` 的风险闸门：risk >= 2 时 TerminalLogic::run() 用这个节点判断
                // 「可直接执行」还是「必须先走审批」，审批人校验也用它（TerminalCommandApproval）。
                'slug'  => 'cccms:terminal:danger',
                'title' => '执行终端高危命令',
                'group' => 'cccms:terminal',
                'sort'  => 92,
            ],
            [
                // 导出「脱敏例外」（序号 92）：导出默认与列表同源套字段权限，
                // 只有持有本节点才允许导出未打码原值（见 ExportGuard）。
                // 它不是一个接口，而是一个**能力**，所以挂在导出最常用的操作日志菜单下。
                'slug'  => ExportGuard::PERMISSION_RAW,
                'title' => '导出原值（脱敏例外）',
                'group' => 'cccms:log',
                'sort'  => 93,
            ],
        ]);
    }

    /**
     * 反向检查：sys_menu 中 type=3 且代码（注解 + 声明式按钮）已无对应的僵尸节点。
     *
     * @param array<string, mixed> $items $items scan() 的结果
     * @return array<int,string>
     */
    public function zombieNodes(array $items): array
    {
        $codeSlugs = [];
        foreach (array_merge($items, self::extraButtons()) as $item) {
            if ($item['slug'] !== null) {
                $codeSlugs[$item['slug']] = true;
            }
        }
        $zombies = [];
        // 回收站里的节点不算僵尸（它是被主动删掉的）
        foreach (Menu::where('type', 3)->column('node') as $node) {
            if (!isset($codeSlugs[$node])) {
                $zombies[] = $node;
            }
        }
        return $zombies;
    }
}
