<?php

declare(strict_types=1);

namespace plugin\cccms\support;

use Throwable;
use plugin\cccms\support\Upgrade\Credentials;
use plugin\cccms\support\Upgrade\GitClient;
use plugin\cccms\support\Upgrade\Manifest;
use plugin\cccms\support\Upgrade\Report;
use plugin\cccms\support\Upgrade\Settings;
use plugin\cccms\support\Upgrade\StateStore;

/**
 * 升级器：生成计划、按计划应用、查询状态。
 *
 * 计划先落盘再执行：执行到一半失败时，重跑能从计划恢复，
 * 而不是「已经改过的表又改一次」。
 *
 * 由 `Upgrader` 组合。
 */
trait UpgraderPlanTrait
{
    /**
     * 生成同步计划（只读，不写任何文件）。
     *
     * @param  string|null $ref    目标版本（分支 / tag / commit），null 用配置的 track
     * @param  bool        $fetch  是否联网刷新上游仓库
     * @param  string|null $source 同步源 key，null 用默认源
     * @return array<string,mixed>
     */
    public static function plan(?string $ref = null, bool $fetch = true, ?string $source = null): array
    {
        self::assertEnabled();

        $state = self::state();
        if ($state === []) {
            throw new ApiException('尚未建立基线，请先在后台「系统设置 → 自动升级」里初始化', ErrorCode::INTERNAL_ERROR);
        }

        $src     = self::resolveSource($source);
        $ref     = $ref ?: (string)self::settings()['track'];
        $repo    = self::ensureRepo($src['key'], $fetch);
        $commit  = GitClient::checkout($repo, $ref);
        $remote  = Manifest::upstreamFiles($repo);
        $base    = (array)($state['files'] ?? []);
        $baseRef = (string)($state['base'] ?? '');

        $items = [];
        foreach ($remote as $path => $digest) {
            $local = self::digestFile(self::path($path));

            if ($local === null) {
                // 基线里也没有 → 上游新增；基线里有 → 是本地主动删除，不能写回（否则重命名会被复活）
                $items[$path] = isset($base[$path]) ? self::DELETED : self::NEW;
            } elseif ($local === $digest) {
                $items[$path] = self::SAME;
            } elseif (!isset($base[$path])) {
                // 上游新增的路径，本地恰好已有同名文件（多半是下游自建）→ 不能覆盖
                $items[$path] = self::CONFLICT;
            } elseif ($local === $base[$path]) {
                $items[$path] = self::SAFE;
            } elseif ($digest === $base[$path]) {
                $items[$path] = self::LOCAL;
            } else {
                $items[$path] = self::CONFLICT;
            }
        }

        // 基线里有、上游新版没有 → 上游移除了该文件
        foreach ($base as $path => $digest) {
            if (isset($remote[$path])) {
                continue;
            }
            $local = self::digestFile(self::path($path));
            if ($local === null) {
                continue; // 本地也删了，无需处理
            }
            $items[$path] = $local === $digest ? self::REMOVED : self::LOCAL;
        }

        // 上游从基线到目标的变化：提交记录 + 每文件行数
        // 基线优先用状态里记下的 commit（精确），退化时才用符号 ref。
        // 统一以解析后的 commit 作区间端点：基线若记的是分支名（如 main），
        // 直接用 ref 名会被 git 解析成本地陈旧分支，比对结果随之失真。
        $baseCommit = (string)($state['base_commit'] ?? '');
        $from       = GitClient::resolveCommit($repo, $baseCommit) !== '' ? $baseCommit : GitClient::freshRef($repo, $baseRef);
        $stats      = self::diffStat($repo, $from, $commit);
        $commits    = self::commits($repo, $from, $commit);

        $files  = [];
        $added  = 0;
        $deleted = 0;
        foreach (self::ORDER as $kind) {
            foreach ($items as $path => $itemKind) {
                if ($itemKind !== $kind || $kind === self::SAME) {
                    continue;
                }
                $stat = $stats[$path] ?? ['added' => 0, 'deleted' => 0, 'binary' => false];
                $added   += $stat['added'];
                $deleted += $stat['deleted'];

                $files[] = [
                    'path'       => $path,
                    'kind'       => $kind,
                    'kind_label' => self::LABELS[$kind],
                    'added'      => $stat['added'],
                    'deleted'    => $stat['deleted'],
                    'binary'     => (bool)$stat['binary'],
                ];
            }
        }

        return [
            'source'      => $src,
            'source_key'  => $src['key'],
            'repo'        => $repo,
            'ref'         => $ref,
            'commit'      => $commit,
            'base'        => $baseRef,
            'base_commit' => GitClient::resolveCommit($repo, $from),
            'items'       => $items,
            'files'       => $files,
            'summary'     => self::summarize($items),
            'commits'     => $commits,
            'lines'       => ['added' => $added, 'deleted' => $deleted],
            'localOnly'   => Report::localOnly($remote, $base),
            'modified'    => array_keys(array_filter(
                $items,
                static fn (string $kind): bool => $kind === self::LOCAL
            )),
        ];
    }

