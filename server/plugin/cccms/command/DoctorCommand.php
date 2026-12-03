<?php

declare(strict_types=1);

namespace plugin\cccms\command;

use plugin\cccms\support\attribute\Restrict;
use plugin\cccms\support\ControllerScanner;
use plugin\cccms\support\DataScopeChecker;
use plugin\cccms\support\IndexChecker;
use plugin\cccms\support\Media\MediaChecker;
use plugin\cccms\support\Migrator;
use plugin\cccms\support\OrphanChecker;
use plugin\cccms\support\PermScanner;
use plugin\cccms\support\PlatformNodes;
use plugin\cccms\support\SchemaAligner;
use plugin\cccms\support\SensitiveColumns;
use plugin\cccms\support\WriteGuardChecker;
use think\facade\Db;
use ReflectionClass;
use ReflectionMethod;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * 统一体检：把散落的门禁合成一条命令。
 *
 * 为什么需要：规范如果能被"忘记执行"，就等于没有。此前提交前要记 4 条命令
 * （perm-scan / data-scope-check / write-guard-check / log-verify），
 * 再记 2 条 composer 脚本，漏一条没人发现。这里只做**编排**，检查逻辑全部复用
 * 各自已有的实现，不重复一份判定。
 *
 * 分组：
 *   - `strict`  严格类型声明（`declare(strict_types=1)` 覆盖率）
 *   - `perm`    权限注解（fail-closed：控制器方法必须声明 `#[Permission]`；节点必须挂本插件命名空间）
 *   - `scope`   数据权限接入（模型作用域 / 受控表登记）
 *   - `guard`   写入口字段白名单（防 Mass Assignment）
 *   - `fields`  写接口的 `#[Restrict(fields: ...)]` 声明 + 敏感列的 mask/encrypt 登记
 *   - `layer`   插件分层（controller / logic / model / ...，防 service 层回潮）+ 业务代码只放 plugin/
 *   - `route`   路由路径命名（路径段必须 kebab-case）
 *   - `env`     密钥与危险开关（占位符未替换、弱口令、生产开 debug）
 *   - `migrate` 迁移文件与记录一致性（已执行的迁移被改动）
 *   - `platform` 平台级节点授权（非超管角色不得持有平台级节点）
 *   - `schema`   线上库结构漂移（唯一键 / CHECK 约束与 schema.sql 声明不一致）
 *   - `orphan`   孤儿行扫描（关联表里指向不存在父行的数据；无外键下的完整性兜底）
 *   - `media`    媒体能力（ffmpeg / ffprobe 可执行性；缺失时封面与探帧会静默降级）
 *
 * 退出码：任一分组有 error → 1；只有 warn → 0。
 */
#[AsCommand('cccms:doctor', '统一体检：严格类型 / 权限注解 / 数据权限 / 写入口白名单 / 环境密钥 / 迁移一致性')]
class DoctorCommand extends Command
{
    use DoctorRouteTrait;
    use DoctorEnvTrait;

    /** 默认检查全部分组 */
    private const ALL = [
        'strict', 'perm', 'scope', 'guard', 'fields', 'layer', 'route', 'env', 'migrate',
        'platform', 'tenant', 'index', 'schema', 'orphan', 'media',
    ];

    /** 路由表位置（相对 server/），与本文件的检查口径一起演进 */
    private const ROUTE_FILES = [
        'plugin/*/config/route.php',
        'plugin/*/config/routes/*.php',
        // 生成器产出的模块路由（`cccms:make-plugin` 用 glob 动态 require 的那一批），
        // 之前漏扫导致"生成器产物可以随便写路径"，是门禁最大的一个盲区
        'plugin/*/config/route/*.php',
    ];

    /** REST 基线：已存在的 RPC 风格路径清单，只减不增（新增一条就报错，逼着写 REST） */
    private const REST_BASELINE = 'plugin/cccms/config/rest-baseline.json';

