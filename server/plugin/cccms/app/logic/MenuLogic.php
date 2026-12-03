<?php

declare(strict_types=1);

namespace plugin\cccms\app\logic;

use plugin\cccms\support\ErrorCode;
use plugin\cccms\support\ApiException;
use plugin\cccms\support\Environment;
use plugin\cccms\support\FilterInput;
use plugin\cccms\support\I18n;
use plugin\cccms\support\MenuSyncer;
use plugin\cccms\support\PermissionCache;
use plugin\cccms\support\PermissionHint;
use plugin\cccms\support\PlatformNodes;
use plugin\cccms\support\Slug;
use plugin\cccms\support\SoftDelete;
use plugin\cccms\support\Tree;
use plugin\cccms\support\UserContext;
use think\facade\Db;

/** 菜单 / 权限节点逻辑。 */
final class MenuLogic
{
    /**
     * 可写字段白名单（防 Mass Assignment）。
     *
     * 刻意不含 `id` / `create_time` / `update_time` / `delete_time`：
     * 菜单是**平台级**资源，没有 `tenant_id`，作用域与租户列也不允许经接口改写。
     */
    private const FIELDS = [
        'parent_id', 'type', 'title', 'path', 'component', 'icon', 'sort',
        'node', 'status', 'keep_alive', 'remark',
    ];

    /**
     * 平台级模块 slug 前缀：这些模块的菜单与按钮只在**平台租户**下可见。
     *
     * 用前缀匹配可同时命中菜单 slug（`cccms:tenant`）与其按钮 slug（`cccms:tenant:index` 等）。
     * 按钮节点是 perm-scan 从控制器注解生成的、不在 `db/menu.php` 里声明，
     * 只有前缀匹配才能把按钮也一并藏掉，避免「菜单没了、按钮节点残留」。
     */
    private const PLATFORM_ONLY_PREFIXES = PlatformNodes::PREFIXES;

    /**
     * 仅本地开发环境可见的模块 slug 前缀。
     *
     * 「接口文档」是开发期的契约视图：线上既不该给业务用户看（一份完整攻击面清单），
     * 也不该出现在侧边栏里占位置。判定口径与危险功能门禁一致 —— `Environment::isDevLayout()`
     * （`frontend/package.json`、`frontend/src`、`.git` 三项齐全，且未被 `APP_ENV=production`
     * 否决），因此**线上构建产物形态下自动隐藏**，无需改库、无需手工停用菜单。
     *
     * 同样用前缀匹配把 perm-scan 生成的按钮节点（`cccms:apidoc:index` 等）一并藏掉；
     * 菜单管理（`tree()`）不过滤，保留节点便于排查与回收站恢复。
     */
    private const DEV_ONLY_PREFIXES = ['cccms:apidoc'];

    /**
     * 全量菜单树（菜单管理用）。
     *
     * `$trashed=true` 时返回**平铺**的已删节点（且不按 status 过滤，隐藏节点也要能恢复）：
     * 回收站里的节点，其父节点可能还活着，拼树会漏掉「父未删、子已删」的节点。
     *
     * @return list<array<string, mixed>>
     */
    public static function tree(bool $trashed = false): array
    {
        $query = SoftDelete::scope(Db::name('menu'), $trashed)
            ->order('sort', 'asc')
            ->order('id', 'asc');
        if (!$trashed) {
            $query->where('status', 1);
        }

        $all = $query->select()->toArray();

        return $trashed ? $all : self::localizeTitles(self::markDeclared(Tree::buildTree($all, 0)));
    }

    /**
     * 给菜单树打上「由声明文件管理」的标记（序号 9）。
     *
     * 前端据此把「路由 / 父级 / 组件」置灰并提示去改 `db/menu.php`：
     * 这些字段在界面上改了，下一次同步也会被覆盖，属于假操作。
     *
     * @param  array<int,array<string,mixed>> $nodes
     * @return array<int,array<string,mixed>>
     */
    private static function markDeclared(array $nodes): array
    {
        // 声明清单只读一次文件：递归里每层都 include 一遍 db/menu.php 会白白多读几十次
        return self::markDeclaredWith($nodes, MenuSyncer::declared());
    }