    /**
     * 执行计划：写入 / 覆盖 / 删除，并更新基线。
     *
     * `$force` 覆盖「两边都改过」的冲突文件；`$prune` 删除「上游已移除且本地未改」的文件；
     * `$forceAll` 是**最强档**：在 `$force` + `$prune` 之上，连「纯本地定制」(`local`) 也覆盖、
     * 「本地删掉的」(`deleted`) 也恢复 —— 适合「下游落后太多，直接整体对齐上游」的场景。
     * 所有覆盖 / 删除都会先按原相对路径备份。
     *
     * @param  array<string,mixed> $plan  plan() 的返回值
     * @return array{written:int,removed:int,backed:int,skipped:array<int,string>,backupDir:string,report:string}
     */
    public static function apply(array $plan, bool $force = false, bool $prune = false, bool $forceAll = false): array
    {
        // 与 plan()/init() 同一道环境闸：否则一个从别处拼出来的 plan 数组就能绕过
        // 「生产环境默认禁用同步」这条配置。
        self::assertEnabled();

        $repo   = (string)($plan['repo'] ?? '');
        if ($repo === '' || !is_dir($repo)) {
            throw new ApiException('同步计划已失效，请重新检查更新', ErrorCode::INTERNAL_ERROR);
        }

        // 同一时刻只允许一个 apply：两个请求同时写同一批文件，基线会互相覆盖，
        // 出问题后连"哪一次覆盖了什么"都说不清。
        $lock = self::acquireApplyLock();

        try {
            $backup = Settings::backupDir() . '/' . date('YmdHis');
            $items  = (array)($plan['items'] ?? []);

            $written = 0;
            $removed = 0;
            $backed  = 0;
            $skipped = [];

            foreach ($items as $path => $kind) {
                $absolute = self::path($path);

                $overwrite = $kind === self::SAFE
                    || $kind === self::NEW
                    || ($kind === self::CONFLICT && ($force || $forceAll))
                    || ($kind === self::LOCAL && $forceAll)
                    || ($kind === self::DELETED && $forceAll);

                if ($overwrite) {
                    // backup() 失败会抛异常并中止整个同步 —— 绝不在无备份的情况下覆盖
                    $backed += Report::backup($absolute, $backup, $path) ? 1 : 0;
                    Report::copy($repo . '/' . $path, $absolute);
                    $written++;
                    continue;
                }

                if ($kind === self::REMOVED) {
                    if (!$prune && !$forceAll) {
                        $skipped[] = $path;
                        continue;
                    }
                    $backed += Report::backup($absolute, $backup, $path) ? 1 : 0;
                    if (!@unlink($absolute) && is_file($absolute)) {
                        throw new ApiException(
                            "删除失败，已中止本次同步：{$path}",
                            ErrorCode::INTERNAL_ERROR
                        );
                    }
                    $removed++;
                }
            }

            $report = Report::writeReport($backup, $plan, $written, $removed, $backed, $skipped);

            // 基线推进到目标版本：已覆盖的文件下次即视为「未改动」，
            // 未覆盖的冲突文件仍保留本地内容，下次依旧会被识别成「本地已改」
            StateStore::saveState([
                'base'        => (string)($plan['ref'] ?? ''),
                'base_commit' => (string)($plan['commit'] ?? ''),
                'source'      => (string)($plan['source_key'] ?? ''),
                'synced_at'   => date('Y-m-d H:i:s'),
                'files'       => Manifest::upstreamFiles($repo),
            ]);

            return [
                'written'   => $written,
                'removed'   => $removed,
                'backed'    => $backed,
                'skipped'   => $skipped,
                'backupDir' => $backed > 0 ? $backup : '',
                'report'    => $report,
            ];
        } finally {
            self::releaseApplyLock($lock);
        }
    }