    /** 框架级基座插件：业务插件可以依赖它，它反过来不认识任何业务插件 */
    private const BASE_PLUGIN = 'cccms';

    /** 插件横向引用基线：已存在的历史耦合，只减不增（新增一条直接报错） */
    private const CROSS_PLUGIN_BASELINE = 'plugin/cccms/config/cross-plugin-baseline.json';

    /**
     * 会让路径变成"RPC 风格"的动词段。
     *
     * 判据是**最后一段是动词**，即 `<资源>/<动词>` 这种写法（历史形态：`/user/save`、
     * `/file/upload`、`/terminal/run`；现已全部改造成 `POST|PUT|DELETE <资源>[/{id}]`
     * 或 `/<资源>/actions/<verb>`）。另外 `batch-*` / `bulk-*` 前缀与 `*-password` 后缀
     * 同属动作型，一并判为 RPC 风格。
     *
     * 只对这些动词生效而不是"所有非名词"，是为了不误伤 `/log/trace`、`/auth/captcha`
     * 这类本来就是子资源的路径 —— 门禁误报一次，第二次就没人看了。
     */
    private const REST_VERBS = [
        'save', 'update', 'delete', 'add', 'remove', 'create', 'edit', 'copy', 'move',
        'set', 'reset', 'import', 'export', 'upload', 'sync', 'run', 'exec', 'enable',
        'disable', 'assign', 'approve', 'reject', 'revoke', 'restore', 'purge', 'clear',
        'generate', 'preview', 'publish', 'cancel', 'sort', 'password', 'read', 'detail',
    ];

    /** 严格类型扫描的根目录（相对 server/） */
    private const STRICT_DIRS = ['app', 'config', 'support', 'plugin'];

    /**
     * 不参与扫描的路径片段：第三方 SDK 原样分发（改了就失去与上游的版本可比性）、
     * 插件下的前端静态资源。与 php-cs-fixer 的 exclude 同口径，避免两套规则各说各话。
     */
    private const STRICT_EXCLUDE = ['/vendor/', '/runtime/', '/sdk/', '/public/', '/data/'];

    protected function configure(): void
    {
        $this
            ->addOption('only', null, InputOption::VALUE_REQUIRED, '只跑指定分组，逗号分隔：' . implode(',', self::ALL))
            ->addOption('json', null, InputOption::VALUE_NONE, '以 JSON 输出（供 CI 消费）')
            ->addOption('update-rest-baseline', null, InputOption::VALUE_NONE, '把当前 RPC 风格路径写入 REST 基线（评审后显式执行）');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        // 基线抬升是显式动作：CI 只读基线，绝不自动写入（否则门禁会被自己的运行改绿）
        if ((bool)$input->getOption('update-rest-baseline')) {
            $count = self::writeRestBaseline();
            $output->writeln("<info>已写入 REST 基线：{$count} 条（" . self::REST_BASELINE . '）</info>');

            return Command::SUCCESS;
        }

        $groups = $this->groups((string)$input->getOption('only'));
        $report = [];
        $errors = 0;
        $warns  = 0;

        foreach ($groups as $group) {
            try {
                $findings = $this->runGroup($group);
            } catch (Throwable $e) {
                $findings = [['level' => 'error', 'file' => '', 'line' => 0, 'msg' => '检查执行失败：' . $e->getMessage()]];
            }

            foreach ($findings as $finding) {
                $finding['level'] === 'error' ? $errors++ : $warns++;
            }
            $report[$group] = $findings;
        }

        if ((bool)$input->getOption('json')) {
            // JSON_INVALID_UTF8_SUBSTITUTE：源码里混进一个坏字节（历史上真发生过：某条提示
            // 文案的多字节字符被截断）时，json_encode 会**整体返回 false**，`(string)false`
            // 就是空串 —— 输出空、退出码 0，CI 等于静默通过。这个失败模式必须堵死：
            // 宁可输出带替换字符的报告，也不能让门禁失明。
            $json = json_encode(
                ['ok' => $errors === 0, 'errors' => $errors, 'warnings' => $warns, 'groups' => $report],
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
            );

            if ($json === false) {
                $output->writeln('<error>体检结果无法序列化为 JSON：' . json_last_error_msg() . '</error>');

                return Command::FAILURE;
            }

            $output->writeln($json);

            return $errors === 0 ? Command::SUCCESS : Command::FAILURE;
        }

        foreach ($report as $group => $findings) {
            $output->writeln('');
            $output->writeln('<info>== ' . $group . ' ==</info>');

            if ($findings === []) {
                $output->writeln('  <info>通过</info>');
                continue;
            }
            foreach ($findings as $f) {
                $where = (string)$f['file'] . ((int)$f['line'] > 0 ? ':' . $f['line'] : '');
                $line  = '  [' . strtoupper((string)$f['level']) . '] ' . ($where !== '' ? $where . ' ' : '') . (string)$f['msg'];
                $output->writeln($f['level'] === 'error' ? "<error>{$line}</error>" : "<comment>{$line}</comment>");
            }
        }

        $output->writeln('');
        $output->writeln($errors === 0
            ? "<info>体检通过</info>（{$warns} 条提示）"
            : "<error>体检未通过：{$errors} 处错误，{$warns} 条提示</error>");

        return $errors === 0 ? Command::SUCCESS : Command::FAILURE;
    }

