<?php

declare(strict_types=1);

namespace plugin\cccms\support;

/**
 * 高危权限点的一句话说明（授权树悬停提示）。
 *
 * 文案放在 `lang/{locale}/permission_hint.php`：与菜单标题同一套机制，
 * 随请求语言切换，并且**有 key 才算高危** —— 没登记的节点不显示图标，
 * 不按动作名猜后果（「导出」在报表模块是看数据，在备份模块是拿走整库）。
 *
 * 只回答「勾了会怎样」，不写操作步骤：步骤会随界面变化，后果不会。
 */
final class PermissionHint
{
    private const NAMESPACE = 'permission_hint.';

    /** 取说明；没有登记返回空串（调用方据此决定是否渲染图标） */
    public static function of(string $slug): string
    {
        if ($slug === '') {
            return '';
        }

        $key = self::NAMESPACE . $slug;

        return I18n::has($key) ? I18n::t($key) : '';
    }
}
