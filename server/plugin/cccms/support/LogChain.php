<?php

declare(strict_types=1);

namespace plugin\cccms\support;

use PDOException;
use RuntimeException;
use support\Log;
use support\Redis;
use think\facade\Db;
use Throwable;

/**
 * 审计日志的链式哈希（防篡改）+ 唯一的 sys_log 写入入口。
 *
 * @data-scope-ignore 审计链是平台级事实：链必须跨租户连续，按租户过滤会让链断裂无法校验
 *
 * 每行存 `prev_hash`（上一条的 row_hash）与
 * `row_hash = HMAC-SHA256(key, prev_hash + "\n" + 规范化行内容)`；密钥取
 * `AUDIT_SIGNING_KEY`，不在库里 —— 改了行也重算不出后续链。规范化按固定顺序/类型/长度
 * 取值再 json_encode，保证写入与校验字节一致。
 *
 * 字段集固定（含 action_id / session_id）：新增参与哈希的列直接改这里并重建库，
 * 本项目不保留历史行兼容。链尾与校验起点存在单行表 `sys_log_chain` —— 只查最大 id
 * 发现不了「尾行被删」。
 *
 * 并发：读链尾 → 插入 → 推进链尾必须在同一事务里锁住链尾行，否则会写出分叉链。
 * 锁用 `FOR UPDATE NOWAIT`：抢不到立刻失败并短等重试，仍失败就降级为普通插入 ——
 * 这条链路是全站写请求的必经点，不能因为链尾争用把接口拖到 `innodb_lock_wait_timeout`（默认 50s）。
 * 链式哈希是加固能力而非前置条件，任何异常都降级为不带哈希的普通插入
 * （row_hash 为空，校验时标为「未纳入链」）。
 */
final class LogChain
{
    /** 单行链状态表的固定主键 */
    public const CHAIN_ID = 1;

    /** 链表不可用时的重检间隔（秒）：避免每次写日志都白跑一次失败的查询 */
    private const RECHECK_SECONDS = 60;

    /** 链尾行的加锁方式：NOWAIT 抢不到立刻报 3572，不等 innodb_lock_wait_timeout */
    private const LOCK_SQL = 'FOR UPDATE NOWAIT';

    /** NOWAIT 重试次数 / 间隔（微秒）：临界区只有两行 SQL，正常竞争几毫秒就散 */
    private const LOCK_ATTEMPTS = 3;
    private const LOCK_RETRY_US = 15000;

    /** 「锁没抢到」类错误码：3572 = NOWAIT，1205 = 等待超时，1213 = 死锁 */
    private const LOCK_CONFLICT_CODES = [3572, 1205, 1213];

    /**
     * 降级计数键：没能入链的写入次数累计。
     *
     * 「链路不可用 / 未配签名密钥时降级为普通插入」是刻意取舍（日志比链路重要），
     * 但**降级必须能被看见** —— 否则等于静默失去防篡改能力，而没人会去翻日志。
     */
    public const DEGRADED_KEY = 'cccms:logchain:degraded';

    /**
     * 参与哈希的字段集（顺序即哈希顺序）。
     *
     * 这是审计链的「不变式」：新增参与哈希的列必须同步改这里并重建库（旧行哈希会全部失效）。
     * 设备画像相关的列（device_fp / country_ip / risk_level）属于审计**辅助**字段，
     * 放在 {@see STORE_FIELDS} 里——写入库但不进哈希，这样既有设备维度可查，
     * 又不破坏既有链的逐行校验（旧行的哈希按本集合计算，字节完全一致）。
     */
    private const HASH_FIELDS = [
        'user_id'     => ['int', 0, 0],
        'username'    => ['str', 64, ''],
        'method'      => ['str', 16, ''],
        'path'        => ['str', 255, ''],
        'node'        => ['str', 128, ''],
        'title'       => ['str', 128, ''],
        'status'      => ['int', 0, 1],
        'message'     => ['str', 255, ''],
        'trace_id'    => ['str', 32, ''],
        'action_id'   => ['str', 32, ''],
        'session_id'  => ['str', 32, ''],
        'ip'          => ['str', 64, ''],
        'ua'          => ['str', 255, ''],
        'params'      => ['str', 8000, ''],
        'result'      => ['str', 8000, ''],
        'status_code' => ['int', 0, 200],
        'cost'        => ['int', 0, 0],
        'create_time' => ['str', 19, ''],
    ];