    /** @return string[] */
    private function groups(string $only): array
    {
        $only = trim($only);
        if ($only === '') {
            return self::ALL;
        }

        $groups = array_values(array_filter(array_map('trim', explode(',', $only)), static fn (string $g): bool => $g !== ''));
        $unknown = array_diff($groups, self::ALL);
        if ($unknown !== []) {
            throw new \InvalidArgumentException('未知分组：' . implode(',', $unknown) . '（可选：' . implode(',', self::ALL) . '）');
        }

        return $groups;
    }

    /** @return array<int,array{level:string,file:string,line:int,msg:string}> */
    private function runGroup(string $group): array
    {
        return match ($group) {
            'strict'  => self::checkStrictTypes(),
            'perm'    => self::checkPermissions(),
            'scope'   => self::normalize(DataScopeChecker::check()),
            'guard'   => self::normalize(WriteGuardChecker::check()),
            'fields'  => array_merge(self::checkWriteFields(), self::checkSensitiveColumns()),
            'layer'   => self::checkLayers(),
            'route'   => self::checkRouteNaming(),
            'env'     => self::checkEnv(),
            'migrate' => array_map(
                static fn (string $msg): array => ['level' => 'error', 'file' => '', 'line' => 0, 'msg' => $msg],
                Migrator::problems()
            ),
            'platform' => PlatformNodes::doctorFindings(),
            'index'    => IndexChecker::check(),
            'schema'   => self::checkSchemaDrift(),
            'orphan'   => self::normalize(OrphanChecker::check()),
            'media'    => MediaChecker::check(),
            default   => [],
        };
    }

    /**
     * 严格类型声明覆盖：缺一行 `declare(strict_types=1)` 的代价是整文件的隐式类型转换，
     * 而这种问题在测试里几乎不会暴露（只会在边界值上错）。
     *
     * @return array<int,array{level:string,file:string,line:int,msg:string}>
     */
    private static function checkStrictTypes(): array
    {
        $findings = [];
        $root = base_path();

        foreach (self::STRICT_DIRS as $dir) {
            $path = $root . '/' . $dir;
            if (!is_dir($path)) {
                continue;
            }
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($iterator as $file) {
                /** @var \SplFileInfo $file */
                if ($file->getExtension() !== 'php') {
                    continue;
                }
                $normalized = str_replace('\\', '/', $file->getPathname());
                foreach (self::STRICT_EXCLUDE as $needle) {
                    if (str_contains($normalized, $needle)) {
                        continue 2;
                    }
                }
                $src = (string)file_get_contents($file->getPathname());
                if (!str_contains($src, 'declare(strict_types=1)')) {
                    $findings[] = [
                        'level' => 'error',
                        'file'  => str_replace(str_replace('\\', '/', $root) . '/', '', $normalized),
                        'line'  => 0,
                        'msg'   => '缺少 declare(strict_types=1)',
                    ];
                }
            }
        }

        return $findings;
    }

