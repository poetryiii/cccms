<?php

declare(strict_types=1);

namespace plugin\cccms\support;

/**
 * 平台级定时任务标记。
 *
 * 带这个标记的任务**只能由平台租户创建与执行**，租户管理员既看不到也保存不了。
 *
 * 为什么需要：`sys_crontab` 是租户表，任务目标却是「代码里所有实现 CrontabTask 的类」。
 * 少了这层标记，租户管理员只要拿到 `cccms:crontab` 权限，就能把「整库备份」
 * （`DbBackupTask`）或「清理所有租户日志」（`LogCleanTask`）挂到自己的调度里 ——
 * 前者等于拿到全平台数据快照，后者等于销毁审计证据。
 *
 * 用**空标记接口**而不是给 `CrontabTask` 加方法：后者会让四个插件里所有已有任务类
 * 同时编译失败，而这里只需要给内置的平台任务加一个 `implements`。
 */
interface CrontabPlatformTask
{
}
