<?php

declare(strict_types=1);

namespace plugin\cccms\support;

use PDOException;
use think\facade\Db;
use Throwable;

/**
 * 数据库结构迁移（版本化）。
 *
 * ## 为什么需要
 *
 * `schema.sql` 只回答「全新安装后长什么样」，回答不了「线上库现在是第几版、按什么顺序变的」。
 * 没有版本号，ALTER 就退化成「靠人记得在某台机器上执行」——多环境漂移是必然结果，
 * 改错了也没有可回滚的落点。
 *
 * ## 文件约定
 *
 * 位置：`plugin/{插件}/db/migrations/*.sql`，文件名 `YYYYMMDDHHMMSS_描述.sql`（按名排序即执行顺序）。
 * 单个文件用两个标记切分正反操作：
 *
 * ```sql
 * -- @up
 * ALTER TABLE `sys_notice` ADD COLUMN `level` tinyint NOT NULL DEFAULT 1;
 * -- @down
 * ALTER TABLE `sys_notice` DROP COLUMN `level`;
 * ```
 *
 * ## 记录与校验
 *
 * 已执行记录写入 `sys_migration`（plugin + name 唯一）。每条记录带 **checksum**：
 * 已执行的迁移文件被改动后用 `status` 即可发现（说明有人改过历史，这是必须人工确认的事）。
 *
 * ## 边界
 *
 * 迁移只执行 DDL/DML，不做 PHP 闭包；需要在迁移里跑业务代码的，应该拆成独立命令，
 * 由 `cccms:db-migrate` 之后单独触发。这样每条迁移都能被 `--dry-run` 静态预览。
 *
 * ## DDL 不是事务性的
 *
 * MySQL 的 `ALTER TABLE` 会隐式提交，`Db::transaction()` 包不住它：一旦某条语句失败，
 * 「记录回滚、DDL 留下」就会造出半完成状态。
 * 所以这里执行前先写一条 `batch = 0` 的断点记录，逐条执行，全部成功后才改成正式批次。
 *
 * 断点之后有三条出路，按「库里实际状态」选：
 *   · 语句报 1050/1051/1060/1061/1091/1826/3822 —— 说明这一条的效果已经成立，
 *     自动跳过并继续（`BENIGN_ERRNOS`），重放即可收敛；
 *   · 其余错误 —— `status()` 显示 interrupted，`up()` 拒绝盲目重放，
 *     修正数据后用 `cccms:db-migrate --resume=plugin/name` 清断点重放；
 *   · 结构已人工补齐、不想再跑一遍 —— `cccms:db-migrate --ack=plugin/name` 直接登记。
 *
 * ## 全新库的基线
 *
 * `db/schema.sql` 顶部声明 `-- @schema-baseline YYYYMMDDHHMMSS`：该版本及以前的迁移
 * 效果已经写进基线建表语句。全新安装时 `markBaseline()` 把它们直接登记为已执行，
 * 不再对刚建好的表重放 ADD COLUMN。已部署库不参与，仍按原逻辑重放 pending 迁移。
 */
final class Migrator
{
    /**
     * 逻辑表名：`Db::name()` 会自动补上连接配置里的 `sys_` 前缀。
     *
     * 这里刻意不写 `sys_migration` —— 那样 `Db::name()` 会拼成 `sys_sys_migration`；
     * 需要完整表名的地方（手写 DDL）统一走 `physicalTable()`。
     */
    public const TABLE = 'migration';

    /** 语句首关键字白名单（与 SqlFileRunner 同口径，拒绝空片段与残余注释） */
    private const ALLOWED = '/^(SET|CREATE|ALTER|INSERT|REPLACE|UPDATE|DELETE|DROP|TRUNCATE|RENAME)\b/i';

    public const UP = '@up';

    public const DOWN = '@down';

    /** db/schema.sql 顶部的基线声明（14 位时间戳 = 迁移文件名前 14 位） */
    private const BASELINE_MARKER = '/^\s*--\s*@schema-baseline\s+(\d{14})\b/';

    /** batch = 0：执行中 / 已中断，见 up() 的断点约定 */
    private const BATCH_INTERRUPTED = 0;