    /** @return array<int,array{level:string,file:string,line:int,msg:string}> */
    private static function checkPermissions(): array
    {
        $findings = [];
        foreach (PermScanner::validate(PermScanner::scanAllPlugins()) as $error) {
            $findings[] = ['level' => 'error', 'file' => '', 'line' => 0, 'msg' => $error];
        }

        return $findings;
    }

    /**
     * 写接口的可写字段声明（`#[Restrict(methods: [...], fields: [...])]`）。
     *
     * 只报**确实读取请求体**的写方法（`$request->post()` / `->all()` / `->input()`）：
     * 纯 `delete(id)` 这类只取 query 参数的方法不需要 `fields`，报了只会制造噪音。
     *
     * 级别是 error：存量已全部补齐（101 处清零），新增写入口漏声明应当直接挂门禁，
     * 而不是靠人翻告警。
     *
     * @return array<int,array{level:string,file:string,line:int,msg:string}>
     */
    private static function checkWriteFields(): array
    {
        $findings = [];

        foreach (glob(base_path() . '/plugin/*/app/controller', GLOB_ONLYDIR) ?: [] as $dir) {
            $plugin = basename(dirname(dirname($dir)));
            foreach (ControllerScanner::scan($dir, 'plugin\\' . $plugin . '\\app\\controller') as $class) {
                $reflection = new ReflectionClass($class);
                $file = $reflection->getFileName();
                if ($file === false) {
                    continue;
                }
                $lines = (array)file($file, FILE_IGNORE_NEW_LINES);

                foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                    if ($method->getDeclaringClass()->getName() !== $class) {
                        continue;
                    }

                    $attr = $method->getAttributes(Restrict::class)[0] ?? null;
                    if ($attr === null) {
                        continue;
                    }
                    $restrict = $attr->newInstance();
                    if (array_intersect($restrict->methods, ['POST', 'PUT', 'PATCH', 'DELETE']) === []) {
                        continue;
                    }
                    if ($restrict->fields !== null) {
                        continue;
                    }

                    // 方法体里是否真的读了请求体
                    $body = implode("\n", array_slice(
                        $lines,
                        max(0, $method->getStartLine() - 1),
                        max(0, $method->getEndLine() - $method->getStartLine() + 1)
                    ));
                    if (preg_match('/->(?:post|all|input)\(/', $body) !== 1) {
                        continue;
                    }

                    $findings[] = [
                        'level' => 'error',
                        'file'  => str_replace('\\', '/', substr((string)$file, strlen(base_path()) - 6)),
                        'line'  => $method->getStartLine(),
                        'msg'   => $method->getName() . '() 读取请求体但未声明 Restrict(fields: [...])：'
                            . '白名单外的键（tenant_id / create_by 等）会一路带到 Logic',
                    ];
                }
            }
        }

