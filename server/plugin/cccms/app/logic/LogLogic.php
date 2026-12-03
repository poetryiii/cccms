<?php

declare(strict_types=1);

namespace plugin\cccms\app\logic;

use plugin\cccms\support\ErrorCode;
use plugin\cccms\app\job\ExportJob;
use plugin\cccms\app\model\OperationLog;
use plugin\cccms\support\ApiException;
use plugin\cccms\support\ClientIp;
use plugin\cccms\support\Csv;
use plugin\cccms\support\CursorPage;
use plugin\cccms\support\ExportGuard;
use plugin\cccms\support\ExportTask;
use plugin\cccms\support\FilterInput;
use plugin\cccms\support\I18n;
use plugin\cccms\support\JobQueue;
use plugin\cccms\support\LogChain;
use plugin\cccms\support\PageInput;
use plugin\cccms\support\PageQuery;
use plugin\cccms\support\SortInput;
use support\Log;
use think\facade\Db;
use Throwable;

/**
 * 日志逻辑：操作日志与登录日志统一存 `sys_log`，登录记录固定 `path=/auth/login`
 * （中间件不记该路径，二者天然互斥），页面按「请求路径」筛选即可。
 *
 * 查询统一走 `OperationLog` 模型：它**参与**数据权限（仅本人 = 自己的日志、
 * 本部门 = 可见部门成员的日志，见模型里的 `$dataScope`），所以越权数据在列表与
 * 删除/清空上都自然不可见、不可动，这里不需要额外判定。
 *
 * 日志表没有软删除列，删除即物理删除。
 */
final class LogLogic
{
    use LogTraceTrait;
    use LogAnalysisTrait;
    use LogDeviceTrait;

    /**
     * 登录记录的固定路径。
     *
     * 操作日志中间件**不记该路径**，登录记录由 `recordLogin()` 自己写，二者天然互斥；
     * 因此「筛选登录记录」只需要按这一条 path 过滤，不需要再加类型列（`type` 列已下线）。
     */
    private const LOGIN_PATH = '/auth/login';

    /** 请求链路上限：一次请求正常只有几条记录，给足余量即可 */
    private const TRACE_LIMIT = 200;

    /** 操作链路上限：一次操作（进页面并发拉数据 / 保存 + 回读）通常几条到几十条 */
    private const ACTION_LIMIT = 500;

    /** 会话轨迹单次读取条数（游标分页，前端「加载更多」） */
    private const SESSION_PAGE = 200;

    /** 会话轨迹单次上限：再大只会让首屏变慢，需要更多就继续游标 */
    private const SESSION_PAGE_MAX = 500;

    /** 列头可排序列：前端 prop => 真实列名（未登记的列回落默认排序） */
    private const SORTABLE = [
        // 日志排障只关心「多久以前」和「多慢」；标题/用户/方法/路径/IP 等不提供排序
        'cost'        => 'cost',
        'create_time' => 'create_time',
    ];

    /**
     * 列表查询不返回的重字段。
     *
     * `params` / `result` 各最长 8000 字符（见中间件 TEXT_LIMIT），一页 15 行就是几百 KB，
     * 而列表页并不展示它们 —— 详情抽屉打开时再按 id 取全文（`detail()`）。
     */
    private const LIST_HIDDEN_FIELDS = 'params,result,ua';

    /**
     * 关键字搜索的默认回看天数。
     *
     * `params` / `result` 是 text 列，`LIKE '%kw%'` 无法走索引（8.0 的全文索引对中文
     * 也不实用），不收敛时间窗就是全表扫描。用户显式给了时间范围时以用户的为准。
     */
    private const KEYWORD_DAYS = 7;

    /** 关键字最大长度：再长只会让扫描更慢，且多半是误粘贴 */
    private const KEYWORD_MAX = 100;

    /**
     * offset 分页的偏移上限（序号 83）。
     *
     * 日志是最大的一张表，`LIMIT 20000, 15` 已经要先把两万行读出来丢掉；
     * 再深就该用时间范围缩小，或者用游标（`?cursor=`）继续往下加载。
     */
    private const MAX_OFFSET = 20000;

    /** 多行关键字最多生效行数：每行一个 LIKE，行数太多会把查询拖垮 */
    private const KEYWORD_MAX_LINES = 20;

    // ------------------------------------------------------------------
    // 写入
    // ------------------------------------------------------------------