    /**
     * 「已经对齐」类错误码：语句想达成的效果库里已经成立，跳过即可。
     *
     * 为什么必须容忍：`ALTER TABLE` 的多动作是**原子**的 —— 一条 `DROP INDEX` 撞上 1091，
     * 同一条语句里的 `DROP COLUMN` 就一起不执行，半完成的库再也回不到 schema 的样子。
     * 所以迁移文件里一条 ALTER 只写一个动作（见 20261120180000_drop_tenant.sql），
     * 这里按错误码逐条跳过，重复执行 = 收敛到目标结构。
     *
     * 注意：1062（唯一键冲突）、1072/1832（改列时数据不满足）**不在**此列 —— 那是真问题，
     * 必须让迁移停下来。
     */
    private const BENIGN_ERRNOS = [
        1050, // ER_TABLE_EXISTS_ERROR       建表时表已存在
        1051, // ER_BAD_TABLE_ERROR          删表时表不存在
        1060, // ER_DUP_FIELDNAME            加列时列已存在
        1061, // ER_DUP_KEYNAME              加索引/唯一键时同名已存在
        1091, // ER_CANT_DROP_FIELD_OR_KEY   删索引/删列时对象不存在
        1826, // ER_FK_DUP_NAME              外键名已存在
        3822, // ER_CHECK_CONSTRAINT_DUP_NAME CHECK 约束名已存在
    ];

    /** 物理表名（含连接前缀），用于手写 DDL / information_schema 查询 */
    public static function physicalTable(string $logical = self::TABLE): string
    {
        $prefix = (string)config('plugin.cccms.database.connections.mysql.prefix', 'sys_');

        return $prefix . $logical;
    }

    /** 物理表是否存在（判定「全新库」时用，见 DbUpgradeCommand） */
    public static function tableExists(string $physical): bool
    {
        return Db::query(
            'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1',
            [$physical]
        ) !== [];
    }

    /**
     * 读取基线声明：$sql 为 null 时读 cccms/db/schema.sql（按 __DIR__ 推导，不依赖 base_path()）。
     * 参数仅供测试传入任意文本。
     */
    public static function schemaBaseline(?string $sql = null): ?string
    {
        if ($sql === null) {
            $file = dirname(__DIR__) . '/db/schema.sql';
            $sql = is_file($file) ? (string)file_get_contents($file) : '';
        }

        // 与 section() 同口径：只认 CR/LF，不用 \R（0x85 是常用汉字的尾字节）
        foreach (preg_split('/\r\n|\n|\r/', $sql) ?: [] as $line) {
            if (preg_match(self::BASELINE_MARKER, $line, $m) === 1) {
                return $m[1];
            }
        }

        return null;
    }

    /** 迁移文件名（不含 .sql）是否落在基线声明覆盖范围内 */
    public static function withinBaseline(string $name, string $baseline): bool
    {
        $version = substr($name, 0, 14);

        return ctype_digit($version) && strcmp($version, $baseline) <= 0;
    }

    /**
     * 全新安装：把「基线已覆盖」的迁移登记为已执行，跳过对新建表的重放。
     *
     * 只处理 state=pending 的项：已有记录（applied / drifted / interrupted）一律不动，
     * 避免把「已部署库里确实没跑过的迁移」误标成已执行。
     *
     * @return string[] 登记的 plugin/name
     */
    public static function markBaseline(string $baseline): array
    {
        self::ensureTable();

        $batch = (int)(Db::name(self::TABLE)->max('batch') ?? 0) + 1;
        $done  = [];
        foreach (self::status() as $row) {
            if ($row['state'] !== 'pending' || !self::withinBaseline($row['name'], $baseline)) {
                continue;
            }

            Db::name(self::TABLE)->insert([
                'plugin'      => $row['plugin'],
                'name'        => $row['name'],
                'batch'       => $batch,
                'checksum'    => $row['checksum'],
                'executed_at' => date('Y-m-d H:i:s'),
            ]);
            $done[] = $row['plugin'] . '/' . $row['name'];
        }

        return $done;
    }

    /**
     * 人工确认「中断迁移的结构已补齐」后，把 batch=0 的断点登记为已执行。
     * 不校验 SQL 内容：能不能确认只有看过表结构的人说了算，所以这是显式 CLI 操作。
     */
    public static function ack(string $key): void
    {
        self::ensureTable();

        $parts = explode('/', $key, 2);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            throw new ApiException('--ack 需要 plugin/name 格式：' . $key, ErrorCode::INTERNAL_ERROR);
        }
        [$plugin, $name] = $parts;

