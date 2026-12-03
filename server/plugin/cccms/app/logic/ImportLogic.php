<?php

declare(strict_types=1);

namespace plugin\cccms\app\logic;

use plugin\cccms\support\ApiException;
use plugin\cccms\support\Csv;
use plugin\cccms\support\ErrorCode;
use plugin\cccms\support\I18n;
use plugin\cccms\support\Import\Registry;
use plugin\cccms\support\Import\Validator;
use plugin\cccms\support\ImportTask;
use Webman\Http\Response;
use Webman\Http\UploadFile;

/**
 * 统一导入的四个动作（模板 / 校验 / 执行 / 状态与结果）。
 *
 * 分成「框架」和「定义」两层：
 *   - 本类只做编排，不知道任何业务字段；
 *   - 业务差异全在 `support\Import\Registry` 的 `Definition` 与对应 `Handler` 里。
 * 新增一个导入 = 注册一个定义 + 写一个执行器，不需要动本类与控制器。
 */
final class ImportLogic
{
    /** 校验响应里最多回多少条错误：几千行的报告写在文件里，接口只给用户看开头 */
    public const ERROR_LINES = 100;

    /** 模板下载（CSV，含表头与示例行） */
    public static function template(string $type): Response
    {
        $def = Registry::get($type);

        return Csv::download($def->title, $def->headers(), $def->sample);
    }

    /**
     * 校验上传的文件，返回令牌与行级错误。
     *
     * 为什么要落盘并回令牌：用户看到错误后要改表重传，改好的表再走一次校验；
     * 全对之后「执行」只需要带令牌，不必把同一个文件再传一遍。
     *
     * @return array<string,mixed>
     */
    public static function validate(string $type, ?UploadFile $file): array
    {
        $def = Registry::get($type);
        if ($file === null) {
            throw new ApiException(I18n::t('import.file_required'), ErrorCode::PARAM_INVALID);
        }

        $token  = ImportTask::store($file);
        $parsed = Csv::parsePath(ImportTask::sourcePath($token));
        $result = Validator::run($def, $parsed['headers'], $parsed['rows']);

        return [
            'token' => $token,
            'type' => $type,
            'total' => $result['total'],
            'valid' => count($result['rows']),
            'invalid' => $result['total'] - count($result['rows']),
            'errors' => array_slice($result['errors'], 0, self::ERROR_LINES),
            'truncated' => count($result['errors']) > self::ERROR_LINES,
        ];
    }

    /**
     * 把已校验的文件投递成异步作业。
     *
     * @return array{id:int}
     */
    public static function execute(string $type, string $token): array
    {
        return ['id' => ImportTask::push(Registry::get($type), $token)];
    }
}
