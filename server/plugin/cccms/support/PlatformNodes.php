<?php

declare(strict_types=1);

namespace plugin\cccms\support;

use think\facade\Db;
use Throwable;

/**
 * 平台级节点的**唯一事实来源**。
 *
 * ## 为什么要有这个类
 *
 * 「这个节点只能给平台租户」这个判断此前散在三个地方：`MenuLogic`（菜单看不看得见）、
 * `GrantGuard`（节点授不授得出去）、以及各控制器里的注释/口头约定（真正执行时管不管）。
 * 三处各自维护一份前缀，只要漏同步一处，就会出现「看不见、授不了、但直接打 URL 能用」。
 *
 * 这里把它收成一份清单，四个环节全部读它：
 *   1. `MenuLogic::isPlatformOnly()` —— 前端动态路由不注册；
 *   2. `GrantGuard::assertNodes()` —— 角色不能把平台节点授出去；
 *   3. `CheckAuth` —— **服务端**按生效租户硬拒，不依赖菜单与授权是否配错；
 *   4. `cccms:doctor --only=platform` —— 存量数据里若有租户角色被授了平台节点，直接报错。
 *
 * ## 什么算平台级
 *
 * 判据是「动作的影响范围超出当前租户」：整库备份/还原、代码同步、远程终端、代码生成、
 * 全局配置、服务器进程信息。
 *
 * 两个**刻意不放**进来的模块：
 *   - `cccms:crontab`：定时任务本身是租户表，`CrontabPlatformTask` 标记已把
 *     「整库备份 / 跨租户清日志」这类目标挡在租户之外，租户排自己的业务任务是合法需求；
 *   - `cccms:online`：会话索引已按租户分片（见 `OnlineSession`），列表与踢人都收敛在租户内。
 *
 * 新增平台级模块时只改 `PREFIXES`，不要在下游各写一份。
 */
final class PlatformNodes
{
    public const PREFIXES = [
        'cccms:backup',     // 整库备份 / 下载 / 还原
        'cccms:upgrade',    // 从远端同步代码并覆盖本地文件
        'cccms:terminal',   // 远程命令执行
        'cccms:generator',  // 写文件生成代码
        'cccms:devops',     // 进程 / 服务信息
        // `cccms:config` 刻意不在此列：配置已分层（SysConfig / ConfigLogic），
        // 租户可以改自己的品牌与 UI 项，平台级键由 ConfigLogic 逐个拦。
        'cccms:monitor',    // 平台级运行指标
    ];

    public static function isPlatformOnly(string $node): bool
    {
        foreach (self::PREFIXES as $prefix) {
            if ($node === $prefix || str_starts_with($node, $prefix . ':')) {
                return true;
            }
        }

        return false;
    }

    /**
     * 调用前校验：高危节点只允许超管访问。
     *
     * 用请求上下文里的 `superAdmin` 判定，不读全局状态：判据来自本请求已验签的令牌。
     */
    public static function assertAccessible(UserContext $user, ?string $node): void
    {
        if ($node === null || $node === '' || !self::isPlatformOnly($node)) {
            return;
        }

        if (!$user->isSuperAdmin()) {
            throw new ApiException(
                I18n::t('common.platform_only', ['node' => $node]),
                ErrorCode::NO_PERMISSION
            );
        }
    }

    /**
     * 存量授权体检（doctor `platform` 分组）。
     *
     * 只看「非超管角色」被授予的高危节点 —— 超管角色持有它们是正常的。
     * 需要数据库；连不上时返回空（由 doctor 的 `migrate`/`env` 分组负责报环境问题）。
     *
     * @return array<int,array{level:string,file:string,line:int,msg:string}>
     */
    public static function doctorFindings(): array
    {
        try {
            // 分两步查而不是 join：think-orm 的 join 表名不会自动带连接前缀，
            // 写 `join('role r')` 在带前缀的库上会直接报表不存在。
            $roleIds = Db::name('role')
                ->where('code', '<>', 'super_admin')
                ->column('id');

            if ($roleIds === []) {
                return [];
            }

            $rows = Db::name('role_node')
                ->whereIn('role_id', $roleIds)
                ->field(['role_id', 'node'])
                ->select()
                ->toArray();
        } catch (Throwable) {
            return [];
        }

        $findings = [];
        foreach ((array)$rows as $row) {
            $node = (string)($row['node'] ?? '');
            if (self::isPlatformOnly($node)) {
                $findings[] = [
                    'level' => 'error',
                    'file'  => 'sys_role_node',
                    'line'  => 0,
                    'msg'   => "角色 #{$row['role_id']} 被授予高危节点 {$node}；只有超管可持有，请撤销",
                ];
            }
        }

        return $findings;
    }
}
