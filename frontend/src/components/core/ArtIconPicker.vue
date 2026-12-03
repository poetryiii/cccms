<template>
  <el-popover
    v-model:visible="panelVisible"
    trigger="click"
    :width="width"
    placement="bottom-start"
    :disabled="disabled"
  >
    <template #reference>
      <el-input
        :model-value="modelValue"
        readonly
        :disabled="disabled"
        :placeholder="placeholder || t('core.common.iconPicker.placeholder')"
      >
        <template #prefix>
          <el-icon><ArtIcon :name="modelValue || fallbackIcon" /></el-icon>
        </template>
      </el-input>
    </template>

    <div class="art-icon-picker">
      <div class="art-icon-picker-toolbar">
        <el-input
          v-if="allowSearch"
          v-model="keyword"
          size="small"
          clearable
          :placeholder="t('core.common.iconPicker.search')"
        />
        <el-segmented v-model="style" size="small" :options="styleOptions" />
      </div>

      <div v-if="loading" class="art-icon-picker-empty">
        <el-icon class="is-loading"><i class="ri-loader-4-line" /></el-icon>
        {{ t('core.common.iconPicker.loading') }}
      </div>

      <div v-else-if="visible.length" class="art-icon-picker-grid">
        <button
          v-for="name in visible"
          :key="name"
          type="button"
          class="art-icon-picker-item"
          :class="{ 'is-active': modelValue === name }"
          :title="name"
          @click="pick(name)"
        >
          <el-icon :size="16"><ArtIcon :name="name" /></el-icon>
        </button>
      </div>
      <div v-else class="art-icon-picker-empty">{{ t('core.common.iconPicker.empty') }}</div>

      <div v-if="!loading" class="art-icon-picker-footer">
        <span class="art-icon-picker-count">
          {{ t('core.common.iconPicker.count', { shown: visible.length, total: matched.length }) }}
        </span>
        <el-button v-if="clearable && modelValue" link type="primary" size="small" @click="pick('')">
          {{ t('core.common.iconPicker.clear') }}
        </el-button>
      </div>
    </div>
  </el-popover>
</template>

<script setup lang="ts">
/**
 * 图标选择器：输入框（只读）+ 点击弹出的 RemixIcon 图标网格。
 *
 * 为什么是「弹层」而不是下拉框：图标靠字形区分，必须**看得见**才能选。
 *
 * ## 图标从哪来
 *
 * 候选是 **RemixIcon 全量**（3200+ 个），清单由构建脚本从 `remixicon.css` 生成成
 * 独立资源 `assets/icons/remixicon-catalog.json`，打开时才 fetch —— 塞进主包要多 12 KB gzip，
 * 而这几十 KB 只有真正在选图标时才用得上。
 *
 * 选中后写回的是 `ri-xxx-line` 这种**字体类名**（也兼容历史上的 `icon-xxx` 别名），
 * 全量字体同样在这一步按需加载，所以挑什么都能显示。
 *
 * 网格只渲染前 `RENDER_LIMIT` 个：3200 个按钮一次性铺出来，光是 DOM 就够卡了。
 */
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import catalogUrl from '@/assets/icons/remixicon-catalog.json?url'
import { ensureFullIconFont } from '@/utils/iconFont'
import ArtIcon from './ArtIcon.vue'

/** 一次最多铺多少个图标（9 列 × 20 行）；再多就靠搜索缩小范围 */
const RENDER_LIMIT = 180
/** 清单在模块级缓存：多个选择器实例共用一次请求 */
let catalogCache: string[] | null = null

const { t } = useI18n({ useScope: 'global' })

const props = withDefaults(
  defineProps<{
    /** 选中的图标名（`ri-xxx-line` 或 `icon-xxx`） */
    modelValue?: string
    /** 限定候选（不传就是 RemixIcon 全量） */
    options?: string[]
    /** 是否显示搜索框 */
    allowSearch?: boolean
    /** 是否允许清空（选填的图标字段才需要） */
    clearable?: boolean
    disabled?: boolean
    placeholder?: string
    /** 弹层宽度：默认 372px 正好 9 列 */
    width?: number
    /** 未选中时输入框前缀显示哪个图标（给个中性图标，避免空白） */
    fallbackIcon?: string
  }>(),
  {
    modelValue: '',
    options: undefined,
    allowSearch: true,
    clearable: true,
    disabled: false,
    placeholder: '',
    width: 420,
    fallbackIcon: 'ri-layout-grid-line',
  },
)

