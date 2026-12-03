<script setup lang="ts">
defineOptions({ name: 'DataRuleTableDialog' })

import { reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { ElMessage } from 'element-plus'
import {
  dataScopeTableDelete,
  dataScopeTableList,
  dataScopeTableSave,
  dataScopeTableUpdate,
  type DataScopeTableAvailable,
  type DataScopeTableRow,
} from '@/api/dataRule'

/**
 * 受控表维护弹窗：只有登记在这里的表才会出现在「目标表」候选里。
 *
 * 从 `index.vue` 整块搬出 —— 它有自己的增删改查与行级 loading，和主表的查询/表单没有交集。
 * 唯一的外溢是「表清单变了，目标表候选要重拉」：这里发 `changed`，由页面去 `loadOptions()`。
 */
const emit = defineEmits<{
  changed: []
}>()

const { t } = useI18n({ useScope: 'global' })

const visible = ref(false)
const tableSaving = ref(false)
/** 正在保存的行 id（0 = 空闲）：挡住同一行的连点，避免并发写） */
const rowSavingId = ref(0)
const tableData = reactive<{ list: DataScopeTableRow[]; available: DataScopeTableAvailable[] }>({
  list: [],
  available: [],
})
const addForm = reactive({ table_name: '', label: '' })

async function loadTables(): Promise<void> {
  const data = await dataScopeTableList()
  tableData.list = data.list
  tableData.available = data.available
}

async function open(): Promise<void> {
  visible.value = true
  await loadTables()
}

async function onAddTable(): Promise<void> {
  if (!addForm.table_name) {
    return
  }
  tableSaving.value = true
  try {
    await dataScopeTableSave({ table_name: addForm.table_name, label: addForm.label })
    ElMessage.success(t('cccms.data_rule.tableAdded'))
    addForm.table_name = ''
    addForm.label = ''
    await loadTables()
    // 目标表候选变了，让页面重新拉一次
    emit('changed')
  } finally {
    tableSaving.value = false
  }
}

async function onUpdateTable(row: DataScopeTableRow): Promise<void> {
  try {
    await dataScopeTableUpdate({
      id: row.id,
      label: row.label,
      status: row.status,
      remark: row.remark,
    })
    ElMessage.success(t('cccms.data_rule.tableSaved'))
    emit('changed')
  } catch {
    // 失败提示由 request 拦截器统一处理
  }
}

/**
 * 受控开关：先落本地值让交互即时，再请求；失败回滚，避免界面显示「已开启」而库里没变。
 * 同时用行级 loading 挡住连点（连点会产生并发写，后到的旧值可能覆盖新值）。
 */
async function onToggleTable(row: DataScopeTableRow, value: string | number | boolean): Promise<void> {
  const next = Number(value) === 1 ? 1 : 0
  const prev = row.status
  if (next === prev || rowSavingId.value === row.id) {
    return
  }

  rowSavingId.value = row.id
  row.status = next
  try {
    await dataScopeTableUpdate({ id: row.id, label: row.label, status: next, remark: row.remark })
    ElMessage.success(t('cccms.data_rule.tableSaved'))
    emit('changed')
  } catch {
    row.status = prev
  } finally {
    rowSavingId.value = 0
  }
}

async function onRemoveTable(row: DataScopeTableRow): Promise<void> {
  try {
    const res = await dataScopeTableDelete(row.id)
    const paused = res?.rules ?? 0
    ElMessage.success(
      paused > 0 ? t('cccms.data_rule.tableRemovedWithRules', { count: paused }) : t('cccms.data_rule.tableRemoved'),
    )
    await loadTables()
    emit('changed')
  } catch {
    // 失败提示由 request 拦截器统一处理
  }
}

defineExpose({ open })
</script>

<template>
    <!-- 受控表：只有登记在此的表才会出现在「目标表」候选里 -->
    <el-dialog
      destroy-on-close
      v-model="visible"
      :title="t('cccms.data_rule.managedTableTitle')"
      top="8vh"
      :close-on-click-modal="false"
    >
      <el-alert
        class="rule-tip"
        type="info"
        :closable="false"
        show-icon
        :title="t('cccms.data_rule.managedTableTip')"
        :description="t('cccms.data_rule.managedTableDesc')"
      />

      <div class="tbl-add">
        <el-select
          v-model="addForm.table_name"
          filterable
          clearable
          :placeholder="t('cccms.data_rule.addTablePlaceholder')"
          class="tbl-add-select"
        >
          <el-option
            v-for="item in tableData.available"
            :key="item.table"
            :label="`${item.label}（${item.full}）`"
            :value="item.table"
          />
        </el-select>
        <el-input
          v-model="addForm.label"
          :placeholder="t('cccms.data_rule.semanticNamePlaceholder')"
          class="tbl-add-label"
        />
        <el-button
          v-auth="'cccms:data_rule:table_save'"
          type="primary"
          :disabled="!addForm.table_name"
          :loading="tableSaving"
          @click="onAddTable"
        >
          {{ t('cccms.data_rule.add') }}
        </el-button>
      </div>

      <!-- row-key 必填：行内有 v-model 输入框且行可删除，缺了它 Element Plus 按索引复用行，
           删掉中间一行后剩余行的输入内容会「错行」 -->
      <el-table :data="tableData.list" row-key="id" size="small" border>
        <el-table-column :label="t('cccms.data_rule.tableNameLabel')" width="180">
          <template #default="{ row }">
            <span class="tbl-name">{{ row.table_name }}</span>
            <el-tag v-if="!row.exists" type="danger" size="small" effect="plain">
              {{ t('cccms.data_rule.tableMissing') }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column :label="t('cccms.data_rule.semanticNameLabel')" min-width="170">
          <template #default="{ row }">
            <el-input v-model="row.label" size="small" @change="onUpdateTable(row)" />
          </template>
        </el-table-column>
        <el-table-column :label="t('cccms.data_rule.remarkLabel')" min-width="150">
          <template #default="{ row }">
            <el-input v-model="row.remark" size="small" @change="onUpdateTable(row)" />
          </template>
        </el-table-column>
        <el-table-column prop="field_count" :label="t('cccms.data_rule.fieldCountLabel')" width="80" align="center" />
        <el-table-column :label="t('cccms.data_rule.controlledLabel')" width="80" align="center">
          <template #default="{ row }">
            <el-switch
              :model-value="row.status"
              :active-value="1"
              :inactive-value="0"
              :loading="rowSavingId === row.id"
              @change="onToggleTable(row, $event)"
            />
          </template>
        </el-table-column>
        <el-table-column :label="t('core.table.action')" width="80" align="center">
          <template #default="{ row }">
            <el-popconfirm :title="t('cccms.data_rule.removeConfirm')" @confirm="onRemoveTable(row)">
              <template #reference>
                <el-button v-auth="'cccms:data_rule:table_delete'" link type="danger">
                  {{ t('cccms.data_rule.remove') }}
                </el-button>
              </template>
            </el-popconfirm>
          </template>
        </el-table-column>
        <template #empty>{{ t('cccms.data_rule.noManagedTable') }}</template>
      </el-table>

      <template #footer>
        <el-button @click="visible = false">{{ t('cccms.data_rule.close') }}</el-button>
      </template>
    </el-dialog>
</template>

<style scoped>
/* `.rule-tip` 页面顶部那条提示也在用，各留一份 */
.rule-tip {
  margin-bottom: 12px;
}

.tbl-add {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  margin-bottom: 12px;
}

.tbl-add-select {
  width: 320px;
}

.tbl-add-label {
  width: 220px;
}

.tbl-name {
  margin-right: 6px;
}
@media (max-width: 768px) {
  .tbl-add {
    flex-direction: column;
    align-items: stretch;
  }

  .tbl-add-select,
  .tbl-add-label {
    width: 100%;
  }

  .tbl-add :deep(.el-button) {
    margin-left: 0;
  }
}
</style>
