<?php

declare(strict_types=1);

namespace plugin\cccms\app\logic;

use plugin\cccms\support\ErrorCode;
use plugin\cccms\support\ApiException;
use plugin\cccms\support\ChangeLog;
use plugin\cccms\support\I18n;
use plugin\cccms\support\PageInput;
use plugin\cccms\support\PasswordReset;
use plugin\cccms\support\SessionGuard;
use plugin\cccms\support\SysConfig;
use plugin\cccms\support\UserContext;
use think\facade\Db;
use Throwable;

/** 系统配置逻辑。 */
final class ConfigLogic
{
    /**
     * 只允许**平台超管**改动的配置前缀。
     *
     * 这些项决定的是「系统整体的安全姿态」，不是某个业务参数：
     *   - `security.*` 登录锁定阈值 / 验证码开关 / 令牌有效期 / 限流白名单 / 找回渠道
     *   - `upload.*`   上传白名单、匿名读取开关、云存储凭证
     *   - `mail.*` / `sms.*` 找回密码通道的 SMTP / 网关凭据（可被改成攻击者地址，
     *     把「验证码」这条链路变成凭据收集器）
     *
     * 只靠 `cccms:config:save` 一个权限节点覆盖全部配置，等于把「改站点名」和
     * 「关掉登录防护」放在同一把钥匙下，粒度与风险不匹配。
     */
    private const ADMIN_ONLY_PREFIXES = ['security.', 'upload.', 'mail.', 'sms.'];
    /**
     * 配置列表（按分组、排序输出；group 为空则返回全部）
     *
     * @return array<string, mixed>
     */
    public static function list(string $group = ''): array
    {
        $query = Db::name('config')->where('status', 1);
        if ($group !== '') {
            $query->where('group', $group);
        }

        $rows = $query->order('sort', 'asc')->order('id', 'asc')->select()->toArray();

        // 这里走的是查询构造器而非模型，json 字段不会自动解码，手工转一次
        foreach ($rows as &$row) {
            $row['overridden'] = false;
            $options = $row['options'] ?? null;
            if (is_string($options)) {
                $decoded         = json_decode($options, true);
                $row['options'] = is_array($decoded) ? $decoded : null;
            }

            /*
             * 「是否已有值」对所有类型都下发：
             *   - password 项据此表示「已配置 / 未配置」，编辑时留空即不修改；
             *   - 插件项据此在配置页标注「未设置」——
             *     此时实际生效的是 db/config.php 的声明默认值，
             *     否则 switch 看起来是关的、实际却按声明里的 true 生效，最容易误判。
             */
            $row['has_value'] = (string)($row['value'] ?? '') !== '';

            // 敏感项不下发密文
            if ((string)($row['type'] ?? '') === 'password') {
                $row['value'] = '';
            }

            // 页面要能一眼看出「这一项能不能回滚上一版」
            $row['can_rollback'] = (string)($row['prev_value'] ?? '') !== '';
            $row['version'] = (int)($row['version'] ?? 1);

            // 上一版值可能是凭据，列表一律不下发
            unset($row['prev_value']);

            self::localize($row);
        }
        unset($row);

        return $rows;
    }

    /**
     * 配置项的展示文案国际化。
     *
     * - `title`：内置项在 `lang/{locale}/config_item.php` 里有 `config_item.{name}` → 覆盖；
     *   管理员自建项（用户录入数据）没有 key → 保留 DB 里的原文。
     * - `group_label`：新增字段承载翻译后的分组名；`group` 原样保留，
     *   因为前端用它做 `?group=` 过滤值，改掉会破坏过滤。
     * - `options[].label`：选项标签同理按 `config_item.option.{value}` 覆盖。
     *
     * @param array<string, mixed> $row
     */
    private static function localize(array &$row): void
    {
        $name = (string)($row['name'] ?? '');
        if ($name !== '' && I18n::has('config_item.' . $name)) {
            $row['title'] = I18n::t('config_item.' . $name);
        }

        $group = (string)($row['group'] ?? '');
        $row['group_label'] = ($group !== '' && I18n::has('config_item.group.' . $group))
            ? I18n::t('config_item.group.' . $group)
            : $group;

        if (!is_array($row['options'] ?? null)) {
            return;
        }

        foreach ($row['options'] as &$option) {
            if (!is_array($option)) {
                continue;
            }
            $value = (string)($option['value'] ?? '');
            if ($value !== '' && I18n::has('config_item.option.' . $value)) {
                $option['label'] = I18n::t('config_item.option.' . $value);
            }
        }
        unset($option);
    }