const emit = defineEmits<{
  'update:modelValue': [value: string]
}>()

const panelVisible = ref(false)
const keyword = ref('')
const style = ref<'all' | 'line' | 'fill'>('all')
const catalog = ref<string[]>(catalogCache ?? [])
const loading = ref(false)

const styleOptions = computed(() => [
  { label: t('core.common.iconPicker.styleAll'), value: 'all' },
  { label: t('core.common.iconPicker.styleLine'), value: 'line' },
  { label: t('core.common.iconPicker.styleFill'), value: 'fill' },
])

/** 全量清单：打开面板时拉一次，之后走模块级缓存 */
async function loadCatalog(): Promise<void> {
  if (props.options) {
    catalog.value = props.options
    return
  }
  if (catalogCache) {
    catalog.value = catalogCache
    return
  }
  loading.value = true
  try {
    const response = await fetch(catalogUrl)
    catalogCache = (await response.json()) as string[]
    catalog.value = catalogCache
  } catch {
    // 拉不到清单就退化成「空」，至少不影响已选图标的展示
    catalog.value = []
  } finally {
    loading.value = false
  }
}

/**
 * 搜索同时匹配 `ri-xxx-line` 与去掉前缀的 `xxx`：
 * 用户既可能记得字形类名，也可能只记得业务词。
 */
const matched = computed(() => {
  const word = keyword.value.trim().toLowerCase()
  return catalog.value.filter((name) => {
    if (style.value === 'line' && !name.endsWith('-line')) {
      return false
    }
    if (style.value === 'fill' && !name.endsWith('-fill')) {
      return false
    }
    if (!word) {
      return true
    }
    return name.includes(word) || name.replace(/^ri-/, '').includes(word)
  })
})

const visible = computed(() => matched.value.slice(0, RENDER_LIMIT))

watch(panelVisible, (open) => {
  if (!open) {
    keyword.value = ''
    return
  }
  void loadCatalog()
  // 全量字体是选图标的必要前提：子集里没有的名字，选出来也得能显示
  void ensureFullIconFont()
})

function pick(name: string): void {
  emit('update:modelValue', name)
  panelVisible.value = false
  keyword.value = ''
}
</script>

<style scoped>
.art-icon-picker {
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.art-icon-picker-toolbar {
  display: flex;
  gap: 8px;
  align-items: center;
}

/* 搜索框吃掉剩余宽度，风格切换器不参与收缩（否则三档挤成一条） */
.art-icon-picker-toolbar :deep(.el-input) {
  flex: 1;
  min-width: 0;
}

.art-icon-picker-toolbar :deep(.el-segmented) {
  flex-shrink: 0;
}

.art-icon-picker-grid {
  display: grid;
  grid-template-columns: repeat(9, 1fr);
  gap: 6px;
  max-height: 288px;
  overflow-y: auto;
}

.art-icon-picker-item {
  display: flex;
  align-items: center;
  justify-content: center;
  width: 34px;
  height: 34px;
  color: var(--art-sub);
  cursor: pointer;
  background: transparent;
  border: 1px solid transparent;
  border-radius: 6px;
}

.art-icon-picker-item:hover {
  color: var(--el-color-primary);
  background: var(--art-hover-bg);
}

.art-icon-picker-item.is-active {
  color: var(--el-color-primary);
  background: var(--el-color-primary-light-9);
  border-color: var(--el-color-primary-light-7);
}

.art-icon-picker-empty {
  display: flex;
  gap: 6px;
  align-items: center;
  justify-content: center;
  padding: 16px 0;
  font-size: 12px;
  color: var(--art-muted);
}

.art-icon-picker-footer {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding-top: 6px;
  border-top: 1px solid var(--art-card-border);
}

.art-icon-picker-count {
  font-size: 12px;
  color: var(--art-muted);
}
</style>