    /**
     * @param array<int,array<string,mixed>> $nodes
     * @param array<string,mixed>            $declared
     * @return array<int,array<string,mixed>>
     */
    private static function markDeclaredWith(array $nodes, array $declared): array
    {
        foreach ($nodes as &$node) {
            $slug = (string)($node['node'] ?? '');
            if ($slug !== '') {
                $node['declared'] = isset($declared[$slug]);
            }
            if (!empty($node['children']) && is_array($node['children'])) {
                $node['children'] = self::markDeclaredWith($node['children'], $declared);
            }
        }
        unset($node);

        return $nodes;
    }

    /**
     * 当前用户可见的菜单树（前端动态路由）。
     *
     * 非超管隐藏高危模块（见 `PLATFORM_ONLY_PREFIXES`）：前端据此不注册对应动态路由，
     * 手动敲 URL 也落 404；后端 `PlatformNodes::assertAccessible()` 兜底仍在，不依赖前端。
     *
     * 另外过滤「仅本地开发环境」的模块（见 `DEV_ONLY_PREFIXES`）：菜单树是前端动态路由的唯一来源，
     * 线上不返回该节点即等于既不注册路由、也不显示入口。
     *
     * @return array<int, array<string, mixed>>
     */
    public static function userTree(UserContext $user): array
    {
        $all = SoftDelete::apply(Db::name('menu'))
            ->where('status', 1)
            ->order('sort', 'asc')
            ->order('id', 'asc')
            ->select()->toArray();

        if (!Environment::isDevLayout()) {
            $all = array_values(array_filter($all, static fn (array $item): bool => !self::isDevOnly($item)));
        }

        if (!$user->isSuperAdmin()) {
            $all = array_values(array_filter($all, static fn (array $item): bool => !self::isPlatformOnly($item)));
        }

        if ($user->isSuperAdmin()) {
            return self::localizeTitles(Tree::buildTree($all, 0));
        }

        $nodes = array_flip($user->permissions);
        // 保留目录/菜单：其自身 node 在权限内，或其下有可见按钮/菜单
        $visible = [];
        foreach ($all as $item) {
            $type = (int)$item['type'];
            $node = (string)$item['node'];
            if ($type === 3) {
                if (isset($nodes[$node])) {
                    $visible[(int)$item['id']] = true;
                }
            } else {
                if ($node !== '' && isset($nodes[$node])) {
                    $visible[(int)$item['id']] = true;
                }
            }
        }
        // 向上传播：有可见子节点的祖先也可见。
        // 逐节点沿父链上溯（O(节点数 × 深度)），代替原来「每轮全表扫描、直到不再变化」的 O(n²)：
        // 按钮节点上千时，登录后的首个菜单请求会因此明显变慢
        $parentOf = [];
        foreach ($all as $item) {
            $parentOf[(int)$item['id']] = (int)$item['parent_id'];
        }
        foreach (array_keys($visible) as $id) {
            $pid   = $parentOf[(int)$id] ?? 0;
            $guard = 0;
            // guard 防脏数据成环（parent_id 互指）导致死循环
            while ($pid !== 0 && !isset($visible[$pid]) && $guard++ < 64) {
                $visible[$pid] = true;
                $pid           = $parentOf[$pid] ?? 0;
            }
        }

        $filtered = array_values(array_filter($all, fn ($i) => isset($visible[(int)$i['id']])));
        return self::localizeTitles(Tree::buildTree($filtered, 0));
    }

    /**
     * 节点是否属于平台级模块（只应出现在平台租户的菜单里）
     *
     * @param array<string, mixed> $item
     */
    private static function isPlatformOnly(array $item): bool
    {
        return PlatformNodes::isPlatformOnly((string)($item['node'] ?? ''));
    }

