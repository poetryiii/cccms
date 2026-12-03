<?php

declare(strict_types=1);

namespace plugin\cccms\app\logic;

use plugin\cccms\support\ApiException;
use think\facade\Db;

/**
 * 代码生成器：模板正文（model / logic / controller / route / migration / api / vue）。
 *
 * 每个模板都是「产物即规范」的落点：这里写出来的写法就是新插件的默认写法，
 * 与 `cccms:make-plugin` 的脚手架产物必须保持同构（漂移了就会两套风格并存）。
 */
trait GeneratorTemplateTrait
{
    /**
     * 模型模板。
     *
     * 用「逐行拼接」而不是 heredoc：数据权限声明是按表结构拼出来的多行代码，
     * 插进 heredoc 的缩进很难对齐。
     *
     * @param array<string,mixed> $c
     */
    private static function tplModel(array $c): string
    {
        $scope = self::dataScopeSnippet($c);

        $lines = [
            '<?php',
            '',
            'declare(strict_types=1);',
            '',
            "namespace plugin\\{$c['plugin']}\\app\\model;",
            '',
            'use plugin\\cccms\\app\\model\\BaseModel;',
        ];
        if ($scope['needsDb']) {
            $lines[] = 'use think\\facade\\Db;';
        }

        $lines[] = '';
        $lines[] = "/** {$c['title']}（代码生成器生成） */";
        $lines[] = "class {$c['Module']} extends BaseModel";
        $lines[] = '{';
        $lines[] = "    protected \$name = '{$c['table']}';";

        foreach ([...$scope['decl'], ...$scope['extra']] as $line) {
            $lines[] = $line;
        }

        $lines[] = '}';
        $lines[] = '';

        return implode("\n", $lines);
    }

    /** @param array<string,mixed> $c */
    private static function tplLogic(array $c): string
    {
        $f = $c['plugin'];
        $M = $c['Module'];

        // 有软删列才生成「回收站」数据源开关，否则退化成普通查询 / 物理删除
        $soft      = self::hasColumn($c, 'delete_time');
        // 插值点位于行首，末尾补一个换行即可让下一条 import 回到行首
        $softUse   = $soft ? "use plugin\\cccms\\support\\SoftDelete;\n" : '';
        $listQuery = $soft
            ? "SoftDelete::scope({$M}::newScopedQuery(), !empty(\$params['trashed']))"
            : "{$M}::newScopedQuery()";
        $delete    = $soft
            ? "SoftDelete::remove({$M}::newScopedQuery(), \$id);"
            : "{$M}::newScopedQuery()->where('{$c['pk']}', \$id)->delete();";
        // 可写字段白名单：排除主键与系统维护列，其余按表结构生成
        $fields    = "['" . implode("', '", self::writableFields($c)) . "']";

        return <<<PHP
        <?php

        declare(strict_types=1);

        namespace plugin\\{$f}\\app\\logic;

        use plugin\\{$f}\\app\\model\\{$M};
        {$softUse}use plugin\\cccms\\support\\ApiException;
        use plugin\\cccms\\support\\FilterInput;
        use plugin\\cccms\\support\\PageInput;

        /**
         * {$c['title']}逻辑（代码生成器生成，请按需补充业务规则）。
         *
         * 数据权限由 `{$M}` 模型的全局作用域自动注入（见模型里的 `\$dataScope` 声明），
         * 所以这里**不要**再用 `Db::name('{$c['table']}')` —— 那条查询会绕过数据权限，
         * `cccms:data-scope-check` 会直接报错。
         */
        final class {$M}Logic
        {
            /**
             * 可写字段白名单（防 Mass Assignment）。
             *
             * 由代码生成器按表结构生成：**已排除主键与系统维护列**
             * （`tenant_id` / `create_time` / `update_time` / `delete_time` 等），
             * 请按业务需要增删；`cccms:write-guard-check` 会校验写方法是否声明了它。
             */
            private const FIELDS = {$fields};

            public static function paginate(array \$params): array
            {
                \$query = {$listQuery};
                // 按需补充筛选条件，例如：\$query->where('status', (int)(\$params['status'] ?? 1));
                // 分页统一走 PageInput：它会兜住 limit 上限，手写 max(1, ...) 会让「每页 10000 条」生效
                ['page' => \$page, 'limit' => \$limit] = PageInput::of(\$params);
                \$total = \$query->count();
                \$list  = \$query->page(\$page, \$limit)->order('{$c['pk']}', 'desc')->select()->toArray();

                return ['total' => \$total, 'list' => \$list];
            }

            public static function create(array \$data): int
            {
                \$data = FilterInput::only(\$data, self::FIELDS);
                // 新增的数据还没有归属，插入语句不需要数据权限条件
                return (int){$M}::withoutGlobalScope()->insertGetId(\$data);
            }

            public static function update(int \$id, array \$data): void
            {
                \$data = FilterInput::only(\$data, self::FIELDS);

                self::assertExists(\$id);
                // 作用域随模型自动生效：改范围外的行时不会更新到任何数据
                {$M}::newScopedQuery()->where('{$c['pk']}', \$id)->update(\$data);
            }

            public static function delete(int \$id): void
            {
                self::assertExists(\$id);
                {$delete}
            }

            /** 存在性校验要看全量数据（含范围外的行），显式跳出作用域 */
            private static function assertExists(int \$id): void
            {
                if (!{$M}::withoutGlobalScope()->where('{$c['pk']}', \$id)->find()) {
                    throw new ApiException('{$c['title']}不存在', 404);
                }
            }
        }

        PHP;
    }