    /**
     * 登录页 / 前端初始化需要的公开配置。
     *
     * 这是**白名单**：只有品牌信息、UI 默认值、找回密码渠道开关、密码形状规则（长度 / 字符类别
     * 阈值）与全局水印参数，不含上传等敏感项。登录页在拿到 token 之前就要用系统名称 / Logo /
     * 主题色，所以走 #[NoLogin]。
     *
     * @return array{
     *     system:array<string,mixed>,
     *     ui:array<string,mixed>,
     *     security:array<string,mixed>,
     *     watermark:array<string,mixed>
     * }
     */
    public static function ui(): array
    {
        return [
            'system' => [
                'name'        => SysConfig::getString('system.name', 'CCCMS'),
                'logo'        => SysConfig::getString('system.logo'),
                'icp'         => SysConfig::getString('system.icp'),
                'copyright'   => SysConfig::getString('system.copyright'),
                'maintenance' => SysConfig::getBool('system.maintenance'),
                'notice'      => SysConfig::getString('system.maintenance_notice'),
            ],
            'ui' => [
                'theme_mode'      => SysConfig::getString('ui.theme_mode', 'auto'),
                'theme_primary'   => SysConfig::getString('ui.theme_primary', '#2b6cff'),
                'page_size'       => self::pageSize(),
                'tags_view'       => SysConfig::getBool('ui.tags_view', true),
                'container_width' => SysConfig::getInt('ui.container_width', 0),
            ],
            // 找回密码可用渠道（空数组 = 关闭）：登录页据此决定是否展示「忘记密码」入口。
            // 只下发渠道名，不下发任何密钥类配置。
            'security' => [
                'reset_channels' => PasswordReset::channels(),
                // 密码「形状类」规则：新增 / 编辑用户、重置密码、个人改密、找回密码四个界面
                // 都需要即时提示（前端 `utils/password.ts`）。阈值只在后台「安全」里配一处，
                // 下发后前端不再写死常量，改完立即生效。
                //
                // 下发的是阈值本身，不含弱口令黑名单等策略细节——前端只做形状校验，
                // 是否放行仍由 `PasswordPolicy::assertValid()` 定。
                'password' => [
                    'min_length' => max(1, SysConfig::getInt('security.password_min_length', 5)),
                    // 0 = 不限制上限（与 PasswordPolicy 的口径一致）
                    'max_length' => max(0, SysConfig::getInt('security.password_max_length', 64)),
                    // 字符类别最多 4 类，与 PasswordPolicy 的 min(4, ...) 同口径
                    'strength'   => min(4, max(0, SysConfig::getInt('security.password_strength', 2))),
                ],
            ],
            // 全局水印：登录后的前台页面由前端叠加渲染（登录页不在 BasicLayout 内，不渲染）。
            // 只下发渲染参数；用户名 / 用户 ID 等由前端按当前登录用户自行代入，不下发隐私数据。
            'watermark' => [
                'enabled'   => SysConfig::getBool('watermark.enabled'),
                'content'   => SysConfig::getString('watermark.content', '{username}{newline}{time}'),
                'opacity'   => SysConfig::getInt('watermark.opacity', 12),
                'angle'     => SysConfig::getInt('watermark.angle', -22),
                'font_size' => SysConfig::getInt('watermark.font_size', 14),
                'color'     => SysConfig::getString('watermark.color', '#8c8c8c'),
                'gap_x'     => SysConfig::getInt('watermark.gap_x', 180),
                'gap_y'     => SysConfig::getInt('watermark.gap_y', 140),
            ],
        ];
    }

    /**
     * 默认分页条数（`ui.page_size` 的唯一读法）。
     *
     * 收口到 `PageInput` 的区间：库里可能是历史脏数据（这个配置项早先允许随便填），
     * 下发 500 会让前端按 500 算总页数、后端每页只回 200 条，后段数据翻不到；
     * 0 / 负数按「未配置」处理（后台输入框 min=0，填 0 就是沿用默认）。
     */
    private static function pageSize(): int
    {
        return self::normalizePageSize(SysConfig::getInt('ui.page_size', PageInput::DEFAULT_LIMIT));
    }

    /** 分页条数收口：0 / 负数 = 未配置，超上限按上限（读、写两侧同一口径） */
    private static function normalizePageSize(int $size): int
    {
        return $size > 0 ? min($size, PageInput::MAX_LIMIT) : PageInput::DEFAULT_LIMIT;
    }