    /**
     * 仅落库、不参与哈希的辅助字段（设备画像维度）。
     *
     * 写入 `sys_log` 但排除在 {@see HASH_FIELDS} 之外：历史行的链式哈希不受影响，
     * 新行只是多了几列可聚合/筛选的画像数据。
     */
    private const STORE_FIELDS = [
        'device_fp'  => ['str', 64, ''],
        'country_ip' => ['str', 32, ''],
        'risk_level' => ['int', 0, 0],
    ];

    private static ?bool $ready = null;

    private static int $checkedAt = 0;

    /**
     * 写入一条日志（**唯一入口**：中间件与登录逻辑都走这里）。
     *
     * @param array<string,mixed> $row 未规范化的行数据（缺字段自动补默认值）
     */
    public static function write(array $row): int
    {
        $data = self::normalize($row);

        // 链不可用、或未配置签名密钥（v2 起必需）时降级为普通插入：
        // 少一条链，总比整条日志丢掉好。降级次数记在 `cccms:logchain:degraded`，由 /metrics 暴露。
        if (!self::ready() || !self::hasSigningKey()) {
            // 降级是安全事件：链出现空洞后无法证明日志未被篡改，必须主动告知运维。
            // Alert 自带冷却与去重，不会把通道刷爆（见 Alert 类注释）。
            Alert::send(
                '审计链降级：日志以普通插入写入，链出现空洞',
                Alert::CRITICAL,
                ['chain_ready' => self::ready(), 'signing_key' => self::hasSigningKey()],
                'logchain-degraded'
            );

            return self::plainInsert($data);
        }

        for ($attempt = 1; ; $attempt++) {
            try {
                return self::writeChained($data);
            } catch (Throwable $e) {
                try {
                    Db::rollback();
                } catch (Throwable) {
                    // 忽略
                }

                // 表结构内存缓存过期（长驻进程在「加列迁移」之前就已启动，见 think-orm
                // PDOConnection::getSchemaInfo 的进程内缓存）：插入新列会抛
                // "fields not exists:[xxx]"。强制刷新一次表结构再重试，
                // 否则整批日志会静默丢失（正是"迁移后不重启就停写"的成因）。
                if ($attempt === 1 && self::isSchemaStale($e)) {
                    self::refreshSchemaCache();

                    continue;
                }

                if (self::isLockConflict($e)) {
                    // 链尾行被别的写请求占着。临界区只有两行 SQL，正常竞争几毫秒就散，
                    // 因此先短等重试；仍抢不到就**降级插入** —— 一条日志不该把业务写请求拖住。
                    if ($attempt < self::LOCK_ATTEMPTS) {
                        usleep(self::LOCK_RETRY_US);

                        continue;
                    }

                    Log::warning('log chain tail lock busy, fallback to plain insert');

                    return self::plainInsert($data);
                }

                self::$ready = false;
                self::$checkedAt = time();
                Log::error('log chain write failed, fallback to plain insert: ' . $e->getMessage());

                return self::plainInsert($data);
            }
        }
    }

