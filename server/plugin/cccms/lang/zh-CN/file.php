<?php

declare(strict_types=1);

/** 附件管理模块文案。 */
return [
    'not_found'            => '附件不存在',
    'file_required'        => '请选择文件',
    'uploaded'             => '上传成功',
    'no_permission'        => '无权删除该附件',
    // 附件挂载：业务对象标识非法（owner_type 必须是 插件:模块，owner_id 必须为正整数）
    'owner_invalid'        => '业务对象标识非法（插件:模块 + 正整数）',
    'move_select_required' => '请选择要移动的附件',
    'category_not_found'   => '目标分类不存在',
    'file_name_required'   => '缺少文件名',
    'file_empty'           => '文件为空',
    'chunk_size_exceeded'  => '文件超出大小限制（最大 {max}MB）',
    'chunk_count_invalid'  => '分片数量非法（应为 1 ~ {max} 片）',
    'chunk_dir_failed'     => '创建分片目录失败，请检查 runtime 权限',
    'chunk_index_invalid'  => '分片序号非法（应为 0 ~ {max}）',
    'chunk_upload_failed'  => '分片上传失败，请重试该片',
    'chunk_too_large'      => '单个分片超出上限（最大 {max}MB）',
    'chunk_missing'        => '还差 {count} 个分片，请续传',
    'chunk_size_mismatch'  => '大小不符：{actual}≠{expected}',
    'chunk_hash_mismatch'  => '哈希不符，可能分片损坏，请重新上传',
    'chunk_merge_failed'   => '合并分片失败，请重试',
    'chunk_redis_required' => '分片上传需要 Redis 可用',
    'upload_session_invalid' => '上传会话非法',
    'upload_session_expired' => '上传会话不存在或已过期，请重新上传',
];