    /** @param array<string,mixed> $c */
    private static function tplController(array $c): string
    {
        $f  = $c['plugin'];
        $M  = $c['Module'];
        $ML = $c['ModuleLogic'];
        $slugBase = "{$c['plugin']}:{$c['module']}";
        // 写入口的入参白名单：与 Logic 的 FIELDS 同源，避免「生成物自己过不了 write-guard-check」
        $fields = "['" . implode("', '", self::writableFields($c)) . "']";

        return <<<PHP
        <?php

        declare(strict_types=1);

        namespace plugin\\{$f}\\app\\controller;

        use plugin\\{$f}\\app\\logic\\{$ML};
        use plugin\\cccms\\basic\\BaseController;
        use plugin\\cccms\\support\\attribute\\Permission;
        use plugin\\cccms\\support\\attribute\\Restrict;
        use plugin\\cccms\\support\\Rest;
        use Webman\\Http\\Request;
        use Webman\\Http\\Response;

        /** {$c['title']}（代码生成器生成） */
        class {$M}Controller extends BaseController
        {
            #[Permission(slug: '{$slugBase}:index', title: '{$c['title']}列表')]
            public function index(Request \$request): Response
            {
                return \$this->ok({$ML}::paginate(\$request->get()));
            }

            #[Permission(slug: '{$slugBase}:save', title: '新增{$c['title']}')]
            #[Restrict(methods: ['POST'], fields: {$fields})]
            public function save(Request \$request): Response
            {
                return \$this->ok(['id' => {$ML}::create(\$request->post())], '创建成功');
            }

            #[Permission(slug: '{$slugBase}:update', title: '更新{$c['title']}')]
            #[Restrict(methods: ['PUT'], fields: {$fields})]
            public function update(Request \$request): Response
            {
                {$ML}::update(Rest::id(\$request), \$request->post());
                return \$this->ok(null, '更新成功');
            }

            #[Permission(slug: '{$slugBase}:delete', title: '删除{$c['title']}')]
            #[Restrict(methods: ['DELETE'], fields: ['{$c['pk']}'])]
            public function delete(Request \$request): Response
            {
                {$ML}::delete(Rest::id(\$request));
                return \$this->ok(null, '删除成功');
            }
        }

        PHP;
    }

    /** @param array<string,mixed> $c */
    private static function tplRoute(array $c): string
    {
        $f = $c['plugin'];
        $M = $c['Module'];
        $path = $c['path'];

        return <<<PHP
        <?php

        // {$c['title']} 模块路由（代码生成器生成）
        use plugin\\{$f}\\app\\controller\\{$M}Controller;
        use Webman\\Route;

        Route::get('{$path}', [{$M}Controller::class, 'index']);
        Route::post('{$path}', [{$M}Controller::class, 'save']);
        Route::put('{$path}/{id}', [{$M}Controller::class, 'update']);
        Route::delete('{$path}/{id}', [{$M}Controller::class, 'delete']);

        PHP;
    }