    /**
     * 在事务里完成「读链尾 → 插日志 → 推进链尾」。
     *
     * 锁用 `FOR UPDATE NOWAIT`：默认的 `FOR UPDATE` 在争用时最长会等
     * `innodb_lock_wait_timeout`（默认 50 秒）——审计日志是全站写路径的必经点，
     * 那个等待会直接变成接口的尾延迟。NOWAIT 抢不到立刻报 3572，由 `write()` 决定重试还是降级。
     *
     * @param array<string,mixed> $data
     */
    private static function writeChained(array $data): int
    {
        Db::startTrans();

        // 锁住链尾行：并发写入串行化，避免两条记录从同一个 prev_hash 分叉
        $head = Db::name('log_chain')->where('id', self::CHAIN_ID)->lock(self::LOCK_SQL)->find();
        if (!$head) {
            Db::name('log_chain')->insert([
                'id'          => self::CHAIN_ID,
                'tail_id'     => 0,
                'tail_hash'   => '',
                'anchor_id'   => 0,
                'anchor_hash' => '',
                'update_time' => date('Y-m-d H:i:s'),
            ]);
            $head = ['tail_hash' => '', 'anchor_id' => 0];
        }

        $prev = (string)($head['tail_hash'] ?? '');

        // 必须先算哈希再挂 `prev_hash`：normalize() 只产出业务字段，
        // 把 prev_hash 混进载荷会让校验侧算不出同一个值（表现为「所有行都被篡改」）
        $rowHash = self::hash($prev, $data);

        $data['prev_hash'] = $prev;
        $data['row_hash']  = $rowHash;

        $id = (int)Db::name('log')->insertGetId($data);

        $update = [
            'tail_id'     => $id,
            'tail_hash'   => $rowHash,
            'update_time' => date('Y-m-d H:i:s'),
        ];
        // 首次写入（或历史行全被清空过）时把校验起点一并定在这一行
        if ((int)($head['anchor_id'] ?? 0) <= 0) {
            $update['anchor_id']   = $id;
            $update['anchor_hash'] = $rowHash;
        }
        Db::name('log_chain')->where('id', self::CHAIN_ID)->update($update);

        Db::commit();

        return $id;
    }

    /**
     * 是否是「链尾锁没抢到」这类可重试 / 可降级的错误。
     *
     * 3572 = NOWAIT 抢不到锁；1205 = 锁等待超时；1213 = 死锁。
     * 都不代表链本身坏了，因此**不能**据此把 `$ready` 置为 false（那会白白停掉 60 秒链式哈希）。
     */
    private static function isLockConflict(Throwable $e): bool
    {
        if (in_array((int)$e->getCode(), self::LOCK_CONFLICT_CODES, true)) {
            return true;
        }

        if ($e instanceof PDOException && isset($e->errorInfo[1])
            && in_array((int)$e->errorInfo[1], self::LOCK_CONFLICT_CODES, true)) {
            return true;
        }

        $message = $e->getMessage();

        return str_contains($message, 'could not be acquired immediately')
            || str_contains($message, 'Lock wait timeout')
            || str_contains($message, 'Deadlock found');
    }

    /**
     * 是否是「表结构缓存过期」类错误。
     *
     * think-orm 把表结构缓存在**进程内存**里（`PDOConnection::getSchemaInfo()`，命中 `$info`
     * 后不再回库），常驻进程在迁移加列之前就已启动，之后的插入仍按旧字段列表拼 SQL：
     * 插入新列抛 `fields not exists:[xxx]`；走原生 SQL 时则是 MySQL 1054 `Unknown column`。
     *
     * 这类错误**可以自愈**：刷新一次结构缓存就能继续写。因此不能像对待「链坏了」那样
     * 直接把 `$ready` 置 false 并降级（降级走的还是同一份过期缓存，照样失败）。
     */
    private static function isSchemaStale(Throwable $e): bool
    {
        $message = $e->getMessage();

        if (str_contains($message, 'fields not exists:') || str_contains($message, 'Unknown column')) {
            return true;
        }

        // 1054 = ER_BAD_FIELD_ERROR；driver code 在 errorInfo[1]
        return $e instanceof PDOException
            && isset($e->errorInfo[1])
            && 1054 === (int)$e->errorInfo[1];
    }

