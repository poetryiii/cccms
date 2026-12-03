<?php

declare(strict_types=1);

namespace plugin\cccms\support;

use plugin\cccms\support\Upgrade\Credentials;
use plugin\cccms\support\Upgrade\GitClient;
use plugin\cccms\support\Upgrade\Manifest;
use plugin\cccms\support\Upgrade\Report;
use plugin\cccms\support\Upgrade\Settings;
use plugin\cccms\support\Upgrade\StateStore;
use Throwable;

/**
 * 上游代码同步器：用「基线 / 本地 / 上游」三份哈希判断哪些文件能安全覆盖。
 *
 * | 分类 | 条件 | 默认处置 |
 * |---|---|---|
 * | `new` | 上游有、本地无、基线也没有 | 直接写入 |
 * | `safe` | 本地 == 基线、上游 != 基线 | 覆盖 |
 * | `local` | 本地 != 基线、上游 == 基线 | 保留（本地定制） |
 * | `deleted` | 上游有、本地无、基线里有 | 保留（本地主动删除） |
 * | `conflict` | 两边都改了 | 只报告，强制覆盖需先备份 |
 * | `removed` | 上游删除、本地 == 基线 | 只报告，清理才删除 |
 * | `same` | 三方一致 | 跳过 |
 *
 * 本地独有文件永远不动，业务插件天然安全。上游仓库缓存在 runtime 下，不依赖
 * 本地 git；覆盖 / 删除前一律备份；哈希前统一行尾，避免 CRLF 被误判为「改过」。
 */
final class Upgrader
{
    use UpgraderPlanTrait;
    use UpgraderStateTrait;

    /** 上游新增，本地没有 */
    public const NEW = 'new';

    /** 本地没改过、上游改了 → 可安全覆盖 */
    public const SAFE = 'safe';

    /** 本地改了、上游没动 → 保留 */
    public const LOCAL = 'local';

    /** 两边都改了 → 需人工决定 */
    public const CONFLICT = 'conflict';

    /** 上游删除了该文件（本地未改） */
    public const REMOVED = 'removed';

    /** 本地删除了该文件，上游仍有 → 尊重本地（多为重命名 / 精简） */
    public const DELETED = 'deleted';

    /** 三方一致，无需处理 */
    public const SAME = 'same';

    /** 分类标签（输出用） */
    public const LABELS = [
        self::NEW      => '上游新增',
        self::SAFE     => '可安全覆盖',
        self::LOCAL    => '本地已改(保留)',
        self::DELETED  => '本地已删除(保留)',
        self::CONFLICT => '冲突(需合并)',
        self::REMOVED  => '上游已移除',
        self::SAME     => '已是最新',
    ];

    /** 界面展示顺序：越靠前越需要关注 */
    public const ORDER = [
        self::CONFLICT, self::SAFE, self::NEW, self::REMOVED, self::LOCAL, self::DELETED, self::SAME,
    ];

    // ---------------------------------------------------------------------
    // 配置与路径
    // ---------------------------------------------------------------------

    // ---------------------------------------------------------------------
    // git
    // ---------------------------------------------------------------------

    /** git 是否可用（命令执行在 `Upgrade\GitClient`，这里只保留对外入口） */
    public static function gitAvailable(): bool
    {
        return GitClient::available();
    }

    /**
     * 确保缓存里有一份可用的上游仓库，返回仓库目录。
     *
     * 首次 clone，之后按需 fetch；`$fetch = false` 表示只用已有缓存（离线模式）。
     * 缓存损坏（半删、缺 origin 配置）时自动重建一次，避免卡在无法诊断的 git 报错上。
     */
    private static function ensureRepo(string $source, bool $fetch = true): string
    {
        $repo = Settings::repoDir($source);
        $url  = self::resolveSource($source)['url'];

        if (!is_dir($repo . '/.git')) {
            self::createRepo($repo, $url, $source);

            return $repo;
        }

        if ($fetch) {
            [$code, , $err] = GitClient::run(['fetch', '--quiet', '--tags', '--force', 'origin'], $repo);
            if ($code !== 0) {
                // 目录还在但结构已坏（例如手动删了一半）→ 重建后再用
                self::createRepo($repo, $url, $source);
            }
        }

        return $repo;
    }

    /** 清空并重新 clone 缓存仓库 */
    private static function createRepo(string $repo, string $remote, string $source): void
    {
        Report::rmdir($repo);
        if (is_dir($repo . '/.git')) {
            throw new ApiException('缓存目录无法清理，请手动删除后重试：' . $repo, ErrorCode::INTERNAL_ERROR);
        }

        @mkdir(dirname($repo), 0755, true);

        [$code, , $err] = GitClient::run(['clone', '--quiet', $remote, $repo]);
        if ($code !== 0) {
            throw new ApiException(
                '拉取上游仓库失败：' . self::maskCredentials(trim($err ?: 'clone 退出码 ' . $code))
                    . Credentials::authHint($err, $source) . Credentials::selfCheck($remote),
                ErrorCode::INTERNAL_ERROR
            );
        }
    }