    /**
     * 节点是否属于「仅本地开发环境可见」的模块
     *
     * @param array<string, mixed> $item
     */
    private static function isDevOnly(array $item): bool
    {
        return self::hasPrefix((string)($item['node'] ?? ''), self::DEV_ONLY_PREFIXES);
    }

    /**
     * slug 前缀命中（同时覆盖菜单 `x` 与其按钮 `x:action`），口径见 `Slug::belongsTo()`
     *
     * @param array<string, mixed> $prefixes
     * @param array<int, string> $prefixes
     * @param array<int, string> $prefixes
     */
    private static function hasPrefix(string $node, array $prefixes): bool
    {
        return Slug::belongsTo($node, $prefixes);
    }

    /**
     * 菜单 / 节点标题国际化（递归，含 children）。
     *
     * 内置节点在 `lang/{locale}/menu.php` 里有 key → 按当前请求语言覆盖 `title`；
     * 管理员自建的菜单没有 key（属于用户录入数据）→ 原样返回，不翻译。
     * DB 里的中文 title 始终是权威兜底值，语言包缺失不会导致标题变空。
     *
     * @param array<string, mixed> $nodes
     * @param array<int, array<string, mixed>> $nodes
     * @param array<int, array<string, mixed>> $nodes
     * @return array<int, array<string, mixed>>
     */
    private static function localizeTitles(array $nodes): array
    {
        foreach ($nodes as &$node) {
            $slug = (string)($node['node'] ?? '');
            if ($slug !== '' && I18n::has('menu.' . $slug)) {
                $node['title'] = I18n::t('menu.' . $slug);
            }
            // 高危节点附带一句「勾了会怎样」；没有登记的节点不带这个键，前端不渲染图标
            $hint = PermissionHint::of($slug);
            if ($hint !== '') {
                $node['hint'] = $hint;
            }
            if (!empty($node['children']) && is_array($node['children'])) {
                $node['children'] = self::localizeTitles($node['children']);
            }
        }
        unset($node);

        return $nodes;
    }

    /**
     * 节点 slug → 本地化标题，一次查库取全。
     *
     * 菜单树、授权体检、权限来源都要把 slug 翻成人话，逐条查库会变成 N+1。
     * 已进回收站的节点不在结果里 —— 调用方据此判断「这个节点还算不算数」。
     *
     * @return array<string, string>
     */
    public static function titleMap(): array
    {
        $rows = SoftDelete::apply(Db::name('menu'))
            ->where('node', '<>', '')
            ->field('node,title')
            ->select()
            ->toArray();

        $out = [];
        foreach ($rows as $row) {
            $slug = (string)($row['node'] ?? '');
            if ($slug === '') {
                continue;
            }

            $out[$slug] = I18n::has('menu.' . $slug)
                ? I18n::t('menu.' . $slug)
                : (string)($row['title'] ?? $slug);
        }

        return $out;
    }

    /** @param array<string, mixed> $data */
    public static function create(array $data): int
    {
        $data = FilterInput::only($data, self::FIELDS);

        $data['node'] = self::normalizeNode($data['node'] ?? null, 0);
        $id = (int)Db::name('menu')->insertGetId($data);
        // 菜单即权限节点：变更后所有用户的可见菜单 / 权限集合都要重新计算
        PermissionCache::bump();

        return $id;
    }

    /** @param array<string, mixed> $data */
    public static function update(int $id, array $data): void
    {
        $data = FilterInput::only($data, self::FIELDS);

        $existing = SoftDelete::apply(Db::name('menu'))->where('id', $id)->find();
        if (!$existing) {
            throw new ApiException(I18n::t('menu.not_found'), ErrorCode::NOT_FOUND);
        }

        // 声明文件是基线（序号 9）：声明过的节点不允许在界面上改结构 ——
        // 改了下次 refresh 也会被覆盖，等于给管理员一个「保存成功了但其实没生效」的假象。
        // 标题 / 图标 / 排序 / 状态属于允许的微调范围（同步会以声明为准，但不影响路由与授权）。
        $locked = self::declaredStructuralChanges((string)$existing['node'], $existing, $data);
        if ($locked !== []) {
            throw new ApiException(
                I18n::t('menu.declared_locked', [
                    'node'   => (string)$existing['node'],
                    'fields' => implode(' / ', $locked),
                ]),
                ErrorCode::PARAM_INVALID
            );
        }

        if (array_key_exists('node', $data)) {
            $data['node'] = self::normalizeNode($data['node'], $id);
        }
        Db::name('menu')->where('id', $id)->update($data);
        PermissionCache::bump();
    }