    /**
     * 强制刷新 `sys_log` 的表结构缓存。
     *
     * `getSchemaInfo($table, true)` 的 `$force` 会跳过进程内 `$info` 与 `fields_cache`，
     * 直接回库重查字段并把结果写回缓存 —— 同一进程后续的插入就能带上迁移新增的列，
     * 不必重启 worker。
     *
     * 连接对象从查询器上取（而不是 `Db::connect()`），保证刷新的正是写日志用的那条连接；
     * 刷新本身失败也吞掉：调用方会重试一次，仍失败则走原有的降级路径。
     */
    private static function refreshSchemaCache(): void
    {
        try {
            $query      = Db::name('log');
            $connection = $query->getConnection();
            $table      = $query->getTable();

            if (method_exists($connection, 'getSchemaInfo')) {
                $connection->getSchemaInfo($table, true);
            }
        } catch (Throwable $e) {
            // 连日志组件都写不了时不能再抛出去 —— 这个方法的调用点本身就在 catch 里
            try {
                Log::warning('refresh schema cache for log failed: ' . $e->getMessage());
            } catch (Throwable) {
                // 忽略
            }
        }
    }

    /**
     * 重新锚定：应用自己删过日志（管理员删除 / 清空 / 归档 / 定时清理）之后调用。
     *
     * 把校验起点移到**当前第一条带哈希的行**，并同步链尾。
     * 这样"合法删除"不会在后续校验里表现为断点；而链中间的删除**仍会**被报出来
     * （那是无法与篡改区分的情况，交给人工按 `cccms:log-verify` 报出的 id 核对）。
     */
    public static function reanchor(): void
    {
        if (!self::ready()) {
            return;
        }

        try {
            Db::startTrans();

            // 先在事务里锁住链状态行：write() 也锁同一行（见上方 FOR UPDATE），
            // 不加锁的话「读 first/last → 写回」之间可能刚好有一条日志写成功，
            // 这里就会把刚推进的 tail_id / tail_hash 覆盖回旧值，校验立刻报断点。
            $head = Db::name('log_chain')->where('id', self::CHAIN_ID)->lock(true)->find();
            if (!$head) {
                // 单行状态不存在时先建出来（例如「升级后第一次操作就是清理日志」）
                Db::name('log_chain')->insert([
                    'id'          => self::CHAIN_ID,
                    'tail_id'     => 0,
                    'tail_hash'   => '',
                    'anchor_id'   => 0,
                    'anchor_hash' => '',
                    'update_time' => date('Y-m-d H:i:s'),
                ]);
            }

            $first = Db::name('log')->where('row_hash', '<>', '')->order('id', 'asc')->find();
            $last  = Db::name('log')->where('row_hash', '<>', '')->order('id', 'desc')->find();

            Db::name('log_chain')->where('id', self::CHAIN_ID)->update([
                'anchor_id'   => (int)($first['id'] ?? 0),
                'anchor_hash' => (string)($first['row_hash'] ?? ''),
                'tail_id'     => (int)($last['id'] ?? 0),
                'tail_hash'   => (string)($last['row_hash'] ?? ''),
                'update_time' => date('Y-m-d H:i:s'),
            ]);

            Db::commit();
        } catch (Throwable $e) {
            try {
                Db::rollback();
            } catch (Throwable) {
                // 连接已断开等：无所谓，链状态没被改动
            }
            Log::error('log chain reanchor failed: ' . $e->getMessage());
        }
    }

