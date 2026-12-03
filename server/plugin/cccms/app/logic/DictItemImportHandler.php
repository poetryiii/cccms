<?php

declare(strict_types=1);

namespace plugin\cccms\app\logic;

use plugin\cccms\support\ApiException;
use plugin\cccms\support\I18n;
use plugin\cccms\support\Import\Handler;
use plugin\cccms\support\SoftDelete;

/**
 * 字典项导入的执行器（统一导入框架的第一个真实消费者）。
 *
 * 为什么拿字典项做首个消费者：
 *   - 它是**幂等**的：同一个值重复导入只是被跳过，不会像用户/订单那样产生副作用；
 *   - 它自带枚举与唯一性，正好把「枚举按文案抄也能认」「文件内查重」「库里查重」三条路径都跑一遍。
 *
 * 逐行写库、不包大事务：一行失败不该回滚其他行（导入的语义是「能进的先进，
 * 剩下的按报告改完再导一次」）。单行失败由 `DictLogic::dataCreate()` 抛出的
 * `ApiException` 转成报告里的一行，**整批**失败（表被删、租户不对）才会冒泡成异常。
 */
final class DictItemImportHandler implements Handler
{
    public function execute(array $rows): array
    {
        $typeIds  = [];   // 类型编码 => 类型 ID（0 = 不存在）
        $existing = [];   // 类型 ID => [值 => true]，库内已存在的值，避免逐行查库

        $success = 0;
        $skip    = 0;
        $failed  = [];

        foreach ($rows as $row) {
            $line = (int)$row['line'];
            $data = $row['data'];

            $code  = trim((string)($data['type_code'] ?? ''));
            $value = trim((string)($data['value'] ?? ''));

            if (!array_key_exists($code, $typeIds)) {
                // 类型标识列叫 `type`（唯一键 `uk_type` 就建在它上面），不是 `code`
                $typeIds[$code] = (int)(\think\facade\Db::name('dict_type')->where('type', $code)->value('id') ?: 0);
            }
            $typeId = $typeIds[$code];
            if ($typeId <= 0) {
                $failed[] = [
                    'row' => $line,
                    'column' => I18n::t('import.col_dict_type'),
                    'value' => $code,
                    'message' => I18n::t('import.dict_type_missing', ['code' => $code]),
                ];
                continue;
            }

            if (!isset($existing[$typeId])) {
                $existing[$typeId] = array_fill_keys(
                    array_map('strval', SoftDelete::scope(\think\facade\Db::name('dict_data'), false)
                        ->where('type_id', $typeId)
                        ->column('value')),
                    true
                );
            }
            if (isset($existing[$typeId][$value])) {
                $skip++;
                continue;
            }

            try {
                DictLogic::dataCreate([
                    'type_id' => $typeId,
                    'label' => (string)($data['label'] ?? ''),
                    'value' => $value,
                    'sort' => (int)($data['sort'] ?? 0),
                    // 空值不当作「停用」：模板里没填这一列时应该给启用
                    'status' => (string)($data['status'] ?? '') === '' ? 1 : (int)$data['status'],
                ]);
                $existing[$typeId][$value] = true;
                $success++;
            } catch (ApiException $e) {
                $failed[] = [
                    'row' => $line,
                    'column' => I18n::t('import.col_value'),
                    'value' => $value,
                    'message' => $e->getMessage(),
                ];
            }
        }

        return ['success' => $success, 'skip' => $skip, 'failed' => $failed];
    }
}
