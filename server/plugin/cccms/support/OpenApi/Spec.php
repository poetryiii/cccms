<?php

declare(strict_types=1);

namespace plugin\cccms\support\OpenApi;

use plugin\cccms\support\OpenApi;
use plugin\cccms\support\SchemaMeta;

/**
 * OpenAPI 3.1 文档组装：把 `OpenApi::operations()` 的扁平记录翻译成 `paths` / `tags` / `components`。
 *
 * 只做组装，不再推断 —— 参数、主表、枚举都已在 `Params` / `Tables` 里算好，
 * 这一层再把它们拼成 spec 结构。两者混在一起时，改一处 spec 细节要翻过半个参数推断过程。
 */
final class Spec
{
    /**
     * 生成完整的 OpenAPI 3.1 文档。
     *
     * @param  array<int,array<string,mixed>> $operations `OpenApi::operations()` 的结果
     * @return array<string,mixed>
     */
    public static function build(array $operations, string $serverUrl = '/api'): array
    {
        $paths      = [];
        $tags       = [];
        $tagsSeen   = [];
        $usedTables = [];

        foreach ($operations as $item) {
            $group = (string)$item['group'];
            if (!isset($tagsSeen[$group])) {
                $tagsSeen[$group] = true;
                $tags[]           = ['name' => $group, 'description' => Naming::groupTitle($group)];
            }

            $response = [
                'description' => '统一信封：code / message / data',
                'content' => [
                    'application/json' => [
                        'schema' => ['$ref' => '#/components/schemas/Envelope'],
                    ],
                ],
            ];

            // 推断出主表的 GET 接口：data 指向该表的 schema，导入方能看到字段与枚举
            $table = $item['response']['table'] ?? null;
            if ($table !== null) {
                $usedTables[$table] = true;
                $ref                = '#/components/schemas/Table.' . $table;
                $response['description'] = '统一信封；data 为 ' . $table
                    . ' 的行或行数组（按库表结构推断）';
                $response['content']['application/json']['schema'] = [
                    'allOf' => [['$ref' => '#/components/schemas/Envelope']],
                    'properties' => [
                        'data' => [
                            'oneOf' => [
                                ['$ref' => $ref],
                                ['type' => 'array', 'items' => ['$ref' => $ref]],
                            ],
                        ],
                    ],
                ];
            }

            $operation = [
                'operationId' => Naming::operationId($item),
                'summary' => $item['summary'],
                'tags' => [$group],
                'security' => $item['noLogin'] || $item['noAuth'] ? [] : [['bearerAuth' => []]],
                'responses' => ['200' => $response],
            ];

            // 读/写是能力清单的必填列（导出、脱敏、只读角色都按它判），
            // 用扩展字段承载：OpenAPI 没有 operation 级的 readOnly 语义。
            $operation['x-write'] = (bool)$item['write'];

            if ($item['slug'] !== null) {
                $operation['description'] = '权限节点：`' . $item['slug'] . '`';
                $operation['x-permission'] = $item['slug'];
            }
            if ($table !== null) {
                $operation['x-response-table'] = $table;
            }

            $query        = [];
            $body         = [];
            $bodyRequired = [];
            foreach ($item['params'] as $param) {
                $schema = ['type' => $param['type']];
                // 关联数组入参（role_ids / nodes 等）带上元素类型，客户端 codegen 才能生成正确签名
                if (!empty($param['items'])) {
                    $schema['items'] = $param['items'];
                }
                if (!empty($param['enum'])) {
                    $schema['enum']           = array_column($param['enum'], 'value');
                    $schema['x-enum-labels']  = self::enumLabels($param['enum']);
                }

                if ($param['in'] === 'body') {
                    $body[$param['name']] = $schema;
                    if ($param['required']) {
                        $bodyRequired[] = (string)$param['name'];
                    }
                    continue;
                }

                $spec = [
                    'name' => $param['name'],
                    'in' => 'query',
                    'required' => $param['required'],
                    'schema' => $schema,
                ];
                if (!empty($param['description'])) {
                    $spec['description'] = $param['description'];
                }
                $query[] = $spec;
            }
            if ($query !== []) {
                $operation['parameters'] = $query;
            }
            if ($body !== []) {
                $bodySchema = ['type' => 'object', 'properties' => $body];
                // 必填字段写进对象级 required（OpenAPI 没有字段级 required 写法）
                if ($bodyRequired !== []) {
                    $bodySchema['required'] = $bodyRequired;
                }
                $operation['requestBody'] = [
                    'required' => true,
                    'content' => ['application/json' => ['schema' => $bodySchema]],
                ];
            }

            $paths[$item['path']][strtolower((string)$item['method'])] = $operation;
        }

        return [
            'openapi' => OpenApi::SPEC_VERSION,
            'info' => [
                'title' => 'CCCMS 管理接口',
                'version' => '1.0.0',
                'description' => '由插件路由表与控制器权限注解自动生成；参数从方法体静态推断，'
                    . 'unbounded 接口（整包透传）列出的参数来自业务层源码，可能不全。'
                    . '枚举值与返回字段按库表 CHECK 约束 / 列注释推断，见 x-enum-labels 与 Table.* schema。',
            ],
            'servers' => [['url' => $serverUrl, 'description' => '前端默认代理前缀']],
            'tags' => $tags,
            'paths' => $paths,
            'components' => [
                'securitySchemes' => [
                    'bearerAuth' => ['type' => 'http', 'scheme' => 'bearer', 'bearerFormat' => 'JWT'],
                ],
                'schemas' => self::schemas(array_keys($usedTables)),
            ],
        ];
    }