    /**
     * 链状态（tail / anchor），表不存在时返回 null
     *
     * @return array<string, mixed>
     */
    public static function state(): ?array
    {
        try {
            $row = Db::name('log_chain')->where('id', self::CHAIN_ID)->find();

            return $row ?: null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * 规范化字段集（**写入与校验共用**，保证字节一致）。
     *
     * @param  array<string,mixed> $row
     * @return array<string,mixed>
     */
    public static function normalize(array $row): array
    {
        $out = [];
        // 哈希字段 + 仅落库字段都归一化进同一行（写入数据库用）
        foreach (array_merge(self::HASH_FIELDS, self::STORE_FIELDS) as $field => [$type, $limit, $default]) {
            $value = $row[$field] ?? null;

            if ($type === 'int') {
                $out[$field] = $value === null || $value === '' ? $default : (int)$value;
                continue;
            }

            $value = $value === null ? '' : (string)$value;
            if ($field === 'create_time' && $value === '') {
                $value = date('Y-m-d H:i:s');
            }
            // 按**字符**截断而不是字节：utf8mb4 下 varchar(n) 的 n 就是字符数，
            // 按字节截会让中文记录被库二次截断，导致写入侧与校验侧的字节不一致
            $out[$field] = $limit > 0 ? mb_substr($value, 0, $limit) : $value;
        }

        return $out;
    }

    /**
     * 计算行哈希：HMAC-SHA256(prev_hash + "\n" + 规范化行内容)。
     *
     * @param array<string,mixed> $normalized 已规范化的行
     */
    public static function hash(string $prevHash, array $normalized): string
    {
        // 只取哈希字段（顺序固定）—— STORE_FIELDS 不进哈希，保证与历史行逐字节一致
        $payloadFields = [];
        foreach (self::HASH_FIELDS as $field => $_) {
            $payloadFields[$field] = $normalized[$field] ?? '';
        }

        $payload = $prevHash . "\n"
            . (string)json_encode($payloadFields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return hash_hmac('sha256', $payload, self::signingKey());
    }

    /** 是否已配置链签名密钥。未配置时 `write()` 降级为普通插入（日志比链路更重要）。 */
    public static function hasSigningKey(): bool
    {
        return self::signingKeyRaw() !== '';
    }

    private static function signingKey(): string
    {
        $key = self::signingKeyRaw();
        if ($key === '') {
            throw new RuntimeException('AUDIT_SIGNING_KEY 未配置，无法计算审计链签名');
        }

        return $key;
    }

    private static function signingKeyRaw(): string
    {
        return trim((string)(getenv('AUDIT_SIGNING_KEY') ?: ''));
    }

    /** 链表是否就绪（建表后无需重启：负结论只缓存 60 秒） */
    private static function ready(): bool
    {
        if (self::$ready === true) {
            return true;
        }
        if (self::$ready === false && time() - self::$checkedAt < self::RECHECK_SECONDS) {
            return false;
        }

        self::$checkedAt = time();

        try {
            Db::name('log_chain')->where('id', self::CHAIN_ID)->count();
            self::$ready = true;
        } catch (Throwable) {
            self::$ready = false;
        }

        return self::$ready;
    }

    /**
     * 降级写入：不带哈希的普通插入。
     *
     * 刻意把 `prev_hash` / `row_hash` 写成空串而不是省略 —— 省略会落到列默认值，
     * 哪种结果都一样，但显式写空串让"这行没进链"在数据层面一眼可见。
     *
     * 降级路径同样要能扛住「迁移加列后结构缓存过期」：未配签名密钥时全站日志都走这里，
     * 不刷新的话迁移后照样一行写不进去（就是"不重启就静默丢日志"）。
     * 只对结构过期这一种错误刷新重试，其它错误原样抛出，不掩盖真实故障。
     *
     * @param array<string,mixed> $data
     */
    private static function plainInsert(array $data): int
    {
        self::bumpDegraded();

        $data['prev_hash'] = '';
        $data['row_hash']  = '';

        try {
            return (int)Db::name('log')->insertGetId($data);
        } catch (Throwable $e) {
            if (!self::isSchemaStale($e)) {
                throw $e;
            }

            self::refreshSchemaCache();

            return (int)Db::name('log')->insertGetId($data);
        }
    }

    /**
     * 递增降级计数。
     *
     * 计数落在 Redis 而不是进程内静态变量：Webman 多进程 + 多实例，进程内计数会失真。
     * 计数本身失败（Redis 也挂了）不能影响写日志，因此吞掉异常。
     */
    private static function bumpDegraded(): void
    {
        try {
            Redis::incr(self::DEGRADED_KEY);
        } catch (Throwable) {
            // 计数失败不影响日志写入
        }
    }
}