    /**
     * 校验「这次保存有没有碰到敏感分组」。
     *
     * 放在控制器而不是 `save()` 里：`save()` 是纯写库函数，CLI / 初始化流程也要用，
     * 而「谁能改 security.*」是**入口处的授权判断**，属于控制器职责。
     * 未来如果有第二个写入口，必须同样调一次这里。
     *
     * @param array<string,mixed> $values
     * @throws ApiException 非超管提交了敏感分组
     */
    public static function assertGroupsWritable(array $values, ?UserContext $user): void
    {
        // 无用户上下文 = CLI / 初始化，放行；HTTP 路径必须传当前用户
        if ($user === null || $user->isSuperAdmin()) {
            return;
        }

        foreach (array_keys($values) as $name) {
            foreach (self::ADMIN_ONLY_PREFIXES as $prefix) {
                if (str_starts_with((string)$name, $prefix)) {
                    throw new ApiException(
                        I18n::t('config.admin_only', ['group' => rtrim($prefix, '.')]),
                        ErrorCode::NO_PERMISSION
                    );
                }
            }
        }

        /*
         * 声明式口径：插件凭证、开放重定向白名单、证书校验开关这类高风险项，
         * 由插件声明文件里的 `admin_only => true` 落成 sys_config.admin_only。
         *
         * 为什么不继续用前缀列表：插件键是 `plugin.{插件}.{键}`，前缀只能表达
         * 「整个插件都超管专属」，而同一个插件里既有「限流阈值」也有「平台密钥」，
         * 粒度不匹配；逐个键写进常量又等于把声明复制一份（正是要消灭的双份清单）。
         */
        $guarded = self::adminOnlyNames(array_keys($values));
        if ($guarded !== []) {
            throw new ApiException(
                I18n::t('config.admin_only_item', ['name' => implode('、', array_slice($guarded, 0, 3))]),
                ErrorCode::NO_PERMISSION
            );
        }
    }

    /**
     * 传入的键里，哪些被标记为「仅超管可改」。
     *
     * 调用方已按前缀做过一轮判断，这里只做二次校验（防止把插件前缀当免死金牌）。
     *
     * @param array<int,string> $names
     * @return list<string>
     */
    private static function adminOnlyNames(array $names): array
    {
        $names = array_values(array_filter(array_map('strval', $names), static fn (string $v): bool => $v !== ''));
        if ($names === []) {
            return [];
        }

        $rows = Db::name('config')->whereIn('name', $names)->where('admin_only', 1)->column('name');

        return array_values(array_map('strval', (array)$rows));
    }

    /**
     * 按 name 批量保存配置值。
     *
     * 只更新**已存在且启用中**的配置项：请求体里的未知键一律忽略，
     * 避免前端传参出错或恶意请求往 sys_config 里塞脏数据。
     *
     * `status = 1` 是「可配置面」的唯一口径：插件 `db/config.php` 里被移除的声明，
     * 由 ConfigSyncer 停用（status=0）。停用的项既不下发到配置页，也不允许被保存 ——
     * 否则「页面上藏起来了」却仍可用旧键名 POST 改写，等于没有锁住。
     *
     * @param array<string,mixed> $values
     * @return int 实际更新的配置项数量
     */
    public static function save(array $values): int
    {
        if ($values === []) {
            return 0;
        }



        // name => type（type=password 的敏感项需要加密存储）；停用的项一律不可写
        $types = Db::name('config')
            ->where('status', 1)
            ->whereIn('name', array_keys($values))
            ->column('type', 'name');
        if ($types === []) {
            return 0;
        }

        $now     = date('Y-m-d H:i:s');
        $updated = 0;

        // 改前值：留痕（变更事实）与「上一版值」（回滚）都依赖它，必须在写之前取一次。
        // 平台层的 id / version / prev_value 也一并取，省掉循环里的逐条查询。
        $current = (array)Db::name('config')
            ->whereIn('name', array_keys($types))
            ->column('value', 'name');

        $meta = [];
        foreach (Db::name('config')
            ->whereIn('name', array_keys($types))
            ->field('id,name,version,prev_value')
            ->select()
            ->toArray() as $row) {
            $meta[(string)$row['name']] = $row;
        }

        /** @var array<string,array{before:string,after:string,type:string}> $changed */
        $changed = [];

        Db::transaction(static function () use ($values, $types, $now, $current, $meta, &$updated, &$changed): void {
            $rows = [];
            foreach ($values as $name => $value) {
                $name = (string)$name;
                if (!isset($types[$name])) {
                    continue; // 未知键一律忽略，避免往配置表塞脏数据
                }
                // 分页条数有硬上限（PageInput::MAX_LIMIT）：库里存 500 会让前端按 500
                // 算总页数、后端每页只回 200 条。历史脏值由读取侧（ui()）兜底。
                if ($name === 'ui.page_size') {
                    $value = self::normalizePageSize((int)$value);
                }
                if ((string)$types[$name] === 'password') {
                    if ((string)$value === '') {
                        continue; // 敏感项留空 = 保持原值不变
                    }
                    $stored = (string)$value;
                } else {
                    $stored = self::encode($value);
                }

                $before  = (string)($current[$name] ?? '');
                $version = (int)($meta[$name]['version'] ?? 1);

                $row = [
                    'name'        => $name,
                    'value'       => $stored,
                    'update_time' => $now,
                    // 版本与上一版值支撑「回滚到哪一版」，只在值真的变了时才前移
                    'prev_value'  => $before === $stored ? ($meta[$name]['prev_value'] ?? null) : $before,
                    'version'     => $before === $stored ? $version : $version + 1,
                ];

                if ($before !== $stored) {
                    $changed[$name] = ['before' => $before, 'after' => $stored, 'type' => (string)$types[$name]];
                }

                $rows[] = $row;
            }

            if ($rows === []) {
                return;
            }

            // 一条 upsert 写完：逐条 update 在保存整页配置时会产生几十次往返，
            // 并把事务持有时间拉长（uk_name 可安全按唯一键覆盖）
            Db::name('config')
                ->duplicate(['value', 'update_time', 'prev_value', 'version'])
                ->insertAll($rows);
            $updated = count($rows);
        });

        // 留痕放在事务外：审计写失败不该回滚已生效的配置（ChangeLog 内部已降级兜底）
        foreach ($changed as $name => $item) {
            $secret = $item['type'] === 'password';
            ChangeLog::record(
                'cccms:config',
                (int)($meta[$name]['id'] ?? 0),
                ChangeLog::ACTION_UPDATE,
                ['value' => $secret ? ChangeLog::REDACTED : $item['before']],
                ['value' => $secret ? ChangeLog::REDACTED : $item['after']],
                [
                    'key' => (string)$name,
                    'reason' => I18n::t('config.reason_save'),
                    // 敏感项两侧都打码，diff 会为空；必须强制落一条，否则「凭据被改过」查不到
                    'force' => $secret,
                ]
            );
        }

        // 让本次及各进程尽快看到新配置（清 Redis 缓存 + 本进程 memo）
        if ($updated > 0) {
            SysConfig::flush();
        }

        // 开启维护模式：立刻作废此前签发的令牌（超管豁免），
        // 已登录的普通用户下一次请求就会 401 被退回登录页，无需等令牌过期。
        if (array_key_exists('system.maintenance', $values) && self::truthy($values['system.maintenance'])) {
            SessionGuard::cut();
        }

        return $updated;
    }