    /**
     * 迁移模板：把「生成器读到的那张表」固化成 `-- @up / -- @down`。
     *
     * 只输出 `CREATE TABLE IF NOT EXISTS` + `DROP TABLE`：生成器的输入是**已经存在**的表，
     * 它能确定的是「全新环境该长什么样」，不是「线上库怎么变过来」。已经有数据的库需要
     * 加列 / 改列时，请手写一条 ALTER 迁移 —— 用 CREATE 假装覆盖只会静默跳过。
     *
     * 索引只保留主键：普通索引在 information_schema 里要跨两张表拼装，生成器不猜，
     * 让开发者按查询需要补（漏索引的问题该由压测和慢查询日志暴露，而不是由模板猜）。
     *
     * @param array<string,mixed> $c
     */
    private static function tplMigration(array $c): string
    {
        $numeric = ['int', 'bigint', 'smallint', 'tinyint', 'mediumint', 'decimal', 'float', 'double', 'bit', 'year'];
        $lines = [];
        $primary = [];

        foreach ((array)$c['columns'] as $col) {
            $name = (string)$col['name'];
            $type = (string)($col['full'] ?: $col['type']);
            $sql  = "  `{$name}` {$type}";

            if ($col['nullable']) {
                $sql .= ' NULL';
            } else {
                $sql .= ' NOT NULL';
            }

            $default = $col['default'];
            if ($default !== null) {
                $isExpression = stripos((string)$default, 'CURRENT_TIMESTAMP') !== false;
                $sql .= $isExpression || in_array($col['type'], $numeric, true)
                    ? " DEFAULT {$default}"
                    : " DEFAULT '" . str_replace("'", "''", (string)$default) . "'";
            } elseif ($col['nullable']) {
                $sql .= ' DEFAULT NULL';
            }

            if (str_contains((string)$col['extra'], 'auto_increment')) {
                $sql .= ' AUTO_INCREMENT';
            }

            if ((string)$col['comment'] !== '') {
                $sql .= " COMMENT '" . str_replace("'", "''", (string)$col['comment']) . "'";
            }

            $lines[] = $sql;

            if ($col['primary']) {
                $primary[] = "`{$name}`";
            }
        }

        if ($primary !== []) {
            $lines[] = '  PRIMARY KEY (' . implode(', ', $primary) . ')';
        }

        $body = implode(",\n", $lines);
        $table = $c['tableFull'];
        $title = str_replace("'", "''", (string)$c['title']);

        return <<<SQL
        -- {$title}：建表（代码生成器生成，随 cccms:db-migrate 一起下发）
        --
        -- 这份文件描述的是「全新环境该长什么样」。已有数据的库要加列 / 改列时，
        -- 请另写一条 ALTER 迁移，不要改这份历史。

        -- @up
        CREATE TABLE IF NOT EXISTS `{$table}` (
        {$body}
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='{$title}';

        -- @down
        DROP TABLE IF EXISTS `{$table}`;

        SQL;
    }

    /** @param array<string,mixed> $c */
    private static function tplApi(array $c): string
    {
        $m = $c['module'];
        $path = $c['path'];

        return <<<TS
        import { http } from '@/api/request'
        import type { PageResult } from '@/api/types'

        export function {$m}List(params: Record<string, unknown>) {
          return http.get<PageResult>('{$path}', params)
        }

        export function {$m}Save(data: Record<string, unknown>) {
          return http.post<{ id: number }>('{$path}/save', data)
        }

        export function {$m}Update(data: Record<string, unknown>) {
          return http.post<null>('{$path}/update', data)
        }

        export function {$m}Delete(id: number) {
          return http.post<null>('{$path}/delete', { id })
        }

        TS;
    }

    /**
     * 页面模板：**Element Plus**（本项目的 UI 库）。
     *
     * 曾经这里用的是 Arco Design 的组件名 —— 生成出来的页面在别的项目里能跑，
     * 在本仓库里连依赖都装不上。模板属于「一次性写、被无数页面复制」的代码：
     * 它错一次，错误就会被复制到每一个新模块，所以这里按仓库里真实页面的写法来。
     *
     * @param array<string,mixed> $c
     */
    private static function tplVue(array $c): string
    {
        $slugBase = "{$c['plugin']}:{$c['module']}";
        $m = $c['module'];
        $pk = $c['pk'];
        $title = $c['title'];
        $api = $c['apiImport'];

        $tableColumns = '';
        $formItems = '';
        // 表单只渲染**可写字段**：表格里可以展示 tenant_id / create_by，但把它们做成输入框，
        // 用户填了也会被 Restrict(fields) 丢掉 —— 表现为「输入了但不生效」，比不显示更糟。
        $writable = self::writableFields($c);
        foreach ($c['fields'] as $col) {
            $name = $col['name'];
            $label = $col['comment'] !== '' ? $col['comment'] : $name;
            $tableColumns .= "        <el-table-column prop=\"{$name}\" label=\"{$label}\" show-overflow-tooltip />\n";

            if (!in_array($name, $writable, true)) {
                continue;
            }

            $control = match (true) {
                in_array($col['type'], ['int', 'bigint', 'tinyint', 'smallint', 'mediumint', 'decimal', 'float', 'double'], true)
                    => "<el-input-number v-model=\"form.{$name}\" class=\"!w-full\" :controls=\"false\" />",
                in_array($col['type'], ['text', 'mediumtext', 'longtext', 'json'], true)
                    => "<el-input v-model=\"form.{$name}\" type=\"textarea\" :rows=\"3\" />",
                $col['type'] === 'datetime' || $col['type'] === 'timestamp'
                    => "<el-date-picker v-model=\"form.{$name}\" type=\"datetime\" value-format=\"YYYY-MM-DD HH:mm:ss\" class=\"!w-full\" />",
                default
                => "<el-input v-model=\"form.{$name}\" />",
            };

            $formItems .= "        <el-form-item label=\"{$label}\" prop=\"{$name}\">\n          {$control}\n        </el-form-item>\n";
        }

        return <<<VUE
        <!--
          {$title}（代码生成器生成）

          UI 库是 Element Plus，组件名统一 `el-*`；按钮级权限用 `v-auth`（值是被引号包住的 slug）。
          列表 / 分页 / 弹窗都是最小可用形态：复杂页面请按 pages/cccms/user/index.vue 换成
          ArtTable + useTable（列配置、筛选方案、虚拟滚动那些能力在那里）。
        -->
        <template>
          <div class="art-fill">
            <el-card shadow="never">
              <div class="mb-3 flex justify-end">
                <el-button v-auth="'{$slugBase}:save'" type="primary" @click="openCreate">新增</el-button>
              </div>

              <el-table v-loading="loading" :data="list" row-key="{$pk}" border>
                <el-table-column prop="{$pk}" label="ID" width="80" />
        {$tableColumns}        <el-table-column label="操作" width="140" fixed="right">
                  <template #default="{ row }">
                    <el-button v-auth="'{$slugBase}:update'" link type="primary" @click="openEdit(row)">编辑</el-button>
                    <el-button v-auth="'{$slugBase}:delete'" link type="danger" @click="onDelete(row.{$pk})">删除</el-button>
                  </template>
                </el-table-column>
              </el-table>

              <el-pagination
                v-model:current-page="page"
                class="mt-3 justify-end"
                :page-size="limit"
                :total="total"
                layout="total, prev, pager, next"
                @current-change="loadList"
              />
            </el-card>

            <el-dialog v-model="formVisible" :title="form.{$pk} ? '编辑{$title}' : '新增{$title}'" width="560px">
              <el-form ref="formRef" :model="form" label-width="110px">
        {$formItems}      </el-form>
              <template #footer>
                <el-button @click="formVisible = false">取消</el-button>
                <el-button type="primary" :loading="saving" @click="submitForm">保存</el-button>
              </template>
            </el-dialog>
          </div>
        </template>

        <script setup lang="ts">
        /**
         * {$title}页面（代码生成器生成）。
         *
         * `defineOptions.name` 必须与菜单 slug 一致：keep-alive 是按组件 name 命中缓存的，
         * 少了它，切页签回来会整页重建（筛选条件与滚动位置全丢）。
         */
        import { onMounted, reactive, ref } from 'vue'
        import { ElMessage, ElMessageBox, type FormInstance } from 'element-plus'
        import { {$m}List, {$m}Save, {$m}Update, {$m}Delete } from '{$api}'
        import type { PageResult } from '@/api/types'

        defineOptions({ name: '{$slugBase}' })

        interface Row {
          {$pk}: number
          [key: string]: unknown
        }

        const loading = ref(false)
        const saving = ref(false)
        const list = ref<Row[]>([])
        const total = ref(0)
        const page = ref(1)
        const limit = 15

        async function loadList(): Promise<void> {
          loading.value = true
          try {
            const res = (await {$m}List({ page: page.value, limit })) as PageResult<Row>
            list.value = res.list
            total.value = res.total
          } finally {
            loading.value = false
          }
        }

        const formRef = ref<FormInstance>()
        const formVisible = ref(false)
        const emptyForm = (): Record<string, unknown> => ({ {$pk}: 0 })
        const form = reactive<Record<string, unknown>>(emptyForm())

        function openCreate(): void {
          Object.assign(form, emptyForm())
          formVisible.value = true
        }

        function openEdit(row: Row): void {
          Object.assign(form, emptyForm(), row)
          formVisible.value = true
        }

        async function submitForm(): Promise<void> {
          saving.value = true
          try {
            if (form.{$pk}) {
              await {$m}Update({ ...form })
            } else {
              await {$m}Save({ ...form })
            }
            ElMessage.success('保存成功')
            formVisible.value = false
            await loadList()
          } finally {
            saving.value = false
          }
        }

        async function onDelete(id: number): Promise<void> {
          // 取消会被 reject：不接住就是一条 unhandled rejection（控制台红字，用户什么都没做）
          try {
            await ElMessageBox.confirm('确定删除？', '提示', { type: 'warning' })
          } catch {
            return
          }
          await {$m}Delete(id)
          ElMessage.success('删除成功')
          await loadList()
        }

        onMounted(loadList)
        </script>

        VUE;
    }

    private static function pascal(string $value): string
    {
        return str_replace(' ', '', ucwords(str_replace(['_', '-'], ' ', $value)));
    }
}