    /**
     * 上游提交记录（`from..to`），实现见 `Upgrade\GitClient::commits()`。
     *
     * @return array<int,array{hash:string,short:string,author:string,date:string,message:string}>
     */
    public static function commits(string $repo, string $from, string $to, int $limit = 100): array
    {
        return GitClient::commits($repo, $from, $to, $limit);
    }

    /**
     * 文件行数统计（`from..to`），实现见 `Upgrade\GitClient::diffStat()`。
     *
     * @return array<string,array{added:int,deleted:int,binary:bool}>
     */
    public static function diffStat(string $repo, string $from, string $to): array
    {
        return GitClient::diffStat($repo, $from, $to);
    }

    // ---------------------------------------------------------------------
    // 对外动作
    // ---------------------------------------------------------------------

    /**
     * 当前运行环境与是否允许在线升级（页面用它渲染提醒，接口/命令用它拦截）。
     *
     * 两道门槛都过才允许：目录自检确认是本地开发环境 **且** 总开关开启。
     * `blocked_by` 说明是哪一道没过 —— 页面对两者的提示完全不同（一个是"怎么打开"，
     * 一个是"线上禁止使用"），不能混着说。
     *
     * @return array{key:string,allowed:bool,blocked_by:string,reason:string,marker:string}
     */
    public static function environment(): array
    {
        $blockedBy = Environment::blockedBy('upgrade');

        // 非开发环境是硬拦截，与总开关无关，优先报
        if ($blockedBy === 'environment') {
            // 两种成因要给不同提示：一种能改（补齐目录），一种只能运维解除（APP_ENV 显式声明）
            $missing = Environment::missingMarkers();
            $why     = $missing === []
                ? 'APP_ENV=production 已显式按线上环境处理'
                : '缺少开发布局特征 ' . implode('、', $missing);

            return [
                'key'        => 'production',
                'allowed'    => false,
                'blocked_by' => 'environment',
                'reason'     => '当前不是本地开发环境（' . $why . '），已禁止在线升级',
                'marker'     => Environment::DEV_MARKER,
            ];
        }

        if ($blockedBy === 'switch') {
            return [
                'key'        => 'dev',
                'allowed'    => false,
                'blocked_by' => 'switch',
                'reason'     => '上游同步已关闭（plugin.cccms.upgrade.enable = false）',
                'marker'     => Environment::DEV_MARKER,
            ];
        }

        return [
            'key'        => 'dev',
            'allowed'    => true,
            'blocked_by' => '',
            'reason'     => '',
            'marker'     => Environment::DEV_MARKER,
        ];
    }

    /** 对外动作的统一守卫：总开关关闭、或不在本地开发环境时一律拒绝 */
    private static function assertEnabled(): void
    {
        $env = self::environment();
        if (!$env['allowed']) {
            throw new ApiException($env['reason'], ErrorCode::NO_PERMISSION);
        }
    }

    /**
     * 建立基线：记录「当前代码基于的上游版本」。
     *
     * 首次使用必须走这一步，同时回答「我相对上游改了哪些文件」。
     *
     * @return array<string,mixed>
     */
    public static function init(?string $ref = null, bool $fetch = true, ?string $source = null): array
    {
        self::assertEnabled();

        $setting = self::settings();
        $src     = self::resolveSource($source);
        $ref     = $ref ?: (string)$setting['base'];
        $repo    = self::ensureRepo($src['key'], $fetch);

        // 上游还没打该 tag 时回退到跟踪分支：否则首次使用会因为「版本不存在」直接卡住
        $fallback = '';
        try {
            $commit = GitClient::checkout($repo, $ref);
        } catch (ApiException $e) {
            $track = (string)$setting['track'];
            if ($ref === $track) {
                throw $e;
            }
            $commit   = GitClient::checkout($repo, $track);
            $fallback = $ref;
            $ref      = $track;
        }

        $files = Manifest::upstreamFiles($repo);

        $modified = [];
        $missing  = [];
        foreach ($files as $path => $digest) {
            $local = self::digestFile(self::path($path));
            if ($local === null) {
                $missing[] = $path;
            } elseif ($local !== $digest) {
                $modified[] = $path;
            }
        }

        $localOnly = [];
        foreach (self::scanLocal() as $path => $digest) {
            if (!isset($files[$path])) {
                $localOnly[] = $path;
            }
        }

        StateStore::saveState([
            'base'        => $ref,
            'base_commit' => $commit,
            'source'      => $src['key'],
            'synced_at'   => date('Y-m-d H:i:s'),
            'files'       => $files,
        ]);

        return [
            'source'    => $src,
            'ref'       => $ref,
            'commit'    => $commit,
            'fallback'  => $fallback,
            'total'     => count($files),
            'modified'  => $modified,
            'missing'   => $missing,
            'localOnly' => $localOnly,
        ];
    }

}
