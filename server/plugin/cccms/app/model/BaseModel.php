<?php

declare(strict_types=1);

namespace plugin\cccms\app\model;

use InvalidArgumentException;
use plugin\cccms\support\DataScope;
use plugin\cccms\support\PermissionCache;
use think\db\BaseQuery;
use think\Model;
use think\model\concern\SoftDelete;

/**
 * 模型基类（表名省略 sys_ 前缀，由连接配置补全）。
 *
 * 数据权限默认接入：查询与单条读写都会自动带上当前用户的数据范围，业务层不用记得
 * 调 `DataScope::row()`。参与方式由 `$dataScope` 声明：false 不参与；数组可覆盖
 * owner / dept / no_baseline；不声明则按 create_by / dept_id 走基线——声明了却没有
 * 这两列会直接报「列不存在」，逼你把这张表的数据范围写清楚，而不是静默放行。
 * 预设基线对所有参与模型生效，自定义规则只对登记在 `sys_data_scope_table` 的表生效。
 *
 * 逃生口：`withoutGlobalScope()` 解除档位（唯一性/存在性校验用）；
 * 需要说明理由的全局放开（登录、CLI、迁移、全局唯一性）用 `withoutAllScopes()`。
 *
 * `@property` 声明的是所有模型共有的列（主键 + 时间戳）。think-orm 用魔术方法读写它们，
 * 静态分析看不到 —— 写在这里，IDE 与 PHPStan 才有类型可依。
 *
 * @property int    $id
 * @property string $create_time
 * @property string $update_time
 */
abstract class BaseModel extends Model
{
    /**
     * 软删除（think-orm 自带轨迹）。
     *
     * 只要模型对应表有 `delete_time`（默认名），查询就会**自动排除已删数据**，
     * 业务层不需要再记得调用 `SoftDelete::apply()`；回收站视图用 `Model::onlyTrashed()`，
     * 需要连已删数据一起操作（如恢复、彻底删除）用 `Model::withTrashed()`。
     *
     * 表里没有 `delete_time` 的模型必须显式声明 `protected $deleteTime = false;`，
     * 否则会拼出不存在的列 —— 这类表已在各自模型里声明。
     */
    use SoftDelete;

    /** @var string */
    protected $pk = 'id';

    /** @var string|bool */
    protected $autoWriteTimestamp = 'datetime';

    /** @var string|bool */
    protected $createTime = 'create_time';

    /** @var string|bool */
    protected $updateTime = 'update_time';

    /**
     * 全局查询作用域：数据权限。
     *
     * @var array<int, string>
     */
    protected $globalScope = ['dataScope'];

    /**
     * 自定义查询类：写入时剔除当前用户不可写的字段（见 ScopedQuery）
     *
     * @var class-string
     */
    protected $query = ScopedQuery::class;

    /**
     * 数据权限声明。
     *
     * false                         → 不参与（基础设施表）
     * ['owner' => 'id']             → 参与，覆盖「仅本人」判定列
     * ['dept'  => [self::class, 'deptScope']] → 参与，自定义「本部门」落地方式
     * ['no_baseline' => true]       → 参与，但不加预设基线（仅自定义规则生效）
     *
     * @var array<string,mixed>|bool
     */
    protected $dataScope = [];

    /**
     * 本表写入是否影响 RBAC 缓存（角色 / 权限节点 / 用户角色 / 菜单 / 用户状态）。
     *
     * 声明 true 后任何写入路径都会自动 `PermissionCache::bump()`：模型走 `onAfterWrite`，
     * 构造器写由 {@see ScopedQuery} 兜住。漏调的表现是「改了权限要等 300 秒才生效」，
     * 极难复现 —— 所以不要靠人记得。
     *
     * 别给只影响数据范围（dept / post）的表打开：它们不进权限缓存，bump 只会白白击穿。
     *
     * @var bool
     */
    protected $invalidatesRbac = false;

    /** 本表写入是否需要作废权限缓存 */
    public function invalidatesRbac(): bool
    {
        return $this->invalidatesRbac === true;
    }

    /**
     * 写入后自动失效（覆盖 `$model->save()` / `Model::create()` / `Model::destroy()`）。
     *
     * think-orm 要求事件方法可被实例调用，静态方法满足；方法名固定为 `on` + 事件名。
     */
    protected static function onAfterWrite(Model $model): void
    {
        if ($model instanceof self && $model->invalidatesRbac()) {
            PermissionCache::bump();
        }
    }

    protected static function onAfterDelete(Model $model): void
    {
        if ($model instanceof self && $model->invalidatesRbac()) {
            PermissionCache::bump();
        }
    }

    /**
     * 全局作用域回调：think-orm 构造查询时按 `$globalScope` 里的名字挂载。
     *
     * 方法名必须是 `scope` + 声明名（`dataScope` → `scopeDataScope`），且为 public
     * （框架用 call_user_func_array 调用）。参数固定为当前查询对象。
     *
     * @param mixed $query 模型查询对象
     */
    public function scopeDataScope($query): void
    {
        DataScope::applyToModelQuery($query, $this->getName(), $this->dataScope);
    }

    /**
     * 出参统一过滤：字段级数据权限规则（`hidden` / `mask` / `encrypt`）。
     *
     * 放在 `toArray()` 里，列表、详情、导出等所有出参路径自动生效；写入侧由
     * `ScopedQuery` 负责剔除不可写字段，
     * 所以「掩码值被表单原样提交回库」不会发生。
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $data = parent::toArray();
        DataScope::applyFieldRules($data, $this->getName());

        return $data;
    }

    /**
     * 起始一个**带数据权限作用域**的查询对象。
     *
     * 静态魔术调用（`User::where(...)`）同样会带上作用域，正常业务直接用它；
     * 这里用于「先拿到 Query 再交给工具处理」的场景。
     */
    public static function newScopedQuery(): BaseQuery
    {
        return (new static())->db();
    }

    /**
     * 跳出指定全局作用域（默认只跳 `dataScope`）。
     *
     * 项目里约 80 处调用语义都是「唯一性 / 存在性校验必须看全量，不能因为看不见就当成没重复」。
     * 需要连软删过滤一起绕过的少数几处，用下面的 `withoutAllScopes()` 并写清理由。
     *
     * @param string[]|null $scope 要去掉的作用域
     */
    public static function withoutGlobalScope(?array $scope = null): BaseQuery
    {
        return (new static())->db($scope ?? ['dataScope']);
    }

    /**
     * 完全绕过全部全局作用域（含数据权限与软删过滤）。
     *
     * 只允许三类场景，且必须在调用处写清为什么：
     *   1. 登录 / 找回密码等尚未建立用户上下文的链路（数据范围本身要靠这行数据算）；
     *   2. CLI、命令、迁移、定时任务等平台级处理；
     *   3. 全局唯一性判定（用户名 / 角色标识这类跨表共用的唯一键）。
     *
     * 反例：为了「看全量做存在性校验」而用它 —— 那是第 1 类之外的普通业务读取，
     * 应该用 `withoutGlobalScope()`。`$reason` 必填：空串直接抛异常，避免被当成默认选项。
     */
    public static function withoutAllScopes(string $reason): BaseQuery
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException(
                'withoutAllScopes() 必须说明理由（登录链路 / CLI / 全局唯一性），不能留空'
            );
        }

        $model = new static();
        $model->setOption('globalScope', []);

        return $model->db();
    }
}
