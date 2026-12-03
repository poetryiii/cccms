<!--
  工具栏（从 `ArtTable` 拆出的纯展示层）。

  左侧：回收站模式下整体换成「还原 / 彻底删除」，否则渲染页面的 `#toolbar`；
  右侧：`#toolbar-right` + 全屏 + 筛选方案 + 刷新 + 密度 + 列设置。

  **不含业务状态**：勾选数、筛选方案列表、密度偏好全部由 `useArtTable` 提供，
  这里只负责画出来、把用户操作以事件抛回。筛选方案输入框是唯一的局部状态 ——
  它只服务于「起个名字点保存」这一个动作，提交后清空即可。
-->
<template>
  <!--
    工具栏尺寸：套一层 el-config-provider。
    它是**无渲染组件**（不产生 DOM），所以不会破坏 .art-table-toolbar 的 flex 布局；
    但它能让**页面通过 #toolbar / #toolbar-right 插槽传进来的按钮**也一起变尺寸 ——
    插槽内容在父组件作用域里创建，父组件无法从 props 改它们的尺寸，只有 provider 能向下传递。
  -->
  <el-config-provider :size="buttonSize">
    <div class="art-table-toolbar">
      <div class="art-table-toolbar-left">
        <!--
          回收站模式：左侧操作区整体换成「还原 / 彻底删除」，页面的新增/批量操作等按钮不渲染
          （在回收站里做这些操作没有意义）。
        -->
        <template v-if="recycle">
          <el-tag type="warning" effect="dark" round>{{ t('core.table.recycleMode') }}</el-tag>
          <template v-if="selection">
            <el-button v-auth="restoreAuth" type="primary" :disabled="selectedCount === 0" @click="emit('restore')">
              <template #icon><i class="ri-restart-line" /></template>
              {{ t('core.table.restoreSelected') }}{{ selectedCount ? `（${selectedCount}）` : '' }}
            </el-button>
            <el-button
              v-auth="forceDeleteAuth"
              type="danger"
              plain
              :disabled="selectedCount === 0"
              @click="emit('force-delete')"
            >
              <template #icon><i class="ri-delete-bin-line" /></template>
              {{ t('core.table.forceDeleteSelected') }}{{ selectedCount ? `（${selectedCount}）` : '' }}
            </el-button>
          </template>
        </template>
        <slot v-else name="toolbar" />
      </div>
      <div class="art-table-toolbar-right">
        <slot name="toolbar-right" />
        <!--
          表格全屏：大表（日志 / 消费明细）核对数据时，一屏能多看好几行。
          **浏览器内铺满**（fixed + inset:0），不是 Fullscreen API 的系统级全屏 ——
          后者会隐藏浏览器地址栏/标签页，用户想切个页签还得先退出，用在后台表格上太重。
        -->
        <el-button
          v-if="!isMobile"
          text
          circle
          :title="isFullscreen ? t('core.table.exitFullscreen') : t('core.table.fullscreen')"
          @click="emit('toggle-fullscreen')"
        >
          <template #icon>
            <i v-if="isFullscreen" class="ri-fullscreen-exit-line" />
            <i v-else class="ri-fullscreen-line" />
          </template>
        </el-button>
        <!--
          筛选方案：控制器由页面 useTable 通过 provide 注入，页面无需接线。
          页面没用 useTable（如纯树表）时没有控制器，入口整体不渲染。
        -->
        <el-popover
          v-if="schemeEnabled"
          trigger="click"
          placement="bottom-end"
          :width="240"
          @show="emit('refresh-schemes')"
        >
          <template #reference>
            <!-- 这里同样不能套 el-tooltip：popover 与 tooltip 都是 popper trigger，会互抢 click -->
            <el-button text circle :title="t('core.table.filterScheme')">
              <template #icon><i class="ri-filter-3-line" /></template>
            </el-button>
          </template>
          <div class="art-table-filter">
            <div class="art-table-filter-head">
              <span>{{ t('core.table.filterScheme') }}</span>
              <el-button link type="primary" size="small" :disabled="!hasSaved" @click="emit('clear-saved')">
                {{ t('core.table.clearMemory') }}
              </el-button>
            </div>
            <div v-if="schemes.length" class="art-table-filter-list">
              <div v-for="name in schemes" :key="name" class="art-table-filter-item">
                <el-button link type="primary" @click="emit('apply-scheme', name)">{{ name }}</el-button>
                <el-button link type="danger" @click="emit('remove-scheme', name)">{{
                  t('core.table.delete')
                }}</el-button>
              </div>
            </div>
            <div v-else class="art-table-filter-empty">{{ t('core.table.noSavedScheme') }}</div>
            <div class="art-table-filter-save">
              <el-input
                v-model="schemeName"
                size="small"
                :placeholder="t('core.table.schemeName')"
                @keyup.enter="submitScheme"
              />
              <el-button size="small" type="primary" :disabled="!schemeName.trim()" @click="submitScheme">
                {{ t('core.table.save') }}
              </el-button>
            </div>
          </div>
        </el-popover>
        <el-tooltip :content="t('core.table.refresh')" placement="top">
          <el-button text circle :loading="loading" @click="emit('refresh')">
            <template #icon><i class="ri-refresh-line" /></template>
          </el-button>
        </el-tooltip>
        <!--
          密度（紧凑 / 默认 / 宽松）：一份设置同时决定表格行高与工具栏控件大小。
          放在工具栏而不是塞进「列设置」里 —— 它是整体外观，和「显示哪些列」不是一类事，
          而且调密度比调列频繁得多，值得一个一级入口。
        -->
        <el-dropdown trigger="click" placement="bottom-end" @command="onDensity">
          <el-button text circle :title="t('core.table.density')">
            <i class="ri-expand-height-line" />
          </el-button>
          <template #dropdown>
            <el-dropdown-menu>
              <el-dropdown-item command="small" :class="{ 'art-table-density-on': density === 'small' }">
                {{ t('core.table.sizeCompact') }}
              </el-dropdown-item>
              <el-dropdown-item command="default" :class="{ 'art-table-density-on': density === 'default' }">
                {{ t('core.table.sizeDefault') }}
              </el-dropdown-item>
              <el-dropdown-item command="large" :class="{ 'art-table-density-on': density === 'large' }">
                {{ t('core.table.sizeLoose') }}
              </el-dropdown-item>
            </el-dropdown-menu>
          </template>
        </el-dropdown>
        <!-- 列设置改为弹窗：列多时弹窗比 popover 能放得下，且支持拖拽排序 -->
        <el-tooltip :content="t('core.table.columnSetting')" placement="top">
          <el-button text circle @click="emit('open-column-setting')">
            <template #icon><i class="ri-settings-3-line" /></template>
          </el-button>
        </el-tooltip>
      </div>
    </div>
  </el-config-provider>