    /**
     * 统一信封 + 本次文档实际引用到的表结构。
     *
     * 只注册「有 GET 接口指向它」的表：把整库表都塞进 spec 既臃肿，也等于把没开放的
     * 内部表结构写进文档。
     *
     * @param  array<int,string> $tables 本次文档用到的表名
     * @return array<string,mixed>
     */
    private static function schemas(array $tables = []): array
    {
        $schemas = [
            'Envelope' => [
                'type' => 'object',
                'required' => ['code', 'message'],
                'properties' => [
                    'code' => ['type' => 'integer', 'description' => '0 = 成功；非 0 为业务错误码'],
                    'message' => ['type' => 'string', 'description' => '提示文案（后端已按请求语言翻译）'],
                    'data' => ['description' => '业务数据，结构随接口而定'],
                    'trace_id' => ['type' => 'string', 'description' => '仅错误响应：请求链路 ID'],
                    'action_id' => ['type' => 'string', 'description' => '仅错误响应：操作 ID'],
                    'session_id' => ['type' => 'string', 'description' => '仅错误响应：会话 ID'],
                ],
            ],
        ];

        foreach ($tables as $table) {
            $properties = [];
            foreach (SchemaMeta::table($table) as $name => $column) {
                $property = ['type' => $column['type']];
                if ($column['comment'] !== '') {
                    $property['description'] = $column['comment'];
                }
                if ($column['enum'] !== []) {
                    $property['enum']           = array_column($column['enum'], 'value');
                    $property['x-enum-labels']  = self::enumLabels($column['enum']);
                }
                $properties[$name] = $property;
            }
            if ($properties === []) {
                continue;
            }

            $schemas['Table.' . $table] = [
                'type' => 'object',
                'description' => '按库表 ' . $table . ' 结构推断（可能含接口未返回的列）',
                'properties' => $properties,
            ];
        }

        return $schemas;
    }

    /**
     * 枚举标签映射：`值 => 说明`（OpenAPI 没有 label 概念，用扩展字段承载）。
     *
     * @param  array<int,array{value:mixed,label:string}> $enum
     * @return array<string,string>
     */
    private static function enumLabels(array $enum): array
    {
        $labels = [];
        foreach ($enum as $option) {
            if (($option['label'] ?? '') !== '') {
                $labels[(string)$option['value']] = (string)$option['label'];
            }
        }

        return $labels;
    }
}