    /**
     * 声明节点上被改动过的结构字段（空数组 = 允许保存）。
     *
     * @param  array<string,mixed> $existing 库里的行
     * @param  array<string,mixed> $data     本次提交（已过滤可写字段）
     * @return list<string>
     */
    private static function declaredStructuralChanges(string $node, $existing, array $data): array
    {
        if ($node === '' || !MenuSyncer::isDeclared($node)) {
            return [];
        }

        $changed = [];
        foreach (['parent_id', 'type', 'path', 'component', 'node'] as $field) {
            if (array_key_exists($field, $data) && (string)$data[$field] !== (string)($existing[$field] ?? '')) {
                $changed[] = $field;
            }
        }

        return $changed;
    }

    /**
     * 校验并规范化权限节点标识。
     *
     * 为什么必须在服务端拦：前端表单虽然把 node 标成必填，但接口能直接调；
     * 而 `sys_menu.node` 上有 `uk_node` 唯一键，重复 / 空值会以 1062 的形式
     * 变成 500（用户看到的是「服务器错误」，不知道是标识重了）。
     *
     * 查重**刻意不用软删作用域**：`uk_node` 是表级唯一，回收站里的节点同样占位，
     * 用 `SoftDelete::apply()` 查会漏掉它，插入时照样撞唯一键。
     *
     * @param mixed $node     原始输入
     * @param int   $ignoreId 更新时排除自己
     */
    private static function normalizeNode(mixed $node, int $ignoreId): string
    {
        $node = trim((string)$node);
        if ($node === '') {
            throw new ApiException(I18n::t('menu.node_required'), ErrorCode::PARAM_INVALID);
        }
        // 与现有 slug 风格一致（`cccms:menu:index`）：
        // 字母开头，只允许字母数字与 : _ . -
        if (preg_match('/^[A-Za-z][A-Za-z0-9_:.\-]*$/', $node) !== 1) {
            throw new ApiException(I18n::t('menu.node_invalid'), ErrorCode::PARAM_INVALID);
        }

        $query = Db::name('menu')->where('node', $node);
        if ($ignoreId > 0) {
            $query->where('id', '<>', $ignoreId);
        }
        if ($query->count() > 0) {
            throw new ApiException(I18n::t('menu.node_duplicate', ['node' => $node]), ErrorCode::PARAM_INVALID);
        }

        return $node;
    }

    public static function delete(int $id): void
    {
        $node = (string)SoftDelete::apply(Db::name('menu'))->where('id', $id)->value('node');
        if ($node !== '' && MenuSyncer::isDeclared($node)) {
            // 删了也会被下次同步恢复（声明文件仍是权威）；要下线必须改声明文件，
            // 否则「管理员以为删掉了，重跑一次同步又回来了」。
            throw new ApiException(
                I18n::t('menu.declared_delete', ['node' => $node]),
                ErrorCode::PARAM_INVALID
            );
        }

        if (SoftDelete::apply(Db::name('menu'))->where('parent_id', $id)->count() > 0) {
            throw new ApiException(I18n::t('menu.has_children'), ErrorCode::PARAM_INVALID);
        }

        // 软删除：进回收站；role_node 授权刻意保留，恢复后授权原样回来。
        // 授权侧（AuthService::permissions）会把「回收站里的菜单节点」排除，所以删了就是真的没权限。
        // 「彻底删除」时才清理 role_node（见 RecycleLogic::forceDelete）。
        SoftDelete::remove(Db::name('menu'), $id);
        PermissionCache::bump();
    }

}
