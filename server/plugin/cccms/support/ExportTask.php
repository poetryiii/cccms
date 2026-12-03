<?php

declare(strict_types=1);

namespace plugin\cccms\support;

use plugin\cccms\app\logic\LogLogic;
use support\Log;
use think\facade\Db;
use Throwable;
use Webman\Http\Response;

/**
 * 异步导出任务（P2-7）。
 *
 * ## 为什么异步
 *
 * 导出接口原本**同步**返回文件流，响应时间随数据量线性增长；前端 axios 超时 15s，
 * 大表导出（如 10 万行操作日志）会直接超时。改成「超阈值转后台任务」后，请求只负责
 * 落一条待处理记录就返回，实际生成由 `ExportTaskConsumer` 定时任务消费，
 * 在线请求不再被导出拖住。
 *
 * ## 职责边界
 *
 * - 本类只管**任务表 + 归档文件 + 状态机**，不管「怎么把数据变成 CSV」——那由
 *   `type` 分发给对应 Logic（`LogLogic::exportToFile`），各自用流式 keyset 分页写文件；
 * - 归档文件落在 `runtime/exports/`（**不进 `public/storage`**）：导出内容可能含敏感
 *   日志，绝不能放进无需鉴权的静态目录。下载必须走 `download()`（校验归属）。
 * - 任务按 `user_id` 归属，不参与数据权限作用域（导出的可见性由发起导出时的
 *   `filtered()` 作用域固化在参数里，消费时同一条作用域查询重新执行）。
 */
final class ExportTask
{
    public const STATUS_PENDING = 0;
    public const STATUS_RUNNING = 1;
    public const STATUS_DONE    = 2;
    public const STATUS_FAILED  = 3;
    public const STATUS_EXPIRED = 4;

    private const TABLE = 'export_task';

    /** 归档目录（相对 runtime） */
    private const DIR = 'exports';

    /** 单次消费最多处理的任务数（避免一次 tick 干太久） */
    private const BATCH = 10;

    /**
     * 投递导出任务前要求的最小磁盘余量（MB）。
     *
     * 归档文件写在 `runtime/exports`，与日志、会话、分片临时文件**同一个分区**：
     * 导出把分区写满会连带把日志与上传一起打挂，而且那时用户拿到的是一堆语焉不详的失败。
     * 512MB ≈ 一个几十万行 CSV 的量级，低于它就该先清归档再导。
     */
    private const MIN_FREE_MB = 512;

    /** 归档文件默认保留分钟数（可用 `export.keep_minutes` 覆盖） */
    public const DEFAULT_KEEP_MINUTES = 60;

    /** running 状态超过该分钟数即判定「生成进程已中断」 */
    public const DEFAULT_STALE_MINUTES = 30;