    /**
     * apply 互斥锁：拿不到说明另一台/另一个请求正在写同一批文件。
     *
     * 用 `flock` 而不是 Redis：进程崩掉时操作系统会自动释放，不会留下死锁。
     *
     * @return resource
     */
    private static function acquireApplyLock()
    {
        $dir = Settings::backupDir();
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new ApiException('备份目录不可用，已中止同步', ErrorCode::INTERNAL_ERROR);
        }

        $handle = @fopen($dir . '/.apply.lock', 'c');
        if ($handle === false) {
            throw new ApiException('无法创建同步锁文件，已中止同步', ErrorCode::INTERNAL_ERROR);
        }

        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            throw new ApiException('已有同步任务在执行，请稍后再试', ErrorCode::CONFLICT);
        }

        return $handle;
    }

    /** @param resource $handle */
    private static function releaseApplyLock($handle): void
    {
        if (is_resource($handle)) {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * 监控 / 页面用的只读状态：任何异常都转成「不可用」而不是抛出。
     *
     * @return array<string,mixed>
     */
    public static function status(?string $source = null, ?string $ref = null): array
    {
        $environment = self::environment();

        $result = [
            // 「能不能用」以环境闸为准：开关未配置时它是 null，不能直接当 false 用
            'enabled'     => $environment['allowed'],
            'environment' => $environment,
            'initialized' => false,
            'ok'          => false,
            'message'     => '',
            'ref'         => '',
            'base'        => '',
            'summary'     => [],
            'conflicts'   => [],
        ];

        if (!$result['enabled']) {
            $result['message'] = $environment['reason'] !== '' ? $environment['reason'] : '上游同步已关闭';

            return $result;
        }

        try {
            if (!self::gitAvailable()) {
                $result['message'] = '未检测到 git 可执行文件';

                return $result;
            }

            if (!self::initialized()) {
                $result['message'] = '尚未建立基线';

                return $result;
            }

            $plan = self::plan($ref, true, $source);
            $result['initialized'] = true;
            $result['ok']          = true;
            $result['ref']         = (string)$plan['ref'];
            $result['base']        = (string)$plan['base'];
            $result['summary']     = (array)$plan['summary'];
            $result['conflicts']   = array_keys(array_filter(
                (array)$plan['items'],
                static fn (string $kind): bool => $kind === self::CONFLICT
            ));
            $result['message']     = self::summarizeText($plan);

            return $result;
        } catch (Throwable $e) {
            $result['message'] = '检查失败：' . $e->getMessage();

            return $result;
        }
    }

    /**
     * 远端可用版本（tag）列表。
     *
     * @return array<int,string>
     */
    public static function remoteTags(?string $source = null): array
    {
        self::assertEnabled();

        $url = self::resolveSource($source)['url'];

        [$code, $out, $err] = GitClient::run(['ls-remote', '--tags', '--refs', $url]);
        if ($code !== 0) {
            throw new ApiException(
                '读取远端版本失败：' . self::maskCredentials(trim($err))
                    . Credentials::authHint($err, $source) . Credentials::selfCheck($url),
                ErrorCode::INTERNAL_ERROR
            );
        }

        $tags = [];
        foreach (explode("\n", trim($out)) as $line) {
            if ($line === '') {
                continue;
            }
            $parts = preg_split('/\s+/', trim($line)) ?: [];
            $ref   = $parts[1] ?? '';
            if (str_starts_with($ref, 'refs/tags/')) {
                $tags[] = substr($ref, strlen('refs/tags/'));
            }
        }

        // 版本号倒序（v0.0.10 应排在 v0.0.9 前面）
        usort($tags, static fn (string $a, string $b): int => version_compare(
            ltrim($b, 'vV'),
            ltrim($a, 'vV')
        ));

        return $tags;
    }
}
