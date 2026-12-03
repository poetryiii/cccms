<template>
  <div v-if="item.can_rollback" class="cfg-rollback">
    <el-tag type="info" size="small" effect="plain">
      {{ t('cccms.config.rollbackAvailable') }}
    </el-tag>
    <el-button link type="danger" size="small" @click="onRollback">
      {{ t('cccms.config.rollback') }}
    </el-button>
  </div>
</template>

<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { ElMessage } from 'element-plus'
import { configRollback, type ConfigItem } from '@/api/config'
import { confirmDanger } from '@/utils/confirm'

/**
 * 配置项的版本回滚入口。
 *
 * 独立成组件的原因很实际：配置页已经接近 900 行的可读上限，
 * 而回滚与「表单取值 / 脏值比较」没有关系，独立后页面每项只多一行。
 */
const props = defineProps<{ item: ConfigItem }>()

const emit = defineEmits<{ changed: [] }>()

const { t } = useI18n({ useScope: 'global' })

async function onRollback(): Promise<void> {
  const confirmed = await confirmDanger(
    t('cccms.config.rollbackConfirm', { name: props.item.title || props.item.name }),
    t('cccms.config.rollback'),
  )
  if (!confirmed) {
    return
  }

  try {
    await configRollback(props.item.name)
    ElMessage.success(t('cccms.config.rolledBack'))
    emit('changed')
  } catch {
    ElMessage.error(t('cccms.config.rollbackFailed'))
  }
}
</script>

<style scoped>
.cfg-rollback {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
  align-items: center;
  margin-top: 2px;
}
</style>
