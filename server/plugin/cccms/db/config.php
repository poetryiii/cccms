<?php

declare(strict_types=1);

/*
 * CCCMS 框架 · 配置项声明（「配置管理 → 框架」Tab 的来源）。
 *
 * 同步：php webman cccms:refresh --scope=config
 *
 * ## 什么放这里
 *
 * 只放**运行期才需要、且运维可能要按部署调**的参数。它们由后台改、秒级生效，
 * 默认值只在下面的 `value` 里定义一份。
 *
 * ## 什么不放这里
 *
 * 框架级 / 部署级键一律不进这里，它们只能来自环境变量或 `config/*.php`：
 *   - 进程启动参数：端口、实例号、APP_ENV/APP_DEBUG、LOG_FORMAT（装配日志时要读）
 *   - 连接参数：DB_*、REDIS_*（连库之前就要用）
 *   - 密钥：JWT_SECRET、DATA_ENCRYPT_KEY、AUDIT_SIGNING_KEY（进库等于让备份泄密）
 *   - 机器本地路径：CA 包、ffmpeg/ffprobe、mysqldump、git
 *   - 安全否决开关：CCCMS_TERMINAL_ENABLE / CCCMS_UPGRADE_ENABLE / CCCMS_GENERATOR_ENABLE
 *     （设计上要求「拿到后台超管也开不了」，必须动服务器文件 + 重启）
 *
 * 分层与优先级见 `.env.example` 头部。
 *
 * ## 字段约定（与 ConfigSyncer::normalize 一一对应）
 *
 *   name / title / type / value / options / group / sort / admin_only / remark
 *
 * DB 里没值（全新库未同步 / DB 故障 / CLI）时，调用方用
 * `PluginConfig::declared('cccms', '{键}')` 回落到本文件的 `value`。
 */
return [
    // ------------------------------------------------------------------
    // 日志归档（cccms:log-archive 与定时任务 LogArchiveTask）
    //
    // 破坏性操作：上传到存储成功后才删主库记录，所以默认值保守，
    // 且 LogArchiver 会再强制天数下限 7。
    // ------------------------------------------------------------------
    [
        'name'   => 'plugin.cccms.log_archive_days',
        'title'  => '归档天数',
        'type'   => 'input-number',
        'value'  => 30,
        'group'  => '日志归档',
        'sort'   => 1,
        'remark' => '归档「创建时间早于 N 天」的日志，归档成功后删主库记录。下限 7 天，改小于 7 无效。',
    ],
    [
        'name'   => 'plugin.cccms.log_archive_batch',
        'title'  => '每批条数',
        'type'   => 'input-number',
        'value'  => 1000,
        'group'  => '日志归档',
        'sort'   => 2,
        'remark' => '每批处理条数，避免一次把全表拉进内存。上限 50000。',
    ],
    [
        'name'   => 'plugin.cccms.log_archive_driver',
        'title'  => '归档存储驱动',
        'type'   => 'select',
        'value'  => '',
        'options' => [
            ['label' => '跟随上传配置', 'value' => ''],
            ['label' => '本地', 'value' => 'local'],
            ['label' => '阿里云 OSS', 'value' => 'oss'],
            ['label' => '腾讯云 COS', 'value' => 'cos'],
            ['label' => '七牛云', 'value' => 'qiniu'],
            ['label' => 'TOS 对象存储', 'value' => 'tos'],
        ],
        'group'  => '日志归档',
        'sort'   => 3,
        'remark' => '留空 = 跟随「上传」里当前生效的驱动。该驱动必须已在后台上传配置中配好凭证。',
    ],
    [
        'name'   => 'plugin.cccms.log_archive_path',
        'title'  => '对象存储路径前缀',
        'type'   => 'input',
        'value'  => 'log-archive',
        'group'  => '日志归档',
        'sort'   => 4,
        'remark' => '归档文件在存储桶里的目录前缀，例如 log-archive/2026/11/。',
    ],
];