</template>

<script setup lang="ts">
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import type { TableSize } from '@/composables/useTableSize'

defineProps<{
  /** 回收站模式：左侧换成「还原 / 彻底删除」 */
  recycle: boolean
  /** 是否开启了多选列（决定回收站批量按钮是否渲染） */
  selection: boolean
  /** 当前勾选行数 */
  selectedCount: number
  /** 刷新按钮的 loading 态 */
  loading: boolean
  /** 控件尺寸（密度偏好） */
  buttonSize: TableSize
  /** 表格是否处于浏览器内全屏 */
  isFullscreen: boolean
  /** 窄屏（≤768）隐藏全屏入口 */
  isMobile: boolean
  /** 当前生效的密度档位（下拉里高亮） */
  density: TableSize
  /** 回收站「还原」权限节点（页面 useRecycle 注入） */
  restoreAuth: string[]
  /** 回收站「彻底删除」权限节点 */
  forceDeleteAuth: string[]
  /** 页面是否注入了筛选方案控制器 */
  schemeEnabled: boolean
  /** 已保存的命名方案 */
  schemes: string[]
  /** 是否有自动记忆的筛选条件 */
  hasSaved: boolean
}>()

const emit = defineEmits<{
  restore: []
  'force-delete': []
  refresh: []
  'toggle-fullscreen': []
  'density-change': [command: string | number | object]
  'open-column-setting': []
  'refresh-schemes': []
  'save-scheme': [name: string]
  'apply-scheme': [name: string]
  'remove-scheme': [name: string]
  'clear-saved': []
}>()

const { t } = useI18n({ useScope: 'global' })

/** 方案名输入框（唯一局部状态，提交后清空） */
const schemeName = ref('')

function submitScheme(): void {
  const name = schemeName.value.trim()
  if (!name) {
    return
  }
  emit('save-scheme', name)
  schemeName.value = ''
}

/** 密度下拉：命令值原样抛回，落库由 useArtTable 负责 */
function onDensity(command: string | number | object): void {
  emit('density-change', command)
}
</script>