    /**
     * 记录一条登录日志（成功与失败都记）。
     *
     * 登录接口是 `#[NoLogin]`，那时还没有用户上下文，操作日志中间件拿不到操作人，
     * 所以由登录逻辑自己记；写成 `path='/auth/login'` 的 `sys_log` 记录，与操作日志同表。
     * 写日志失败**绝不影响登录本身**（吞掉异常并记 error 日志）。
     */
    public static function recordLogin(
        int $userId,
        string $username,
        bool $success,
        string $message = ''
    ): void {
        try {
            $request = function_exists('request') ? request() : null;

            // 登录链路还没有用户上下文（登录接口是 #[NoLogin]），且登录日志必须**无条件**写入
            // （含失败尝试）。原本用 `OperationLog::withoutGlobalScope()->insert()` 跳出数据权限，
            // 现在改走 `LogChain::write()`：它直接操作查询构造器，连模型层的作用域与字段规则
            // 都不经过（对审计写入更安全），同时补上链式哈希 —— 否则登录日志会成为链上的空洞，
            // 而"删掉/改掉登录失败记录"恰恰是最常见的掩盖手段。
            LogChain::write([
                'user_id'     => $userId,
                'username'    => mb_substr($username, 0, 64),
                'status'      => $success ? 1 : 0,
                'message'     => mb_substr($message, 0, 255),
                'method'      => 'POST',
                'path'        => self::LOGIN_PATH,
                'title'       => '登录',
                'status_code' => $success ? 200 : 400,
                // 登录接口不走 OperationLog，这条就是整条链里唯一的记录；
                // 三个 ID 都写，报错弹窗里的操作 ID 才能在日志页搜到
                'trace_id'    => $request === null ? '' : (string)($request->traceId ?? ''),
                'action_id'   => $request === null ? '' : (string)($request->actionId ?? ''),
                'session_id'  => $request === null ? '' : (string)($request->sessionId ?? ''),
                'ip'          => $request === null ? '' : ClientIp::resolve($request),
                'ua'          => mb_substr((string)($request?->header('user-agent', '') ?? ''), 0, 255),
                // 设备画像（ClientProfile 已富化并挂到请求上）
                'device_fp'   => is_array($request?->clientProfile ?? null) ? (string)($request->clientProfile['device_fp'] ?? '') : '',
                'country_ip'  => is_array($request?->clientProfile ?? null) ? (string)($request->clientProfile['country'] ?? '') : '',
                'risk_level'  => is_array($request?->clientProfile ?? null) ? (int)($request->clientProfile['risk_level'] ?? 0) : 0,
                'create_time' => date('Y-m-d H:i:s'),
            ]);
        } catch (Throwable $e) {
            Log::error('login log failed: ' . $e->getMessage());
        }
    }

    // ------------------------------------------------------------------
    // 查询 / 导出
    // ------------------------------------------------------------------

    /**
     * 日志列表（offset 分页 / 游标分页两种模式）。
     *
     * `cursor` 模式返回 `total = null` 与 `next_cursor` / `has_more`：
     * 大表上算一次 count 比查询本身还慢，前端按 `has_more` 显示「加载更多」即可。
     *
     * @param  array<string, mixed> $params
     * @return array{list: list<array<string, mixed>>, total: int|null, next_cursor?: string|null, has_more?: bool}
     */
    public static function paginate(array $params): array
    {
        $query = self::filtered($params);

        // params / result / ua 不随列表下发（见 LIST_HIDDEN_FIELDS），详情走 detail()
        $query = $query->withoutField(self::LIST_HIDDEN_FIELDS);

        /*
         * 游标模式（序号 83）：`?cursor=...` 表示「从上一页最后一条之后取」。
         *
         * 大表翻到几千页时 offset 分页会先扫过前 N 行，越翻越慢；游标模式代价恒定。
         * 游标固定按 `id desc`（日志的自然顺序）：`id` 单调唯一，能稳定定位边界；
         * 因此游标模式**忽略**列头排序 —— 按 cost 排序时 offset 分页仍照常可用。
         * 不返回 total（大表 count 本身就是慢查询），由前端按 `has_more` 显示「加载更多」。
         */
        if (trim((string)($params['cursor'] ?? '')) !== '') {
            $page = CursorPage::paginate($query, $params, 'id', PageInput::DEFAULT_LIMIT, 'desc');

            return array_merge($page, ['total' => null]);
        }

        SortInput::apply($query, $params, self::SORTABLE);

        return PageQuery::paginate($query, $params, PageInput::DEFAULT_LIMIT, self::MAX_OFFSET);
    }