    /**
     * 回滚到上一版。
     *
     * 回滚会把「当前值」记为新的上一版，所以连续回滚是「在两版之间来回」，
     * 而不是沿版本史倒退 —— 后者需要完整版本表，与「只留一版」的取舍冲突。
     *
     * @return array<string,mixed>
     */
    public static function rollback(string $name): array
    {
        $row   = self::mustGetWritable($name);
        $prev  = $row['prev_value'] ?? null;
        if ($prev === null || $prev === '') {
            throw new ApiException(I18n::t('config.no_prev_version'), ErrorCode::PARAM_INVALID);
        }

        $current = (string)$row['value'];
        Db::name('config')->where('id', $row['id'])->update([
            'value' => (string)$prev,
            'prev_value' => $current,
            'version' => (int)$row['version'] + 1,
            'update_time' => date('Y-m-d H:i:s'),
        ]);
        SysConfig::flush();

        ChangeLog::record('cccms:config', (int)$row['id'], ChangeLog::ACTION_UPDATE,
            ['value' => $current],
            ['value' => (string)$prev],
            ['key' => $name, 'reason' => I18n::t('config.reason_rollback')]
        );

        return self::rowByName($name);
    }

    /**
     * 取一条启用中的配置（回滚要求它存在且可写）。
     *
     * @return array<string,mixed>
     */
    private static function mustGetWritable(string $name): array
    {
        $row = Db::name('config')->where('name', $name)->where('status', 1)->find();
        if (!$row) {
            throw new ApiException(I18n::t('config.item_not_found', ['name' => $name]), ErrorCode::NOT_FOUND);
        }

        return $row;
    }

    /** @return array<string,mixed> */
    private static function rowByName(string $name): array
    {
        return (array)Db::name('config')->where('name', $name)->find();
    }


    private static function truthy(mixed $value): bool
    {
        return in_array(strtolower((string)$value), ['1', 'true', 'on', 'yes'], true);
    }

    /** 配置值统一按字符串入库，非标量（数组等）转 JSON */
    private static function encode(mixed $value): string
    {
        if ($value === null || is_scalar($value)) {
            return (string)$value;
        }
        return json_encode($value, JSON_UNESCAPED_UNICODE) ?: '';
    }
}
