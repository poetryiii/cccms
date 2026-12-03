<?php

declare(strict_types=1);

namespace plugin\cccms\support;

use plugin\cccms\app\job\ImportJob;
use plugin\cccms\support\Import\Definition;
use plugin\cccms\support\Import\Registry;
use plugin\cccms\support\Import\Report;
use plugin\cccms\support\Import\Validator;
use think\facade\Db;
use Webman\Http\Response;
use Webman\Http\UploadFile;

/**
 * 导入任务：校验阶段落盘 → 异步执行 → 结果归档，三段都绕不开的那一份状态与文件。
 *
 * ## 为什么不再新建一张 `sys_import_task`
 *
 * 导出有 `sys_export_task`，但那是历史包袱（它比作业队列先存在）。导入没有这个包袱：
 * 一条导入 = 一条作业（`sys_job`），**任务状态、重试、死信、人工重放全部复用作业中心**，
 * 少一张表就少一套状态机、少一处并发写。任务列表也能直接在「作业队列」页看到。
 *
 * 代价是作业表不存业务字段：所以源文件与报告都按**上传令牌**归档到 `runtime/imports`，
 * 令牌写进作业 payload；查任务时从 payload 反查文件。
 *
 * ## 四个动作的边界
 *
 *   1. `store()`   上传即落盘并把令牌回给前端（校验与执行都靠它，不重复上传）；
 *   2. `push()`    投递一条作业，返回作业 ID（前端用它轮询状态、下载报告）；
 *   3. `run()`     作业里执行：重新解析同一份文件 → 再校验 → 交给业务执行器 → 写报告；
 *   4. `status()` / `download()` 只读，归属校验同 `ExportTask`。
 */
final class ImportTask
{
    /** 源文件目录（相对 `runtime/`） */
    public const SOURCE_DIR = 'imports/src';

    /** 上传令牌：32 位十六进制，会拼进文件路径，必须是白名单 */
    private const TOKEN_PATTERN = '/^[a-f0-9]{32}$/';

    /** 允许的扩展名：模板本身是 CSV，用户另存为 txt 也放行 */
    private const EXT_ALLOW = ['csv', 'txt'];

    /**
     * 保存上传文件并返回令牌。
     *
     * 校验与执行是两次请求（中间可能隔很久），文件必须落盘；放 `runtime/` 而非
     * `public/storage`：源文件里可能含敏感数据，且它只是中间产物，不需要外链。
     */
    public static function store(UploadFile $file): string
    {
        $size = (int)$file->getSize();
        if ($size <= 0) {
            throw new ApiException(I18n::t('import.file_empty'), ErrorCode::PARAM_INVALID);
        }
        if ($size > Csv::MAX_BYTES) {
            throw new ApiException(
                I18n::t('import.file_too_large', ['mb' => Csv::MAX_BYTES / 1024 / 1024]),
                ErrorCode::PARAM_INVALID
            );
        }

        $ext = strtolower((string)pathinfo((string)$file->getUploadName(), PATHINFO_EXTENSION));
        if (!in_array($ext, self::EXT_ALLOW, true)) {
            throw new ApiException(I18n::t('import.file_type_invalid'), ErrorCode::PARAM_INVALID);
        }

        $dir = runtime_path() . '/' . self::SOURCE_DIR;
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new ApiException(I18n::t('import.file_empty'), ErrorCode::SERVICE_UNAVAILABLE);
        }

        $token  = bin2hex(random_bytes(16));
        $target = $dir . '/' . $token . '.csv';

        // 上传临时文件在请求结束即回收，必须搬走；Windows 上 rename 覆盖不了已存在文件，
        // 而令牌是新的，正常不会冲突
        $source = $file->getRealPath();
        if ($source === '' || !is_file($source)) {
            throw new ApiException(I18n::t('import.file_empty'), ErrorCode::PARAM_INVALID);
        }
        if (!@rename($source, $target) && !(@copy($source, $target) && @unlink($source))) {
            throw new ApiException(I18n::t('import.file_empty'), ErrorCode::SERVICE_UNAVAILABLE);
        }

