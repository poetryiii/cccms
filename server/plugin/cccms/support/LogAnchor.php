<?php

declare(strict_types=1);

namespace plugin\cccms\support;

use think\facade\Db;

/**
 * 审计链的**外部锚点**。
 *
 * ## 为什么链式哈希还不够
 *
 * `LogChain` 的每行 hash 由 `AUDIT_SIGNING_KEY` 签名，密钥不在库里，改行重算不出后续链。
 * 但拥有**整库写权限**的人可以：删掉尾部若干行，或者把整条链从某个点起重算
 * （只要他同时拿到密钥）。链本身无法区分「合法归档」与「整段替换」。
 *
 * 锚点把每天的链尾状态写到 `runtime/anchors/YYYY-MM-DD.json`，并签名 + 串联前一天的锚点。
 * 运维把该目录同步到**独立存储 / 只追加对象存储 / 邮件**后，攻击者即使控制数据库，
 * 也无法同时抹掉库外的历史锚点：`cccms:log-verify --anchors` 会发现
 * 「链尾 id 倒退」「锚点缺失」「锚点链断开」。
 *
 * 这是「外部锚定」的最小实现：不引入第三方服务，靠运维把文件搬走即可生效。
 *
 * @data-scope-ignore 审计链是平台级事实：链必须跨租户连续，锚点也只能按整条链生成
 */
final class LogAnchor
{
    private const DIR = 'anchors';

    /** 锚点目录（自动创建） */
    public static function dir(): string
    {
        $dir = runtime_path() . DIRECTORY_SEPARATOR . self::DIR;
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new ApiException('无法创建审计锚点目录：' . $dir, ErrorCode::INTERNAL_ERROR);
        }

        return $dir;
    }

    /**
     * 生成（或返回已有的）当日锚点。
     *
     * 幂等：同一天重复调用直接返回已有文件，重跑定时任务不会把链尾往前推。
     *
     * @return array<string,mixed>
     */
    public static function daily(): array
    {
        $date = date('Y-m-d');
        $file = self::dir() . DIRECTORY_SEPARATOR . $date . '.json';

        if (is_file($file)) {
            /** @var array<string,mixed> $existing */
            $existing = (array)json_decode((string)file_get_contents($file), true);

            return $existing;
        }

        $state = Db::name('log_chain')->where('id', 1)->find();
        if (!$state) {
            throw new ApiException('审计链状态表尚未初始化，无法生成锚点', ErrorCode::INTERNAL_ERROR);
        }

        $key = trim((string)(getenv('AUDIT_SIGNING_KEY') ?: ''));
        if ($key === '') {
            throw new ApiException('AUDIT_SIGNING_KEY 未配置，无法签名审计锚点', ErrorCode::INTERNAL_ERROR);
        }

        $payload = [
            'version'     => 1,
            'date'        => $date,
            'tail_id'     => (int)$state['tail_id'],
            'tail_hash'   => (string)$state['tail_hash'],
            'anchor_id'   => (int)$state['anchor_id'],
            'anchor_hash' => (string)$state['anchor_hash'],
            'prev'        => self::previousMac($date),
            'created_at'  => date('c'),
        ];

        $payload['mac'] = hash_hmac(
            'sha256',
            (string)json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            $key
        );

        // tmp + rename：监控/同步进程不会读到写了一半的 JSON
        $tmp = $file . '.' . getmypid() . '.tmp';
        $fp  = @fopen($tmp, 'wb');
        if ($fp === false) {
            throw new ApiException('无法写入审计锚点文件：' . $tmp, ErrorCode::INTERNAL_ERROR);
        }

        try {
            flock($fp, LOCK_EX);
            fwrite($fp, (string)json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            fflush($fp);
            flock($fp, LOCK_UN);
        } finally {
            fclose($fp);
        }

        if (!@rename($tmp, $file)) {
            @unlink($tmp);

            throw new ApiException('审计锚点文件替换失败：' . $file, ErrorCode::INTERNAL_ERROR);
        }

        return $payload;
    }

    /**
     * 校验锚点目录：签名、串联关系、链尾单调性。
     *
     * @return array<int,string> 问题描述；空数组 = 完好
     */
    public static function verify(): array
    {
        $key = trim((string)(getenv('AUDIT_SIGNING_KEY') ?: ''));
        if ($key === '') {
            return ['AUDIT_SIGNING_KEY 未配置，无法校验锚点签名'];
        }

        $files = glob(self::dir() . DIRECTORY_SEPARATOR . '*.json') ?: [];
        sort($files, SORT_STRING);

        $problems   = [];
        $prevMac    = '';
        $prevTailId = 0;

        foreach ($files as $file) {
            $name = basename($file);
            $data = (array)json_decode((string)file_get_contents($file), true);
            $mac  = (string)($data['mac'] ?? '');
            unset($data['mac']);

            if ($mac === '' || !hash_equals(
                hash_hmac('sha256', (string)json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $key),
                $mac
            )) {
                $problems[] = "{$name}：签名不匹配，文件可能被替换或密钥已变更";
            }

            if ((string)($data['prev'] ?? '') !== $prevMac) {
                $problems[] = "{$name}：与前一天锚点的串联中断（可能有人删掉了中间某天的锚点）";
            }

            $tailId = (int)($data['tail_id'] ?? 0);
            if ($tailId < $prevTailId) {
                $problems[] = "{$name}：链尾 id 从 {$prevTailId} 倒退到 {$tailId}，库内日志可能被整段删除后重放";
            }

            $prevMac    = $mac;
            $prevTailId = $tailId;
        }

        if ($files === []) {
            $problems[] = '锚点目录为空：请先运行 php webman cccms:log-anchor，并把目录同步到库外存储';
        }

        return $problems;
    }

    /** 找最近一个历史锚点的 mac；没有则空串（第一条锚点） */
    private static function previousMac(string $date): string
    {
        $files = glob(self::dir() . DIRECTORY_SEPARATOR . '*.json') ?: [];
        rsort($files, SORT_STRING);

        foreach ($files as $file) {
            if (basename($file, '.json') >= $date) {
                continue;
            }
            $data = (array)json_decode((string)file_get_contents($file), true);

            return (string)($data['mac'] ?? '');
        }

        return '';
    }
}