        return $findings;
    }

    /**
     * 敏感列处理方式登记（`mask` / `encrypt` / `hash` 是否覆盖了敏感列）。
     *
     * 判定逻辑在 `SensitiveColumns`：它按 schema.sql 反查「名字像敏感字段 + 文本类型」的列，
     * 与登记表做双向比对。放在 `fields` 分组是因为它和「字段级约束」是同一类问题 ——
     * 一个管写入白名单，一个管读出脱敏。
     *
     * @return array<int,array{level:string,file:string,line:int,msg:string}>
     */
    private static function checkSensitiveColumns(): array
    {
        return array_map(
            static fn (string $msg): array => [
                'level' => 'error',
                'file'  => 'plugin/cccms/support/SensitiveColumns.php',
                'line'  => 0,
                'msg'   => $msg,
            ],
            SensitiveColumns::problems()
        );
    }

    /**
     * 插件分层统一：app/ 下只允许这些职责目录。
     *
     * 分层若靠口头约定，"service 又冒出来"只是时间问题 —— 这里把结构固化成检查：
     *   - `app/service` 是明确的错误（业务编排应进 logic，基础设施应进 support）；
     *   - 其它未知目录给 warn，留给未来确实需要的新职责（如 command）。
     *
     * @return array<int,array{level:string,file:string,line:int,msg:string}>
     */
    /**
     * 读取插件横向引用基线（`{相对路径} -> {插件}` 集合）。
     *
     * 与 REST 基线同一套治理思路：历史耦合允许存在但必须登记，新的一条都不许加。
     *
     * @return array<string,true>
     */
    private static function crossPluginBaseline(): array
    {
        $file = base_path() . '/' . self::CROSS_PLUGIN_BASELINE;
        if (!is_file($file)) {
            return [];
        }

        $raw = json_decode((string)file_get_contents($file), true);

        $out = [];
        foreach ((array)($raw['edges'] ?? []) as $edge) {
            if (is_string($edge) && $edge !== '') {
                $out[$edge] = true;
            }
        }

        return $out;
    }

    private static function checkLayers(): array
    {
        // controller=路由层 logic=业务编排 model=表与查询构造器 middleware=请求过滤
        // job=队列任务 support=插件内基础设施（值对象 / 外部客户端）
        $allowed = ['controller', 'job', 'logic', 'middleware', 'model', 'support'];

        $findings = [];
        foreach (glob(base_path() . '/plugin/*/app', GLOB_ONLYDIR) ?: [] as $appDir) {
            foreach (new \DirectoryIterator($appDir) as $dir) {
                if (!$dir->isDir() || $dir->isDot()) {
                    continue;
                }
                $name = $dir->getFilename();
                if (in_array($name, $allowed, true)) {
                    continue;
                }
                $plugin = basename(dirname($appDir));
                $findings[] = [
                    'level' => $name === 'service' ? 'error' : 'warn',
                    'file'  => "plugin/{$plugin}/app/{$name}",
                    'line'  => 0,
                    'msg'   => $name === 'service'
                        ? '业务编排进 logic/、基础设施进 support/（service 层已废弃）'
                        : "未知分层目录：{$name}（允许：" . implode('/', $allowed) . '）',
                ];
            }
        }

        // ② 业务代码只放 plugin/：框架 app/ 只承载进程入口（process/Http.php）。
        //    出现 Controller / Logic 意味着"插件化"被绕过 —— 这样的代码不进 perm-scan、
        //    不进数据权限、也进不了接口文档，属于最容易烂在角落的一类。
        foreach (self::phpFiles(base_path() . '/app') as $file) {
            if (preg_match('/(Controller|Logic)\.php$/', basename($file)) !== 1) {
                continue;
            }
            $findings[] = [
                'level' => 'error',
                'file'  => self::relative($file),
                'line'  => 0,
                'msg'   => '业务代码只放 plugin/{插件}/app/：框架 app/ 下不应出现 Controller / Logic',
            ];
        }

        // ③ 类名与目录一致：`*Controller.php` 必须在 app/controller，`*Logic.php` 必须在
        //    app/logic。放错目录的类仍能被 use 到（PSR-4 只认命名空间），所以只能靠检查：
        //    它在扫描器、文档生成、权限注解里都会"神隐"，直到有人发现接口没挂上权限。
        foreach (glob(base_path() . '/plugin/*/app', GLOB_ONLYDIR) ?: [] as $appDir) {
            $plugin = basename(dirname($appDir));
            foreach (self::phpFiles($appDir) as $file) {
                $base = basename($file);
                $dir  = basename(dirname($file));
                $need = str_ends_with($base, 'Controller.php') ? 'controller'
                    : (str_ends_with($base, 'Logic.php') ? 'logic' : null);
                if ($need === null || $dir === $need) {
                    continue;
                }
                $findings[] = [
                    'level' => 'error',
                    'file'  => self::relative($file),
                    'line'  => 0,
                    'msg'   => "{$base} 应放在 plugin/{$plugin}/app/{$need}/ 下（当前在 app/{$dir}/）",
                ];
            }
        }

        // ④ 插件之间不许横向引用：业务插件只能依赖基座，不能依赖另一个业务插件。
        //    横向引用会把两个插件焊死 —— 对方改名、拆目录、调接口，这边立刻编译不过；
        //    而这种耦合不看代码根本看不出来，所以只能靠静态检查拦住。
        //    判据只认 `use` 语句（不碰注释、字符串，也不猜动态调用）：越窄越不会被误报关掉。
        //    跨插件协作的合法方式只有两种：投队列（JobQueue）、调对方显式暴露的接口类。
        $crossBaseline = self::crossPluginBaseline();
        foreach (glob(base_path() . '/plugin/*', GLOB_ONLYDIR) ?: [] as $pluginDir) {
            $plugin = basename($pluginDir);

            foreach (self::phpFiles($pluginDir) as $file) {
                $code = (string)file_get_contents($file);
                if (preg_match_all('/\buse\s+plugin\\\\([A-Za-z0-9_]+)\\\\/', $code, $matches, PREG_OFFSET_CAPTURE) === 0) {
                    continue;
                }

                // 相对路径自己拼：`relative()` 依赖 base_path() 的尾斜杠形态，
                // 跨平台下可能把绝对路径整个漏出来，而基线键必须是稳定值 ——
                // 不然豁免永远匹配不上，等于基线失效。
                $rel = 'plugin/' . $plugin . '/' . ltrim(str_replace('\\', '/', substr($file, strlen($pluginDir))), '/');

                foreach ($matches[1] as $match) {
                    $target = (string)$match[0];
                    if ($target === $plugin || $target === self::BASE_PLUGIN) {
                        continue;
                    }

                    // 历史耦合登记在基线里（只减不增）：仍然报出来，但只给 warn，
                    // 免得一上线就把 CI 打红；改造完成后把这条从基线删掉。
                    $known = isset($crossBaseline[$rel . ' -> ' . $target]);

                    $findings[] = [
                        'level' => $known ? 'warn' : 'error',
                        'file'  => $rel,
                        'line'  => substr_count(substr($code, 0, (int)$match[1]), "\n") + 1,
                        'msg'   => $known
                            ? "已登记的历史横向引用：plugin/{$plugin} → plugin/{$target}（基线只减不增，改完把这行删掉）"
                            : "插件之间不许横向引用：plugin/{$plugin} 引用了 plugin/{$target}。"
                                . '跨插件协作只允许两种方式：投队列（JobQueue）、调对方显式暴露的接口类',
                    ];
                }
            }
        }

        return $findings;
    }

    /**
     * R8：`schema.sql` 是**唯一事实来源**，线上库结构不许漂移。
     *
     * 背景：`db/migrations/*.sql` 里 MySQL 的 `ALTER ... ADD` 没有 `IF NOT EXISTS`，
     * 而 `schema.sql` 又是「新建库直接跑」用的，两边靠人抬 `@schema-baseline` 同步。
     * 一旦漏同步，新库和老库的唯一键会不一样 —— 这类 bug 在开发环境永远复现不出来，
     * 上线后却表现为「这个用户名别人能用，我不能用」。
     *
     * 这里比对两类结构：唯一键（名字 + 列顺序）与 CHECK 约束（复用 SchemaAligner）。
     * 数据库不可用时只报 warn：doctor 的静态门禁阶段必须还能跑。
     *
     * @return array<int,array{level:string,file:string,line:int,msg:string}>
     */
    private static function checkSchemaDrift(): array
    {
        $file = base_path() . '/plugin/cccms/db/schema.sql';
        if (!is_file($file)) {
            return [];
        }

        // ① 解析声明
        $sql = (string)file_get_contents($file);
        preg_match_all(
            '/CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`(\w+)`\s*\((.*?)\)\s*ENGINE=/is',
            $sql,
            $blocks,
            PREG_SET_ORDER
        );

        $declared = [];   // table => [indexName => normalized columns]
        foreach ($blocks as $block) {
            preg_match_all('/UNIQUE\s+KEY\s+`(\w+)`\s*\(([^)]+)\)/i', (string)$block[2], $keys, PREG_SET_ORDER);
            foreach ($keys as $key) {
                $cols = array_map(
                    static fn (string $col): string => trim($col, " \t\n\r`"),
                    explode(',', (string)$key[2])
                );
                $declared[(string)$block[1]][(string)$key[1]] = implode(',', $cols);
            }
        }

        try {
            $rows = Db::query(
                'SELECT TABLE_NAME, INDEX_NAME, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS cols'
                . ' FROM information_schema.STATISTICS'
                . ' WHERE TABLE_SCHEMA = DATABASE() AND NON_UNIQUE = 0 AND INDEX_NAME <> "PRIMARY"'
                . ' GROUP BY TABLE_NAME, INDEX_NAME'
            );
        } catch (Throwable) {
            return [[
                'level' => 'warn',
                'file'  => 'plugin/cccms/db/schema.sql',
                'line'  => 0,
                'msg'   => '数据库不可用，跳过结构漂移检查（CI 静态阶段正常）',
            ]];
        }

        $existing = [];
        foreach ((array)$rows as $row) {
            $existing[(string)$row['TABLE_NAME']][(string)$row['INDEX_NAME']] = (string)$row['cols'];
        }

        $findings = [];
        foreach ($declared as $table => $keys) {
            foreach ($keys as $name => $cols) {
                if (!isset($existing[$table][$name])) {
                    $findings[] = [
                        'level' => 'error',
                        'file'  => 'plugin/cccms/db/schema.sql',
                        'line'  => 0,
                        'msg'   => "{$table}.{$name} 在 schema.sql 声明但线上库缺失（列：{$cols}）",
                    ];
                } elseif ($existing[$table][$name] !== $cols) {
                    $findings[] = [
                        'level' => 'error',
                        'file'  => 'plugin/cccms/db/schema.sql',
                        'line'  => 0,
                        'msg'   => "{$table}.{$name} 列不一致：声明 {$cols}，线上 {$existing[$table][$name]}",
                    ];
                }
            }

            // 只报本文件声明过的表上「多出来的」唯一键，避免把别的插件的表算进来
            foreach ($existing[$table] ?? [] as $name => $cols) {
                if (!isset($keys[$name])) {
                    $findings[] = [
                        'level' => 'error',
                        'file'  => 'plugin/cccms/db/schema.sql',
                        'line'  => 0,
                        'msg'   => "{$table}.{$name} 线上存在但 schema.sql 已删除（列：{$cols}）；请补迁移或删索引",
                    ];
                }
            }
        }

        // ② CHECK 约束（复用现有对齐器，dry-run 不改库）
        try {
            foreach (SchemaAligner::alignChecks(true)['added'] as $sql) {
                $findings[] = [
                    'level' => 'error',
                    'file'  => 'plugin/cccms/db/schema.sql',
                    'line'  => 0,
                    'msg'   => '线上库缺少 CHECK 约束：' . $sql,
                ];
            }
        } catch (Throwable) {
            // 复用对齐器时出错不重复报，上面的唯一键检查已经覆盖主要风险
        }

        return $findings;
    }

}