    /**
     * 单条日志全文（详情抽屉用）。
     *
     * 列表为了体积已经裁掉 `params` / `result` / `ua`，打开详情时再按 id 取一次；
     * 仍走 `newScopedQuery()`，越权与不存在的行都返回同一个 404，不泄露行是否存在。
     *
     * @return array<string,mixed>
     */
    public static function detail(int $id): array
    {
        if ($id <= 0) {
            throw new ApiException(I18n::t('log.id_invalid'), ErrorCode::PARAM_INVALID);
        }

        $row = OperationLog::newScopedQuery()->where('id', $id)->find();
        if ($row === null) {
            throw new ApiException(I18n::t('log.not_found'), ErrorCode::NOT_FOUND);
        }

        $data = $row->toArray();

        // 附上本次会话的设备画像（ClientProfile 写入的富化结果），详情抽屉据此渲染「设备画像」
        $sessionId = (string)($data['session_id'] ?? '');
        if ($sessionId !== '') {
            // 设备画像按 session_id（随机值）定位，一次只取一行
            $client = Db::name('log_client')
                ->where('session_id', $sessionId)
                ->find();
            if (is_array($client)) {
                // json 列经查询构造器读取时是字符串，解码成数组给前端
                if (isset($client['client']) && is_string($client['client'])) {
                    $decoded = json_decode($client['client'], true);
                    $client['client'] = is_array($decoded) ? $decoded : null;
                }
                $client['proxy_flag'] = (int)($client['proxy_flag'] ?? 0);
                $client['risk_level'] = (int)($client['risk_level'] ?? 0);
                $client['hardware_concurrency'] = (int)($client['hardware_concurrency'] ?? 0);
            }
            $data['client'] = $client ?: null;
        }

        return $data;
    }

    /**
     * 导出 CSV（按当前筛选与数据范围）。
     *
     * **一律异步**：不区分数据量，只落一条 `sys_export_task` + 投递一条作业就返回，
     * 实际生成由作业队列进程消费（不阻塞在线请求）。前端在**全局**「导出任务」面板
     * 里查看状态并下载归档文件 —— 同步下载的体验差异由「小数据量秒级完成」抵消。
     *
     * 作业投递失败**不影响导出请求成功**：任务行已落库，`ExportTaskConsumer`（cron）
     * 与「下载时补生成」两条兜底路径仍然有效，只是会慢一点。
     *
     * @param array<string, mixed> $params
     * @return array{async:true,task_id:int,total:int}
     */
    public static function export(array $params, int $userId): array
    {
        $total = (int)self::filtered($params)->count();
        $taskId = ExportTask::create('log', $params, $userId);

        try {
            JobQueue::push(
                ExportJob::class,
                ['task_id' => $taskId],
                // 幂等键同步任务 ID：同一条导出被重复投递（重试、手工补跑）也只会生成一次
                ['queue' => 'export', 'unique' => 'export:' . $taskId, 'max_attempts' => 3]
            );
        } catch (Throwable $e) {
            Log::error('export: enqueue job failed: ' . $e->getMessage());
        }

        return ['async' => true, 'task_id' => $taskId, 'total' => $total];
    }

    /**
     * 流式把导出结果写进文件（异步任务用），返回总行数。
     *
     * 用「id 游标 + 每批 1000 行」的 keyset 分页而不是一次性 `select()->toArray()`：
     * 10 万行的导出如果整体读进内存会撞 `memory_limit`，每批 1000 行内存恒定。
     *
     * @param array<string, mixed> $params
     */
    public static function exportToFile(string $target, array $params): int
    {
        $handle = fopen($target, 'wb');
        if ($handle === false) {
            throw new ApiException(I18n::t('log.export_file_failed'), ErrorCode::INTERNAL_ERROR);
        }

        try {
            // 表头与每行的列集合同源：`hidden` 字段整列不出现（见 exportLayout）
            $layout = self::exportLayout();

            // BOM + 表头（经同一套公式注入防护）
            fwrite($handle, "\xEF\xBB\xBF");
            Csv::writeRow($handle, $layout['columns']);

            $total  = 0;
            $lastId = 0;
            while (true) {
                $batch = self::filtered($params)
                    ->where('id', '>', $lastId)
                    ->order('id', 'asc')
                    ->limit(1000)
                    ->select()->toArray();

                if ($batch === []) {
                    break;
                }

                foreach ($batch as $row) {
                    // 与列表同一口径：先过字段级规则（掩码 / 加密），再按 keep 裁列。
                    // 导出走的是自己写的 select，不过这一层就会变成「列表打码、文件明文」。
                    Csv::writeRow($handle, self::formatRow(ExportGuard::row($row, 'log'), $layout['keep']));
                    $total++;
                }

                $lastId = (int)end($batch)['id'];
                if (count($batch) < 1000) {
                    break;
                }
            }
        } finally {
            fclose($handle);
        }

        return $total;
    }

    /**
     * 导出列定义：`[列头, [来源字段]]`，数组顺序即 CSV 列序。
     *
     * 一列可能合并多个字段（「操作」= `title` + `message`），所以字段部分是数组。
     * 列头与行都由这一份清单派生，避免「表头一个顺序、行另一个顺序」。
     */
    private const EXPORT_COLUMNS = [
        ['ID', ['id']],
        ['账号', ['username']],
        ['操作', ['title', 'message']],
        ['结果', ['status']],
        ['方法', ['method']],
        ['路径', ['path']],
        ['节点', ['node']],
        ['操作ID', ['action_id']],
        ['请求ID', ['trace_id']],
        ['会话ID', ['session_id']],
        ['IP', ['ip']],
        ['状态码', ['status_code']],
        ['耗时(ms)', ['cost']],
        ['时间', ['create_time']],
    ];