    /**
     * 落一条待处理任务。
     *
     * `$params` 是**发起导出时的筛选参数**（含数据权限作用域所依据的当前用户上下文，
     * 但注意：作用域在消费时按「消费进程的上下文」重新执行，因此消费进程里必须能还原出
     * 相同的用户 —— 这里把 `user_id` 一并存下，消费时由 `LogLogic::exportToFile` 走
     * 同一份 `filtered()`；实际作用域来源见 LogLogic 的实现）。
     *
     * @param array<string,mixed> $params
     */
    public static function create(string $type, array $params, int $userId): int
    {
        self::assertDiskSpace();

        return (int)Db::name(self::TABLE)->insertGetId([
            'type'        => $type,
            'user_id'     => $userId,
            'params'      => (string)json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'status'      => self::STATUS_PENDING,
            'create_time' => date('Y-m-d H:i:s'),
            'update_time' => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * 磁盘余量闸：低于阈值时**拒绝投递**导出任务。
     *
     * 放在投递侧而不是生成侧：让用户当场看到「磁盘不足」，而不是等几分钟后拿到一个失败任务。
     * 探测不到余量时（部分容器 / 网络盘上 `disk_free_space` 返回 false）**放行** ——
     * 不能因为探不到就把导出功能整体关死。
     */
    private static function assertDiskSpace(): void
    {
        $free = @disk_free_space(runtime_path());
        if (!is_float($free) || $free <= 0) {
            return;
        }

        $need = self::MIN_FREE_MB * 1048576;
        if ($free >= $need) {
            return;
        }

        throw new ApiException(
            I18n::t('export.no_disk_space', ['mb' => self::MIN_FREE_MB]),
            ErrorCode::SERVICE_UNAVAILABLE
        );
    }

    /**
     * 回收僵死任务：`running` 只有在生成成功后才会被推进，进程被 kill / 重启时
     * 没人再改它，任务会永久停在「导出中」，前端角标也永远不消失。
     *
     * 判定依据是 `update_time`（认领时写入），超过阈值即视为执行进程已中断。
     *
     * @return int 回收条数
     */
    public static function reconcileStale(int $staleMinutes = self::DEFAULT_STALE_MINUTES): int
    {
        $before = date('Y-m-d H:i:s', time() - max(1, $staleMinutes) * 60);

        return (int)Db::name(self::TABLE)
            ->where('status', self::STATUS_RUNNING)
            ->where('update_time', '<', $before)
            ->update([
                'status'      => self::STATUS_FAILED,
                'error'       => '执行超时（生成进程已中断）',
                'update_time' => date('Y-m-d H:i:s'),
            ]);
    }

    /**
     * 执行指定的导出任务（供作业处理器 `ExportJob` 调用）。
     *
     * 返回 false 表示**没有被本消费者处理**（已被别人认领 / 状态不是待处理），
     * 这不算失败，调用方不应据此重试。
     *
     * 生成失败时**抛异常**，而不是像 `runOne()` 那样就地定死成「失败」：作业框架要能
     * 按退避重试，一次磁盘/数据库抖动不该让这份导出永久拿不到。抛之前先把状态放回
     * 待处理，否则下一次重试会因「状态不是待处理」直接返回 false；若次数用尽仍是失败，
     * cron 与「下载时补生成」两条兜底路径照样能接手。
     */
    public static function run(int $id): bool
    {
        if (!self::claim($id)) {
            return false;
        }

        try {
            self::execute($id);
        } catch (Throwable $e) {
            self::abort($id, $e->getMessage(), self::STATUS_PENDING);
            Log::error('export task ' . $id . ' failed, requeued: ' . $e->getMessage());

            throw $e;
        }

        return true;
    }

    /**
     * 消费一批待处理任务（供定时任务调用），返回处理数。
     */
    public static function consume(): int
    {
        self::reconcileStale();

        $pending = Db::name(self::TABLE)
            ->where('status', self::STATUS_PENDING)
            ->order('id', 'asc')
            ->limit(self::BATCH)
            ->select()->toArray();

        $processed = 0;
        foreach ($pending as $task) {
            if (self::runOne((int)$task['id'])) {
                $processed++;
            }
        }

        return $processed;
    }

    /**
     * 本人任务列表（最新在前，封顶 100 条）
     *
     * @return array<string, mixed>
     */
    public static function list(int $userId): array
    {
        return Db::name(self::TABLE)
            ->where('user_id', $userId)
            ->order('id', 'desc')
            ->limit(100)
            ->select()->toArray();
    }

    /** 下载归档文件（校验归属 + 状态 + 文件仍存在） */
    public static function download(int $id, int $userId): Response
    {
        $task = Db::name(self::TABLE)->where('id', $id)->where('user_id', $userId)->find();
        if (!$task) {
            throw new ApiException(I18n::t('export.task_not_found'), ErrorCode::NOT_FOUND);
        }

        // 兜底：webman 的自定义进程（定时调度）仅在 Linux/macOS 启动，Windows 上
        // `ExportTaskConsumer` 根本不跑，待处理任务会永远卡在 pending。这里在下载时
        // 同步补生成一次，保证任何环境都能拿到文件；Linux 生产下任务早已被 cron 消费，
        // 走到这个分支的概率极低（仅「刚导出就立刻点下载」）。
        if ((int)$task['status'] === self::STATUS_PENDING) {
            self::runOne($id);
            $task = Db::name(self::TABLE)->where('id', $id)->find();
        }

        // 同一兜底思路覆盖「生成到一半进程被 kill」：running 不会自行推进，
        // Windows 上没有定时消费进程，只能靠这里回收，否则永远拿不到 409 之外的反馈。
        if ((int)$task['status'] === self::STATUS_RUNNING) {
            self::reconcileStale();
            $task = Db::name(self::TABLE)->where('id', $id)->find();
        }

        if ((int)$task['status'] !== self::STATUS_DONE) {
            throw new ApiException(I18n::t('export.task_not_ready'), ErrorCode::CONFLICT);
        }

        $full = self::path((string)$task['file_path']);
        if (!is_file($full)) {
            // 文件被外部删除（如运维清理）而状态仍是「完成」：就地纠正为「已过期」，
            // 让前端抽屉显示一致，而不是「完成」状态下点下载才报已过期。
            Db::name(self::TABLE)->where('id', $id)->update(['status' => self::STATUS_EXPIRED]);
            throw new ApiException(I18n::t('export.task_expired'), ErrorCode::NOT_FOUND);
        }

        // 不能用 `Response::download()`：它只写 `filename="操作日志.csv"`，非 ASCII 文件名
        // 在浏览器里会乱码。统一走 `Download::disposition()`（ASCII 兜底名 + RFC 5987）。
        $response = new Response();
        $response->withFile($full);
        $response->withHeaders(['Content-Disposition' => Download::disposition((string)$task['file_name'])]);

        return $response;
    }

    /**
     * 重试失败的任务：用原筛选参数重新入队一条新任务。
     *
     * 刻意**不改原任务的状态**：失败记录连错误信息一起留在历史里，
     * 重试产生的新任务独立排队 —— 下载中心能看到两条，因果清楚；
     * 也避免「重试又失败」时把上一次的错误信息覆盖掉。
     *
     * @return int 新任务 id
     */
    public static function retry(int $id, int $userId): int
    {
        $task = Db::name(self::TABLE)->where('id', $id)->where('user_id', $userId)->find();
        if (!$task) {
            throw new ApiException(I18n::t('export.task_not_found'), ErrorCode::NOT_FOUND);
        }
        if ((int)$task['status'] !== self::STATUS_FAILED) {
            throw new ApiException(I18n::t('export.retry_only_failed'), ErrorCode::CONFLICT);
        }

        $params = json_decode((string)($task['params'] ?? '{}'), true);

        return self::create((string)$task['type'], is_array($params) ? $params : [], $userId);
    }

    /**
     * 清理过期归档文件：把「完成且早于保留期」的任务文件删掉、状态置为已过期。
     */
    public static function cleanup(int $minutes): int
    {
        // 下限 1 分钟：配置项被填成 0 / 负数时会把「全部已完成导出」一次性清空
        $minutes = max(1, $minutes);
        $before  = date('Y-m-d H:i:s', time() - $minutes * 60);
        // 按**完成时间**（update_time 随状态变更刷新）而不是创建时间判定：
        // 排队很久或靠 download() 补生成的任务，刚生成就会因为「创建得早」被立刻删掉
        $done = Db::name(self::TABLE)
            ->where('status', self::STATUS_DONE)
            ->where('update_time', '<', $before)
            ->field('id,file_path')
            ->select()->toArray();

        $expiredIds = [];
        foreach ($done as $task) {
            self::removeFile(self::path((string)$task['file_path']));
            $expiredIds[] = (int)$task['id'];
        }

        if ($expiredIds === []) {
            return 0;
        }

        // 一条 UPDATE 代替逐行改状态：清理是定时任务，积压时逐行往返会拖住整个 tick
        Db::name(self::TABLE)->whereIn('id', $expiredIds)->update(['status' => self::STATUS_EXPIRED]);

        return count($expiredIds);
    }

    // ------------------------------------------------------------------
    // 内部
    // ------------------------------------------------------------------

    /**
     * 删除导出文件（失败不静默）。
     *
     * 原先用 `@unlink` 吞掉失败，后果是过期的导出文件永远留在磁盘上、越攒越多，
     * 而日志里没有任何痕迹 —— 等磁盘告警时已经不知道是谁留下的。
     */
    private static function removeFile(string $path): void
    {
        if ($path === '' || !is_file($path)) {
            return;
        }

        if (!unlink($path)) {
            Log::warning('export file unlink failed: ' . $path);
        }
    }

    /** 执行一个任务（返回是否真的处理了它：抢占失败时不算） */
    private static function runOne(int $id): bool
    {
        if (!self::claim($id)) {
            return false;
        }

        try {
            self::execute($id);
        } catch (Throwable $e) {
            // cron 消费路径没有重试语义：就地定格为「失败」，错误留在任务表里给人看
            self::abort($id, $e->getMessage(), self::STATUS_FAILED);
            Log::error('export task ' . $id . ' failed: ' . $e->getMessage());
        }

        return true;
    }

    /**
     * 认领任务：把 pending 改成 running。
     *
     * 并发下多个消费者只会有一个成功（update 只命中 1 行），其余拿到 false 直接跳过。
     */
    private static function claim(int $id): bool
    {
        $claimed = Db::name(self::TABLE)
            ->where('id', $id)
            ->where('status', self::STATUS_PENDING)
            ->update(['status' => self::STATUS_RUNNING, 'update_time' => date('Y-m-d H:i:s')]);

        return $claimed === 1;
    }

    /**
     * 执行**已完成认领**的任务：生成文件并把状态置为「完成」。
     *
     * 任何异常都原样抛出，由调用方决定是「定格失败」还是「放回待处理重试」——
     * 两种落账策略只有调用方知道，这里不替它做决定。
     */
    private static function execute(int $id): void
    {
        $task   = Db::name(self::TABLE)->where('id', $id)->find();
        $params = json_decode((string)($task['params'] ?? '{}'), true);
        $params = is_array($params) ? $params : [];
        $target = self::dir() . DIRECTORY_SEPARATOR . $id . '.csv';

        try {
            $rows = self::asApplicant(
                is_array($task) ? $task : [],
                static fn (): int => self::generate((string)$task['type'], $params, $target)
            );
        } catch (Throwable $e) {
            // 半成品文件必须删掉：留着会让「下载」拿到一个内容残缺却状态未知的文件
            self::removeFile($target);

            throw $e;
        }

        Db::name(self::TABLE)->where('id', $id)->update([
            'status'      => self::STATUS_DONE,
            'total_rows'  => $rows,
            'file_path'   => self::DIR . '/' . $id . '.csv',
            'file_name'   => self::fileName((string)$task['type']),
            'error'       => '',
            'update_time' => date('Y-m-d H:i:s'),
        ]);
    }

    /** 失败落账：把错误写进任务表并置为指定状态（`失败` 或 回退 `待处理`） */
    private static function abort(int $id, string $error, int $status): void
    {
        Db::name(self::TABLE)->where('id', $id)->update([
            'status'      => $status,
            'error'       => mb_substr($error, 0, 255),
            'update_time' => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * 以任务发起者的身份执行生成。
     *
     * 消费跑在队列/定时任务进程里，没有 `request()->user`，作用域会「查不到身份就放行」，
     * 导出的就是全量数据。这里用落库时的 `user_id` 重建上下文，让数据范围与发起时一致。
     *
     * 发起人被删除 / 停用时直接失败，不回退到无身份：失败能从任务表看到原因并重试，
     * 静默提权不会有人发现。
     *
     * @param array<string,mixed> $task
     */
    private static function asApplicant(array $task, callable $fn): mixed
    {
        $userId = (int)($task['user_id'] ?? 0);

        $user = $userId > 0 ? AuthService::buildContext($userId) : null;

        if ($userId > 0 && $user === null) {
            throw new ApiException(I18n::t('export.applicant_missing'), ErrorCode::CONFLICT);
        }

        return DataScope::runAs($user, $fn);
    }

    /**
     * 按类型分发到具体生成器，返回行数
     *
     * @param array<string, mixed> $params
     */
    private static function generate(string $type, array $params, string $target): int
    {
        return match ($type) {
            'log' => LogLogic::exportToFile($target, $params),
            default => throw new ApiException(I18n::t('export.unknown_type'), ErrorCode::BUSINESS_FAILED),
        };
    }

    private static function fileName(string $type): string
    {
        return match ($type) {
            'log' => '操作日志.csv',
            default => 'export.csv',
        };
    }

    /** 归档根目录（绝对路径） */
    private static function dir(): string
    {
        $dir = self::baseDir() . DIRECTORY_SEPARATOR . self::DIR;
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new ApiException('无法创建导出目录', ErrorCode::INTERNAL_ERROR);
        }

        return $dir;
    }

    /** runtime 目录绝对路径 */
    private static function baseDir(): string
    {
        return base_path() . DIRECTORY_SEPARATOR . 'runtime';
    }

    /** 相对路径 → 绝对路径（防穿越：只允许 `exports/` 下） */
    private static function path(string $relative): string
    {
        $base = self::baseDir() . DIRECTORY_SEPARATOR;
        $full = $base . str_replace(['..', '\\'], ['', '/'], $relative);
        if (!str_starts_with($full, $base . self::DIR)) {
            return '';
        }

        return $full;
    }
}
