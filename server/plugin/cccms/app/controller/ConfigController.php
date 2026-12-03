<?php

declare(strict_types=1);

namespace plugin\cccms\app\controller;

use plugin\cccms\app\logic\ConfigLogic;
use plugin\cccms\basic\BaseController;
use plugin\cccms\support\attribute\NoLogin;
use plugin\cccms\support\attribute\Permission;
use plugin\cccms\support\attribute\Restrict;
use plugin\cccms\support\I18n;
use Webman\Http\Request;
use Webman\Http\Response;

class ConfigController extends BaseController
{
    /**
     * 可保存的配置项（请求体的键就是 `sys_config.name`）。
     *
     * 配置项由 `db/seed.sql` 的 `sys_config` 行定义，`ConfigLogic::save()` 本身只更新**已存在且启用中**
     * 的 name，未知键与已停用的键一律忽略；这里再声明一遍是为了让中间件在进入控制器前就丢掉
     * 平台字段（`id` / `tenant_id` / `create_by` 等）。
     *
     * ⚠️ 新增 `sys_config` **系统级**项时必须同步补齐这个列表，否则新项在页面上保存不进去。
     *
     * 插件配置项（`plugin.{插件}.{键}`）用末尾的 `plugin.*` 前缀放行，不再逐个登记：
     * 它们的键集合由各插件的 `db/config.php` 声明、`cccms:refresh --scope=config` 同步进库，
     * 每加一个参数就回来改一次常量，正是「漏一处就存不进去」的来源。
     * 真正能写哪些行仍由 `ConfigLogic::save()` 按「DB 里已存在」兜底，
     * 高风险项再由 `sys_config.admin_only` 拦一道（见 assertGroupsWritable）。
     */
    private const WRITABLE = [
        // 系统 / 界面
        'system.name', 'system.logo', 'system.icp', 'system.copyright',
        'system.maintenance', 'system.maintenance_notice',
        'ui.theme_mode', 'ui.theme_primary', 'ui.page_size', 'ui.tags_view', 'ui.container_width',
        // 安全（含找回密码渠道、SSRF、可观测端点）
        'security.login_captcha', 'security.login_fail_limit', 'security.login_fail_ip_limit',
        'security.login_fail_window', 'security.token_ttl',
        'security.password_min_length', 'security.password_max_length', 'security.password_strength',
        'security.rate_limit_enable', 'security.rate_limit_limit', 'security.rate_limit_heavy_limit',
        'security.rate_limit_window', 'security.rate_limit_whitelist',
        'security.trusted_proxies', 'security.metrics_allow_ips', 'security.ssrf_allow_private',
        'security.reset_channel', 'security.reset_code_ttl', 'security.reset_send_interval',
        'security.reset_max_attempts', 'security.reset_daily_limit',
        // 上传（含三家云存储凭证）
        'upload.max_size', 'upload.chunk_max_size', 'upload.ext_allow', 'upload.image_ext',
        'upload.storage_driver', 'upload.url_prefix', 'upload.anonymous',
        'upload.oss_access_key_id', 'upload.oss_access_key_secret', 'upload.oss_bucket',
        'upload.oss_endpoint', 'upload.oss_domain',
        'upload.cos_secret_id', 'upload.cos_secret_key', 'upload.cos_bucket',
        'upload.cos_region', 'upload.cos_domain',
        'upload.qiniu_access_key', 'upload.qiniu_secret_key', 'upload.qiniu_bucket', 'upload.qiniu_domain',
        // TOS 对象存储（driver=tos，S3 兼容，无需 SDK）
        'upload.tos_access_key_id', 'upload.tos_secret_key', 'upload.tos_bucket',
        'upload.tos_endpoint', 'upload.tos_region', 'upload.tos_domain', 'upload.tos_public_read',
        // 日志 / 监控 / 备份（设备画像两项属于「系统 → 日志」）
        'log.keep_days', 'log.auto_clean', 'log.record_read', 'log.slow_threshold', 'export.keep_minutes',
        'log.capture_client_profile', 'log.risk_proxy_keywords',
        'monitor.cpu_threshold', 'monitor.memory_threshold', 'monitor.disk_threshold',
        'monitor.connections_threshold',
        'backup.keep_count', 'backup.keep_days',
        // 邮箱 / 短信（找回密码凭据）
        'mail.enabled', 'mail.host', 'mail.port', 'mail.username', 'mail.password',
        'mail.encryption', 'mail.from_address', 'mail.from_name',
        'sms.enabled', 'sms.driver', 'sms.gateway_url', 'sms.method',
        'sms.params', 'sms.headers', 'sms.sign_name',
        // 水印
        'watermark.enabled', 'watermark.content', 'watermark.opacity', 'watermark.angle',
        'watermark.font_size', 'watermark.color', 'watermark.gap_x', 'watermark.gap_y',
        // 插件配置命名空间（`.*` = 前缀放行，键集合由各插件 db/config.php 声明）
        'plugin.*',
    ];

    #[Permission(slug: 'cccms:config:index', title: '配置列表')]
    public function index(Request $request): Response
    {
        return $this->ok(ConfigLogic::list((string)$request->input('group', '')));
    }

    /**
     * 前端初始化用的公开配置（品牌信息 + UI 默认值 + 语言）。
     *
     * #[NoLogin]：登录页在拿到 token 前就需要系统名称/Logo/主题色/维护公告。
     * 返回的是白名单字段，不包含 security / upload 等敏感配置。
     *
     * locale / locales 属于框架级元信息（不是 sys_config 项），故在控制器合并，
     * 由 I18n 统一提供，避免 ConfigLogic 依赖 i18n 基础设施。
     */
    #[NoLogin]
    public function ui(Request $request): Response
    {
        return $this->ok([
            ...ConfigLogic::ui(),
            'locale'  => I18n::defaultLocale(),
            'locales' => I18n::locales(),
        ]);
    }

    /**
     * 保存配置。
     *
     * `cccms:config:save` 只覆盖「普通分组」；`security.*` / `upload.*` / `mail.*` / `sms.*`
     * 影响系统整体安全姿态（登录防护、上传白名单、找回密码凭据），仅平台超管可改。
     */
    #[Permission(slug: 'cccms:config:save', title: '保存配置')]
    #[Restrict(methods: ['PATCH'], fields: self::WRITABLE)]
    public function save(Request $request): Response
    {
        $values = (array)$request->post();
        ConfigLogic::assertGroupsWritable($values, $request->user);

        $updated = ConfigLogic::save($values);
        return $this->ok(['updated' => $updated], I18n::t('common.saved'));
    }

    /** 回滚上一版 */
    #[Permission(slug: 'cccms:config:rollback', title: '回滚配置', sort: 5)]
    #[Restrict(methods: ['POST'], fields: ['name'])]
    public function rollback(Request $request): Response
    {
        $name = (string)$request->post('name', '');
        ConfigLogic::assertGroupsWritable([$name => ''], $request->user);

        return $this->ok(ConfigLogic::rollback($name), I18n::t('common.saved'));
    }
}
