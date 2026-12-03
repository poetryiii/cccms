<?php

declare(strict_types=1);

use plugin\cccms\support\ApiException;
use plugin\cccms\support\Csv;
use plugin\cccms\support\Import\Definition;
use plugin\cccms\support\Import\Registry;
use plugin\cccms\support\Import\Report;
use plugin\cccms\support\Import\Validator;
use plugin\cccms\support\ImportTask;
use think\facade\Db;

/**
 * 统一导入框架（序号 48）：定义 / 行级校验 / 结果归档 / 异步执行。
 *
 * 校验与归档是纯函数，不依赖库；最后一条是**真实执行**（写 `sys_dict_type` /
 * `sys_dict_data`），要跑就得连库，连不上按约定跳过。
 */
return static function (): void {
    suite('统一导入框架');

    $definition = new Definition(
        type: 'test:item',
        title: '测试导入',
        columns: [
            ['name' => 'code', 'label' => '编码', 'required' => true, 'max' => 4, 'unique' => true],
            ['name' => 'label', 'label' => '名称', 'required' => true],
            ['name' => 'sort', 'label' => '排序', 'type' => 'int'],
            ['name' => 'enabled', 'label' => '启用', 'type' => 'bool'],
            ['name' => 'kind', 'label' => '类型', 'type' => 'enum', 'enum' => ['1' => '单选', '2' => '多选']],
        ],
        handler: \plugin\cccms\app\logic\DictItemImportHandler::class,
        sample: [['A001', '示例', '1', '是', '单选']],
    );

    $headers = ['编码', '名称', '排序', '启用', '类型'];

    test('表头缺必填列直接拒绝整张表', function () use ($definition): void {
        $threw = false;
        try {
            Validator::run($definition, ['名称', '排序'], [['名称' => 'x', '排序' => '1']]);
        } catch (ApiException $e) {
            $threw = true;
            ok(str_contains($e->getMessage(), '编码'), '错误信息应点出缺的列，实际：' . $e->getMessage());
        }
        ok($threw, '缺必填列时必须抛异常，而不是逐行报错');
    });

    test('行级错误能定位到行号、列与原因', function () use ($definition, $headers): void {
        $rows = [
            ['编码' => 'A001', '名称' => '合格行', '排序' => '1', '启用' => '是', '类型' => '单选'],
            ['编码' => '', '名称' => '缺编码', '排序' => '1', '启用' => '是', '类型' => '单选'],
            ['编码' => 'A002', '名称' => '排序非数字', '排序' => 'x', '启用' => '是', '类型' => '单选'],
            ['编码' => 'A003', '名称' => '枚举非法', '排序' => '1', '启用' => '是', '类型' => '乱写'],
            ['编码' => 'ABCDE', '名称' => '超长编码', '排序' => '1', '启用' => '是', '类型' => '单选'],
            ['编码' => 'A001', '名称' => '文件内重复', '排序' => '1', '启用' => '是', '类型' => '单选'],
        ];

        $result = Validator::run($definition, $headers, $rows);

        same(6, $result['total'], '6 行都应计入总数');
        same(1, count($result['rows']), '只有第一行合格');
        same('A001', $result['rows'][0]['data']['code']);

        $byLine = [];
        foreach ($result['errors'] as $error) {
            $byLine[$error['row']][] = $error['message'];
        }
        ok(isset($byLine[3]), '第 3 行（表头后第二行）缺必填列');
        ok(isset($byLine[4]) && str_contains(implode('', $byLine[4]), '整数'), '第 4 行排序应报非整数');
        ok(isset($byLine[5]) && str_contains(implode('', $byLine[5]), '单选'), '第 5 行枚举错误应列出可选值');
        ok(isset($byLine[6]) && str_contains(implode('', $byLine[6]), '超长'), '第 6 行应报超长');
        ok(isset($byLine[7]) && str_contains(implode('', $byLine[7]), '重复'), '第 7 行应报文件内重复');
    });

    test('枚举按文案填、布尔按是/否填都能规范化', function () use ($definition, $headers): void {
        $rows = [
            ['编码' => 'B001', '名称' => '多选', '排序' => '2', '启用' => '否', '类型' => '多选'],
            ['编码' => 'B002', '名称' => '按值填', '排序' => '', '启用' => '1', '类型' => '2'],
        ];

        $result = Validator::run($definition, $headers, $rows);

        same(2, count($result['rows']), '两行都应通过校验');
        same('2', $result['rows'][0]['data']['kind'], '枚举文案应换成值');
        same('0', $result['rows'][0]['data']['enabled'], '「否」应规范化为 0');
        same('1', $result['rows'][1]['data']['enabled'], '「1」应规范化为 1');
        same('', $result['rows'][1]['data']['sort'], '可空整数列留空仍是空串');
        same('2', $result['rows'][1]['data']['kind'], '直接填值也应认');
    });

    test('列顺序可调整，空行跳过，name 当表头也认', function () use ($definition): void {
        // 用户把列挪了位置，且直接用程序列名作表头
        $result = Validator::run(
            $definition,
            ['kind', 'code', 'label'],
            [
                ['kind' => '单选', 'code' => 'C001', 'label' => '第一行'],
                ['kind' => '', 'code' => '', 'label' => ''],          // 整行空白
                ['kind' => '多选', 'code' => 'C002', 'label' => '第二行'],
            ]
        );

        same(2, $result['total'], '空白行不该计入总数');
        same(2, count($result['rows']));
        same('C001', $result['rows'][0]['data']['code']);
        same('1', $result['rows'][0]['data']['kind']);
    });

    test('报告归档：CSV 带 BOM，汇总可读回，键不合法被拒', function (): void {
        $key = bin2hex(random_bytes(8));   // 16 位，符合键白名单
        try {
            $summary = ['type' => 'test:item', 'total' => 2, 'valid' => 1, 'success' => 1, 'skip' => 0, 'rejected' => 1, 'failed' => 1];
            $path    = Report::write($key, $summary, [
                ['row' => 3, 'column' => '编码', 'value' => '', 'message' => '不能为空'],
            ]);

            ok(str_starts_with($path, 'imports/'), '报告应落在 runtime/imports 下，实际：' . $path);
            ok(Report::exists($key), '报告文件应存在');

            $read = Report::summary($key);
            ok(is_array($read), '汇总应能读回');
            same(1, (int)$read['errors'], '汇总里的错误条数应与报告一致');

            $content = (string)file_get_contents(runtime_path() . '/' . $path);
            ok(str_starts_with($content, "\xEF\xBB\xBF"), '报告应带 UTF-8 BOM');
            ok(str_contains($content, '不能为空'), '报告应包含错误原因');
        } finally {
            foreach (['csv', 'json'] as $ext) {
                @unlink(runtime_path() . '/imports/' . $key . '.' . $ext);
            }
        }

        // 归档键会拼进路径，非法键必须拒绝
        $threw = false;
        try {
            Report::summary('../../etc/passwd');
        } catch (ApiException) {
            $threw = true;
        }
        ok($threw, '非法归档键必须被拒绝');
    });

    test('源文件令牌白名单与存在性', function (): void {
        $bad = false;
        try {
            ImportTask::sourcePath('../config/database.php');
        } catch (ApiException) {
            $bad = true;
        }
        ok($bad, '非 32 位十六进制令牌必须拒绝');

        $missing = false;
        try {
            ImportTask::sourcePath(bin2hex(random_bytes(16)));
        } catch (ApiException) {
            $missing = true;
        }
        ok($missing, '令牌合法但文件不存在时应报过期');
    });

    test('Csv::parsePath 与 encode 往返一致（异步执行读同一份文件）', function (): void {
        $token = bin2hex(random_bytes(16));
        $dir   = runtime_path() . '/' . ImportTask::SOURCE_DIR;
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        $file = $dir . '/' . $token . '.csv';
        file_put_contents($file, Csv::encode(['编码', '名称'], [['A001', '第一行'], ['A002', '第二行']]));

        try {
            $parsed = Csv::parsePath(ImportTask::sourcePath($token));
            same(['编码', '名称'], $parsed['headers'], '表头应原样读回（BOM 已剥离）');
            same('第一行', $parsed['rows'][0]['名称']);
            same(2, count($parsed['rows']));
        } finally {
            @unlink($file);
        }
    });

    test('内置定义与未知类型', function (): void {
        $def = Registry::get('cccms:dict_item');
        same('cccms:dict_item', $def->type);
        ok(in_array('type_code', $def->names, true), '字典项导入应要求类型编码列');
        ok($def->required('value'), '值必填');
        same(count($def->labels), count($def->names), '表头与列名个数应一致');

        $threw = false;
        try {
            Registry::get('nope:nothing');
        } catch (ApiException) {
            $threw = true;
        }
        ok($threw, '未注册的类型必须拒绝，不能回落到通用导入');
    });

    test('真实执行：新建 / 跳过重复 / 未知类型三种结果', function (): void {
        $code  = 'itest_imp_' . substr(bin2hex(random_bytes(4)), 0, 8);
        $token = bin2hex(random_bytes(16));
        $dir   = runtime_path() . '/' . ImportTask::SOURCE_DIR;
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        // 分类不是必填：本地库不一定有字典分类表，固定挂 0 更稳
        $typeId = (int)Db::name('dict_type')->insertGetId([
            'category_id' => 0,
            'name' => $code,
            'type' => $code,
            'status' => 1,
            'create_time' => date('Y-m-d H:i:s'),
            'update_time' => date('Y-m-d H:i:s'),
        ]);

        // 已存在的值，用于验证「跳过」
        Db::name('dict_data')->insert([
            'type_id' => $typeId,
            'label' => '已存在',
            'value' => 'exists',
            'sort' => 0,
            'status' => 1,
            'create_time' => date('Y-m-d H:i:s'),
            'update_time' => date('Y-m-d H:i:s'),
        ]);

        $file = $dir . '/' . $token . '.csv';
        file_put_contents($file, Csv::encode(
            [I18n_stub('col_dict_type'), I18n_stub('col_label'), I18n_stub('col_value'), I18n_stub('col_sort'), I18n_stub('col_status')],
            [
                [$code, '新增项', 'new1', '1', I18n_stub('status_on')],
                [$code, '已存在', 'exists', '2', I18n_stub('status_on')],
                ['no_such_type_code', '未知类型', 'x1', '3', I18n_stub('status_on')],
            ]
        ));

        try {
            $output  = ImportTask::run(['type' => 'cccms:dict_item', 'token' => $token]);
            $summary = json_decode($output, true);

            ok(is_array($summary), '作业输出应是汇总 JSON，实际：' . $output);
            same(3, (int)$summary['total'], '共 3 行');
            same(1, (int)$summary['success'], '只有第一行能写库');
            same(1, (int)$summary['skip'], '已存在的值应被跳过');
            same(1, (int)$summary['failed'], '未知类型编码应失败');
            same(1, (int)Db::name('dict_data')->where('type_id', $typeId)->where('value', 'new1')->count(), '新值应真的写进库');

            // 报告里应能定位到失败的那一行（行号 4 = 第 3 条数据），且带上原始值
            $report = (string)file_get_contents(runtime_path() . '/imports/' . $token . '.csv');
            ok(str_contains($report, 'no_such_type_code'), '报告应带上失败行的原始值');
            ok(preg_match('/^4,/m', $report) === 1, '报告应给出行号，实际：' . $report);
        } finally {
            Db::name('dict_data')->where('type_id', $typeId)->delete();
            Db::name('dict_type')->where('id', $typeId)->delete();
            foreach (['csv', 'json'] as $ext) {
                @unlink(runtime_path() . '/imports/' . $token . '.' . $ext);
            }
            @unlink($file);
        }
    }, true);
};

/**
 * 按当前语言取文案：表头随语言变，写死中文会在英文环境失败。
 */
function I18n_stub(string $key): string
{
    return \plugin\cccms\support\I18n::t('import.' . $key);
}