        return $token;
    }

    /**
     * 投递导入作业。
     *
     * 走 `export` 队列：它与默认队列分开进程，长任务不会堵住定时任务与终端命令；
     * 导入和导出是同一类负载（读文件 + 逐行写库，分钟级），共用一条队列比再造一个进程划算。
     *
     * @return int 作业 ID
     */
    public static function push(Definition $def, string $token): int
    {
        // 先确认源文件还在：不检就投递，只会让作业跑一次注定失败的执行
        self::sourcePath($token);

        return JobQueue::push(
            ImportJob::class,
            ['type' => $def->type, 'token' => $token],
            ['queue' => 'export', 'max_attempts' => 2, 'unique' => 'import:' . $token]
        );
    }

    /** 源文件绝对路径（令牌白名单 + 文件存在性） */
    public static function sourcePath(string $token): string
    {
        if (preg_match(self::TOKEN_PATTERN, $token) !== 1) {
            throw new ApiException(I18n::t('import.task_not_found'), ErrorCode::PARAM_INVALID);
        }

        $path = runtime_path() . '/' . self::SOURCE_DIR . '/' . $token . '.csv';
        if (!is_file($path)) {
            throw new ApiException(I18n::t('import.source_expired'), ErrorCode::NOT_FOUND);
        }

        return $path;
    }

    /**
     * 作业里的执行体。
     *
     * 校验阶段与这里都会跑一遍 `Validator`：两段之间文件可能被替换（同令牌重传不会，
     * 但目录里人能改），且执行器只接受「已通过校验」的行，重新校验是唯一的保证。
     *
     * @param array<string,mixed> $payload
     * @return string 作业日志正文（同时是汇总的 JSON，人工排查时能直接看）
     */
    public static function run(array $payload): string
    {
        $type  = (string)($payload['type'] ?? '');
        $token = (string)($payload['token'] ?? '');
        if ($type === '' || $token === '') {
            throw new \InvalidArgumentException('缺少 type / token');
        }

        $def    = Registry::get($type);
        $parsed = Csv::parsePath(self::sourcePath($token));
        $result = Validator::run($def, $parsed['headers'], $parsed['rows']);

        $errors = [];
        foreach ($result['errors'] as $error) {
            $errors[] = [
                'row' => (int)$error['row'],
                'column' => (string)$error['label'],
                'value' => (string)$error['value'],
                'message' => (string)$error['message'],
            ];
        }

        $exec = ['success' => 0, 'skip' => 0, 'failed' => []];
        if ($result['rows'] !== []) {
            $handler = new ($def->handlerClass())();
            $exec    = $handler->execute($result['rows']);
        }

        foreach ($exec['failed'] as $failure) {
            $errors[] = [
                'row' => (int)($failure['row'] ?? 0),
                'column' => (string)($failure['column'] ?? '—'),
                'value' => (string)($failure['value'] ?? ''),
                'message' => (string)($failure['message'] ?? ''),
            ];
        }

        $summary = [
            'type' => $type,
            'total' => (int)$result['total'],
            'valid' => count($result['rows']),
            'success' => (int)$exec['success'],
            'skip' => (int)$exec['skip'],
            'rejected' => count($result['errors']),
            'failed' => count($errors),
        ];

        Report::write($token, $summary, $errors);

        return (string)json_encode($summary, JSON_UNESCAPED_UNICODE);
    }

    /**
     * 任务状态。
     *
     * @return array<string,mixed>
     */
    public static function status(int $id, int $userId): array
    {
        $job = self::find($id, $userId);

        return [
            'id' => $id,
            'state' => self::stateOf((int)$job['status']),
            'attempts' => (int)$job['attempts'],
            'max_attempts' => (int)$job['max_attempts'],
            'error' => (string)($job['last_error'] ?? ''),
            'create_time' => (string)($job['create_time'] ?? ''),
            'summary' => Report::summary((string)$job['token']),
            'has_report' => Report::exists((string)$job['token']),
        ];
    }

    /** 下载结果报告（含失败行的行号、列、值、原因） */
    public static function download(int $id, int $userId): Response
    {
        $job = self::find($id, $userId);

        return Report::download((string)$job['token'], 'import-result');
    }

    /**
     * 取本人（或超管）的一条导入作业。
     *
     * 归属信息在 payload 里（`_user_id` 由 `JobQueue::push()` 注入），作业表没有单独的
     * 发起人列 —— 所以这里按 JSON 里的快照比对，而不是再加一列冗余。
     *
     * @return array<string,mixed>
     */
    private static function find(int $id, int $userId): array
    {
        $row = Db::name(JobQueue::TABLE)
            ->where('id', $id)
            ->where('target', ImportJob::class)
            ->find();
        if (!$row) {
            throw new ApiException(I18n::t('import.task_not_found'), ErrorCode::NOT_FOUND);
        }

        $payload = json_decode((string)($row['payload'] ?? '{}'), true);
        $payload = is_array($payload) ? $payload : [];
        $owner   = (int)($payload['_user_id'] ?? 0);

        $isSuper = DataScope::currentUser()?->isSuperAdmin() ?? false;
        if ($owner !== $userId && !$isSuper) {
            throw new ApiException(I18n::t('import.task_not_found'), ErrorCode::NO_PERMISSION);
        }

        $row['token'] = (string)($payload['token'] ?? '');

        return $row;
    }

    private static function stateOf(int $status): string
    {
        return match ($status) {
            JobQueue::STATUS_PENDING => 'pending',
            JobQueue::STATUS_RUNNING => 'running',
            JobQueue::STATUS_DONE => 'done',
            JobQueue::STATUS_RETRY => 'retry',
            default => 'dead',
        };
    }

    /**
     * 清理过期源文件（由定时任务调用）：报告留着，源文件是中间产物，7 天后没有价值。
     *
     * @return int 删除的文件数
     */
    public static function cleanupSources(int $minutes): int
    {
        $dir = runtime_path() . '/' . self::SOURCE_DIR;
        if (!is_dir($dir)) {
            return 0;
        }

        $before = time() - max(1, $minutes) * 60;
        $count  = 0;
        foreach (glob($dir . '/*.csv') ?: [] as $file) {
            $mtime = @filemtime($file);
            if ($mtime !== false && $mtime < $before && @unlink($file)) {
                $count++;
            }
        }

        return $count;
    }
}