        $row = Db::name(self::TABLE)->where('plugin', $plugin)->where('name', $name)->find();
        if ($row === null || (int)$row['batch'] !== self::BATCH_INTERRUPTED) {
            throw new ApiException(
                '没有待确认的中断迁移（sys_migration.batch = 0）：' . $key,
                ErrorCode::INTERNAL_ERROR
            );
        }

        $batch = (int)(Db::name(self::TABLE)->max('batch') ?? 0) + 1;
        Db::name(self::TABLE)->where('id', $row['id'])->update([
            'batch'       => $batch,
            'executed_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * 清掉中断断点后重放（`--resume=plugin/name`）。
     *
     * 为什么要显式命令而不是自动重放：断点代表「上次跑到一半」，重放会把前面的语句再跑一遍。
     * 这些语句现在要么成功、要么被 `isAlreadyApplied()` 判为已对齐，因此重放是收敛的；
     * 但「要不要重放」仍应由人决定 —— 自动重放会让一次误操作把半完成的库再推一遍。
     */
    public static function resume(string $key): void
    {
        self::ensureTable();

        [$plugin, $name] = self::splitKey($key, '--resume');

        $row = Db::name(self::TABLE)->where('plugin', $plugin)->where('name', $name)->find();
        if ($row === null || (int)$row['batch'] !== self::BATCH_INTERRUPTED) {
            throw new ApiException(
                '没有待重放的中断迁移（sys_migration.batch = 0）：' . $key,
                ErrorCode::INTERNAL_ERROR
            );
        }

        Db::name(self::TABLE)->where('id', $row['id'])->delete();
    }

    /** `plugin/name` → [plugin, name] */
    private static function splitKey(string $key, string $option): array
    {
        $parts = explode('/', $key, 2);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            throw new ApiException($option . ' 需要 plugin/name 格式：' . $key, ErrorCode::INTERNAL_ERROR);
        }

        return [$parts[0], $parts[1]];
    }

    /**
     * 从异常里取 MySQL 错误码：PDOException 读 `errorInfo[1]`，否则解析消息里的
     * `SQLSTATE[42000]: ... violation: 1091 Can't DROP ...`（think-orm 会再包一层）。
     */
    public static function errnoOf(Throwable $e): int
    {
        for ($cur = $e; $cur !== null; $cur = $cur->getPrevious()) {
            if ($cur instanceof PDOException && isset($cur->errorInfo[1]) && is_numeric($cur->errorInfo[1])) {
                return (int)$cur->errorInfo[1];
            }
            // 只认「冒号 + 3~4 位数字 + 空格 + 大写字母」，避免把 SQLSTATE 里的 42000 当成 errno
            if (preg_match('/:\s*(\d{3,4})\s+[A-Z]/', $cur->getMessage(), $m) === 1) {
                return (int)$m[1];
            }
        }

        return 0;
    }

    /** 该错误是否表示「库里已经是目标结构」，可以跳过并继续 */
    public static function isAlreadyApplied(Throwable $e): bool
    {
        $errno = self::errnoOf($e);

        return $errno !== 0 && in_array($errno, self::BENIGN_ERRNOS, true);
    }

    /** 建记录表（幂等；全新库与已部署环境都走这里，不依赖 schema.sql 是否包含该表） */
    public static function ensureTable(): void
    {
        Db::execute(
            'CREATE TABLE IF NOT EXISTS `' . self::physicalTable() . '` ('
            . ' `id` bigint unsigned NOT NULL AUTO_INCREMENT,'
            . ' `plugin` varchar(64) NOT NULL DEFAULT \'\' COMMENT \'插件名\','
            . ' `name` varchar(191) NOT NULL COMMENT \'迁移文件名（不含 .sql）\','
            . ' `batch` int NOT NULL DEFAULT 1 COMMENT \'批次（一次执行 = 一个批次）\','
            . ' `checksum` char(64) NOT NULL DEFAULT \'\' COMMENT \'文件内容 sha256\','
            . ' `executed_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,'
            . ' PRIMARY KEY (`id`),'
            . ' UNIQUE KEY `uk_plugin_name` (`plugin`, `name`)'
            . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT=\'结构迁移记录\''
        );
    }

    /**
     * 扫描全部迁移文件（按插件名 + 文件名排序，保证执行顺序稳定）。
     *
     * @return array<int,array{plugin:string,name:string,file:string,checksum:string}>
     */
    public static function scan(): array
    {
        $out = [];
        foreach (glob(base_path() . '/plugin/*/db/migrations/*.sql') ?: [] as $file) {
            $normalized = str_replace('\\', '/', $file);
            if (preg_match('#/plugin/([^/]+)/db/migrations/([^/]+)\.sql$#', $normalized, $m) !== 1) {
                continue;
            }
            $out[] = [
                'plugin'   => $m[1],
                'name'     => $m[2],
                'file'     => $file,
                'checksum' => (string)hash_file('sha256', $file),
            ];
        }

        usort($out, static fn (array $a, array $b): int => [$a['plugin'], $a['name']] <=> [$b['plugin'], $b['name']]);

        return $out;
    }

    /**
     * 迁移状态：pending / applied / drifted（已执行但文件被改过）/
     * interrupted（batch=0，执行到一半失败，DDL 已部分生效）。
     *
     * @return array<int,array{plugin:string,name:string,file:string,checksum:string,state:string,batch:int}>
     */
    public static function status(): array
    {
        self::ensureTable();

        $applied = [];
        foreach (Db::name(self::TABLE)->field('plugin,name,batch,checksum')->select()->toArray() as $row) {
            $applied[$row['plugin'] . '/' . $row['name']] = $row;
        }

        $rows = [];
        foreach (self::scan() as $item) {
            $key = $item['plugin'] . '/' . $item['name'];
            $row = $applied[$key] ?? null;
            $item['state'] = match (true) {
                $row === null                                   => 'pending',
                (int)$row['batch'] === self::BATCH_INTERRUPTED  => 'interrupted',
                (string)$row['checksum'] !== $item['checksum']  => 'drifted',
                default                                         => 'applied',
            };
            $item['batch'] = (int)($row['batch'] ?? 0);
            $rows[] = $item;
        }

        return $rows;
    }

    /**
     * 应用全部待执行迁移（一次调用 = 一个批次）。
     *
     * MySQL 的 DDL 隐式提交，所以这里**不用事务**：先写 batch=0 断点，再逐条执行，
     * 全部成功后才把断点改成正式批次。失败时抛出带语句序号的异常，断点留在库里，
     * 后续调用一律拒绝重放（见下方 interrupted 检查）。
     *
     * @param  bool               $dryRun  只打印不执行
     * @param  array<int,string>  $skipped 收集「已对齐、跳过」的语句说明（供命令层打印）
     * @return array<int,string>  实际执行的迁移（plugin/name）
     */
    public static function up(bool $dryRun = false, array &$skipped = []): array
    {
        self::ensureTable();

        $rows = self::status();
        $interrupted = array_values(array_filter(
            $rows,
            static fn (array $r): bool => $r['state'] === 'interrupted'
        ));
        if (!$dryRun && $interrupted !== []) {
            $hints = array_map(
                static fn (array $r): string => $r['plugin'] . '/' . $r['name']
                    . '（重放：php webman cccms:db-migrate --resume=' . $r['plugin'] . '/' . $r['name'] . '）',
                $interrupted
            );
            throw new ApiException(
                '存在执行中断的迁移：' . implode('；', $hints)
                . '。MySQL 的 DDL 会隐式提交，已执行的语句不会回滚；'
                . '缺列/缺索引（1091）与重复列/键（1060/1061）重放时会自动跳过。'
                . '若报的是数据问题（如 1062 唯一键重复），先修数据再重放；'
                . '若已人工补齐结构，用 `--ack=plugin/name` 直接登记。',
                ErrorCode::INTERNAL_ERROR
            );
        }

        $pending = array_values(array_filter($rows, static fn (array $r): bool => $r['state'] === 'pending'));
        if ($pending === []) {
            return [];
        }

        $batch = (int)(Db::name(self::TABLE)->max('batch') ?? 0) + 1;
        $done  = [];

        foreach ($pending as $item) {
            $statements = self::section((string)file_get_contents($item['file']), self::UP);
            if ($statements === []) {
                throw new ApiException('迁移文件缺少 -- @up 段：' . $item['file'], ErrorCode::INTERNAL_ERROR);
            }
            if ($dryRun) {
                $done[] = $item['plugin'] . '/' . $item['name'] . '（dry-run，' . count($statements) . ' 条语句）';
                continue;
            }

            $key = $item['plugin'] . '/' . $item['name'];
            Db::name(self::TABLE)->insert([
                'plugin'      => $item['plugin'],
                'name'        => $item['name'],
                'batch'       => self::BATCH_INTERRUPTED,
                'checksum'    => $item['checksum'],
                'executed_at' => date('Y-m-d H:i:s'),
            ]);

            $total = count($statements);
            foreach ($statements as $i => $sql) {
                try {
                    Db::execute($sql);
                } catch (Throwable $e) {
                    // 已对齐（1091 / 1061 / 1060 …）：库里已经是目标结构，跳过这一条继续，
                    // 这样「跑到一半的重放」能收敛，而不是把半完成的库卡在断点上等人补 SQL。
                    if (self::isAlreadyApplied($e)) {
                        $skipped[] = $key . ' 第 ' . ($i + 1) . '/' . $total . ' 条已对齐，跳过'
                            . '（' . self::errnoOf($e) . '）：' . mb_substr($sql, 0, 80);

                        continue;
                    }

                    throw new ApiException(
                        '迁移执行中断：' . $key . ' 第 ' . ($i + 1) . '/' . $total
                        . ' 条语句失败：' . $e->getMessage()
                        . '（语句：' . mb_substr($sql, 0, 120) . '）'
                        . '。前 ' . $i . ' 条语句已生效（DDL 隐式提交，不会回滚），'
                        . 'sys_migration 留有 batch=0 断点。'
                        . '已对齐的语句（缺列/缺索引）现在会自动跳过，'
                        . '确认这条是真失败后修正数据，再执行 '
                        . '`php webman cccms:db-migrate --resume=' . $key . '` 重放。',
                        ErrorCode::INTERNAL_ERROR
                    );
                }
            }

            Db::name(self::TABLE)
                ->where('plugin', $item['plugin'])
                ->where('name', $item['name'])
                ->update(['batch' => $batch]);

            $done[] = $key;
        }

        return $done;
    }

    /**
     * 回滚最近 N 个批次（默认 1）。
     *
     * 只回滚「最近执行的那批」而不是任意一条：跨批次回滚会让库里出现「中间版本」，
     * 那不是任何一次发布对应的状态。
     *
     * @param  array<int,string>  $skipped 收集「已对齐、跳过」的语句说明（供命令层打印）
     * @return array<int,string> 实际回滚的迁移
     */
    public static function down(int $batches = 1, bool $dryRun = false, array &$skipped = []): array
    {
        self::ensureTable();

        $batches = max(1, $batches);
        $maxBatch = (int)(Db::name(self::TABLE)->max('batch') ?? 0);
        if ($maxBatch === 0) {
            return [];
        }
        $from = max(1, $maxBatch - $batches + 1);

        $rows = Db::name(self::TABLE)
            ->where('batch', '>=', $from)
            ->order('batch', 'desc')
            ->order('id', 'desc')
            ->select()
            ->toArray();

        $done = [];
        foreach ($rows as $row) {
            $file = base_path() . '/plugin/' . $row['plugin'] . '/db/migrations/' . $row['name'] . '.sql';
            if (!is_file($file)) {
                throw new ApiException('回滚失败：迁移文件已不存在 ' . $file, ErrorCode::INTERNAL_ERROR);
            }

            $statements = self::section((string)file_get_contents($file), self::DOWN);
            if ($statements === []) {
                throw new ApiException('迁移文件缺少 -- @down 段，无法回滚：' . $file, ErrorCode::INTERNAL_ERROR);
            }

            if (!$dryRun) {
                // 同 up()：DDL 隐式提交，事务在这里同样是假象。失败就停在这一条，
                // sys_migration 记录保持原样（还没走到 delete），便于人工核对后重试。
                $total = count($statements);
                foreach ($statements as $i => $sql) {
                    try {
                        Db::execute($sql);
                    } catch (Throwable $e) {
                        // 与 up() 同一口径：缺列/缺索引说明这一条已经回滚过了
                        if (self::isAlreadyApplied($e)) {
                            $skipped[] = $row['plugin'] . '/' . $row['name'] . ' 第 ' . ($i + 1) . '/' . $total
                                . ' 条已对齐，跳过（' . self::errnoOf($e) . '）：' . mb_substr($sql, 0, 80);

                            continue;
                        }

                        throw new ApiException(
                            '回滚执行中断：' . $row['plugin'] . '/' . $row['name']
                            . ' 第 ' . ($i + 1) . '/' . $total . ' 条语句失败：' . $e->getMessage()
                            . '（语句：' . mb_substr($sql, 0, 120) . '）'
                            . '。已执行的 DROP / ALTER 不会回滚，sys_migration 记录仍保留；'
                            . '请人工核对结构后再处理该记录。',
                            ErrorCode::INTERNAL_ERROR
                        );
                    }
                }
                Db::name(self::TABLE)->where('id', $row['id'])->delete();
            }

            $done[] = $row['plugin'] . '/' . $row['name'];
        }

        return $done;
    }

    /**
     * 取出某个标记段里的语句。
     *
     * @return string[]
     */
    private static function section(string $sql, string $marker): array
    {
        /*
         * 统一成 `-- @up` / `-- @down` 标记，逐行扫描切段（不依赖正则跨行贪婪匹配）。
         *
         * ⚠️ 这里**不能**用 `\R`：PCRE 的 `\R` 在非 UTF-8 模式下把字节 `0x85`（NEL）也算换行，
         * 而 `0x85` 是很多常用汉字的尾字节（「包」= E5 8C 85）。一旦切在字符中间，
         * 拼回来的 SQL 里就多了个 `\n`，MySQL 直接报
         * 1366 Incorrect string value: '\xE5\x8C\x0A\xE5\x90\xAB...' —— 报错指向 remark 列，
         * 真实原因却是「注释里出现了某个汉字」。只认 CR/LF 才安全。
         */
        $lines = preg_split('/\r\n|\n|\r/', $sql) ?: [];
        $current = null;
        $buffer = [];
        $out = [];

        foreach ($lines as $line) {
            if (preg_match('/^\s*--\s*@(up|down)\b/i', $line, $m) === 1) {
                self::flush($buffer, $current, $marker, $out);
                $current = '@' . strtolower($m[1]);
                $buffer = [];
                continue;
            }
            $buffer[] = $line;
        }
        self::flush($buffer, $current, $marker, $out);

        return $out ?? [];
    }

    /**
     * 把缓冲区的语句切开并追加到结果集。
     *
     * 切分本身交给 `SqlStatements`：按裸分号切会把 `COMMENT 'a;b'` 这类列注释
     * 拆成两半（MySQL 报 1064，报错位置指向注释文字，看不出真因）。
     *
     * @param string[]  $buffer
     * @param string[]|null $out
     */
    private static function flush(array $buffer, ?string $current, string $marker, ?array &$out): void
    {
        if ($current !== $marker) {
            return;
        }

        foreach (SqlStatements::split(implode("\n", $buffer)) as $statement) {
            if (preg_match(self::ALLOWED, $statement) !== 1) {
                continue;
            }
            $out[] = $statement;
        }
    }

    /**
     * 迁移文件与记录的一致性检查（供 `cccms:doctor` 使用）。
     *
     * @return array<int,string> 问题描述
     */
    public static function problems(): array
    {
        try {
            $rows = self::status();
        } catch (Throwable $e) {
            return ['无法读取迁移状态：' . $e->getMessage()];
        }

        $problems = [];
        foreach ($rows as $row) {
            if ($row['state'] === 'interrupted') {
                $problems[] = "迁移执行中断：{$row['plugin']}/{$row['name']}（sys_migration.batch=0，DDL 已部分生效；核对结构并补齐后用 `cccms:db-migrate --ack=plugin/name` 登记）";
            }
            if ($row['state'] === 'drifted') {
                $problems[] = "迁移文件在已执行后被修改：{$row['plugin']}/{$row['name']}（需人工确认后补一条新迁移，而不是改历史）";
            }
        }

        return $problems;
    }
}
