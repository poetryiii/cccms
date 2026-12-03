<template>
  <!--
    附件页工具栏：表格视图与缩略图视图共用。

    回收站模式下的「还原 / 彻底删除」与 ArtTable 内置工具栏同构 —— 表格视图由 ArtTable 自己渲染
    （此时本组件的 v-else 分支不会出现），缩略图视图没有 ArtTable，得由这里补上同样的批量操作。
  -->
  <template v-if="recycle">
    <el-tag type="warning" effect="dark" round>{{ t('core.table.recycleMode') }}</el-tag>
    <el-button v-auth="auth.restore" type="primary" :disabled="selectionCount === 0" @click="emit('restore')">
      <template #icon><i class="ri-restart-line" /></template>
      {{ t('core.table.restoreSelected') }}{{ selectionCount ? `（${selectionCount}）` : '' }}
    </el-button>
    <el-button
      v-auth="auth.forceDelete"
      type="danger"
      plain
      :disabled="selectionCount === 0"
      @click="emit('force-delete')"
    >
      <template #icon><i class="ri-delete-bin-line" /></template>
      {{ t('core.table.forceDeleteSelected') }}{{ selectionCount ? `（${selectionCount}）` : '' }}
    </el-button>
  </template>

  <template v-else>
    <el-button v-auth="'cccms:file:upload'" type="primary" @click="emit('upload')">
      <template #icon><i class="ri-upload-2-line" /></template>{{ t('cccms.file.upload') }}
    </el-button>

    <el-button v-auth="'cccms:file:move'" :disabled="selectionCount === 0" @click="emit('move')">
      <template #icon><i class="ri-folder-check-line" /></template>
      {{ selectionCount ? t('cccms.file.moveWithCount', { count: selectionCount }) : t('cccms.file.move') }}
    </el-button>

    <el-tag v-if="currentId" type="info" closable @close="emit('clear')">
      {{ t('cccms.file.onlyView', { name: currentNodeName }) }}
    </el-tag>
    <span v-else class="toolbar-tip">{{ t('cccms.file.toolbarTip') }}</span>
  </template>
</template>

<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { useRecycleAuth } from '@/composables/useRecycle'

defineProps<{
  /** 当前勾选数量（批量移动 / 回收站批量操作的禁用与计数） */
  selectionCount: number
  /** 左侧选中的分类（0 = 全部 / 未分类），用于「仅看」标签 */
  currentId: number
  currentNodeName: string
  recycle: boolean
}>()

const emit = defineEmits<{
  upload: []
  move: []
  clear: []
  restore: []
  'force-delete': []
}>()

const { t } = useI18n({ useScope: 'global' })

/** 回收站权限由页面 `useRecycle('file')` provide（按模块授权，不能写死 slug） */
const auth = useRecycleAuth()
</script>

<style scoped>
.toolbar-tip {
  font-size: 12px;
  color: var(--art-muted);
}
</style>