    /**
     * 当前操作者的导出布局：列头 + 保留的列下标。
     *
     * 被字段级规则 `hidden` 的列**整列不导出**。此前的实现是固定表头 + `toArray()`
     * 过滤，导出的 CSV 会变成「列还在、值全空」，拿到文件的人会以为是数据缺失，
     * 而不是权限脱敏 —— 而且没人会为此提工单。
     *
     * @return array{columns:list<string>,keep:list<int>}
     */
    private static function exportLayout(): array
    {
        // 口径统一收在 ExportGuard：默认套字段权限，持有「脱敏例外」才拿原值
        return ExportGuard::layout(self::EXPORT_COLUMNS, 'log');
    }

    /**
     * 一行日志 → CSV 单元格（同步 / 异步共用）
     *
     * @param array<string, mixed> $row
     * @param list<int>|null       $keep 保留的列下标（与 `exportLayout()` 的 `keep` 对应）；
     *                                   null = 全列（供单元测试 / 内部调用保持原语义）
     * @return array<int, string>
     */
    private static function formatRow(array $row, ?array $keep = null): array
    {
        // 「操作」与「说明」合并：说明多为失败原因，跟操作名放同一格更便于按行阅读
        $title   = (string)($row['title'] ?? '');
        $message = (string)($row['message'] ?? '');

        $values = [
            (string)($row['id'] ?? ''),
            (string)($row['username'] ?? ''),
            $message === '' ? $title : $title . '：' . $message,
            (int)($row['status'] ?? 1) === 1 ? '成功' : '失败',
            (string)($row['method'] ?? ''),
            (string)($row['path'] ?? ''),
            (string)($row['node'] ?? ''),
            (string)($row['action_id'] ?? ''),
            (string)($row['trace_id'] ?? ''),
            (string)($row['session_id'] ?? ''),
            (string)($row['ip'] ?? ''),
            (string)($row['status_code'] ?? ''),
            (string)($row['cost'] ?? ''),
            (string)($row['create_time'] ?? ''),
        ];

        // 列集合必须与表头一致：少一列会整行错位，多一列会多出无名列
        return $keep === null ? $values : array_values(array_intersect_key($values, array_flip($keep)));
    }

    // ------------------------------------------------------------------
    // 登录安全分析（P2-13）
    // ------------------------------------------------------------------

    /** 登录分析默认回看天数 */
    private const ANALYSIS_DAYS = 7;

    /** 登录分析最多回看天数（再长意义不大，且趋势图会退化成一堆点） */
    private const ANALYSIS_MAX_DAYS = 90;

    /** 趋势的时间粒度切换点：窗口不超过该小时数按小时聚合，否则按天 */
    private const HOURLY_LIMIT_HOURS = 48;

    /** TOP 榜取前几名 */
    private const TOP_LIMIT = 10;

    /** 异地登录检测的样本上限（按最近 id 倒序取，避免把整段登录历史拉进内存） */
    private const IP_CHANGE_SAMPLE = 5000;

    /** @param array<int, int> $ids */
    public static function delete(array $ids): void
    {
        if ($ids) {
            // 带作用域：只能删掉自己看得到的日志
            OperationLog::newScopedQuery()->whereIn('id', array_map('intval', $ids))->delete();
            // 审计链是"只增"结构，删除必然打断链接。应用自己删的这类删除
            // 由 reanchor() 把校验起点移到幸存的第一行，避免后续校验把它当成篡改；
            // 链**中间**的删除仍会被 `cccms:log-verify` 作为断点报出（无法与篡改区分）。
            LogChain::reanchor();
        }
    }

    public static function clear(): void
    {
        // 同理：清空的是「当前用户可见范围」内的日志，而不是全表。
        //
        // 早先一条 `DELETE ... WHERE id > 0` 会在百万级日志表上开一个超长事务，
        // 锁住大量行、撑爆 undo log，期间写入全部排队。改成按主键游标分批：
        // 每批 500 行、批间让出锁，任何时刻出问题都只丢「已删的一部分」。
        $batch = 500;
        while (true) {
            $ids = OperationLog::newScopedQuery()
                ->where('id', '>', 0)
                ->order('id', 'asc')
                ->limit($batch)
                ->column('id');

            if ($ids === []) {
                break;
            }

            OperationLog::newScopedQuery()->whereIn('id', array_map('intval', $ids))->delete();
        }

        LogChain::reanchor();
    }
}
