<template>
  <el-dialog
    ref="dialogRef"
    :model-value="modelValue"
    :title="title"
    :width="width"
    :fullscreen="maximized || isMobile"
    :draggable="draggable && !maximized"
    :overflow="draggable"
    :align-center="position === 'center'"
    :close-on-click-modal="false"
    :close-on-press-escape="!saving"
    destroy-on-close
    append-to-body
    @update:model-value="onUpdate"
    @open="onOpen"
    @closed="onClosed"
  >
    <!--
      只有开了 `maximizable` 才接管头部：默认头部的样式由 el-dialog 负责，
      重写会在没开最大化的弹窗上产生细微差异（这类「顺手改一下所有弹窗」最容易踩到版式）。
    -->
    <template v-if="maximizable" #header="{ titleId, titleClass }">
      <div class="art-dialog-header">
        <span :id="titleId" :class="titleClass" class="art-dialog-title">{{ title }}</span>
        <el-tooltip
          :content="t(maximized ? 'core.common.dialog.restore' : 'core.common.dialog.maximize')"
          placement="top"
        >
          <el-button
            text
            circle
            class="art-dialog-maximize"
            :aria-label="t(maximized ? 'core.common.dialog.restore' : 'core.common.dialog.maximize')"
            @click="maximized = !maximized"
          >
            <el-icon><ArtIcon :name="maximized ? 'icon-fullscreen-exit' : 'icon-fullscreen'" /></el-icon>
          </el-button>
        </el-tooltip>
      </div>
    </template>

    <div v-loading="loading" class="art-dialog-body">
      <slot />
    </div>
    <template #footer>
      <el-button :disabled="saving" @click="onUpdate(false)">
        {{ cancelText || t('core.common.cancel') }}
      </el-button>
      <el-button type="primary" :loading="saving" @click="emit('submit')">
        {{ confirmText || t('core.common.confirm') }}
      </el-button>
    </template>
  </el-dialog>
</template>

<script setup lang="ts">
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import ArtIcon from './ArtIcon.vue'
import { useBreakpoint } from '@/composables/useBreakpoint'

/**
 * CRUD 弹窗外壳。
 *
 * 三个固定行为，页面不必再各写一遍：
 *  - `destroy-on-close`：**修「关掉再打开还留着上次校验红框」**（el-dialog 默认不销毁内容，
 *    表单实例还在，错误态自然也在）；顺带让筛选树、下拉展开态每次都干净；
 *  - `close-on-click-modal=false`：表单里误点遮罩就丢掉刚填的内容，代价太高；
 *  - 底部两个按钮：保存中禁用取消、只维护一份 loading。
 *
 * 两个**按需开启**的增强（默认关闭，老页面视觉与行为完全不变）：
 *  - `draggable`：标题栏可拖动。`overflow` 一并打开，否则拖出窗口边界就再也抓不回来；
 *    位置不会持久化 —— 关掉再开回到居中，避免「上次拖到屏幕外」变成永久打不开。
 *  - `maximizable`：头部多一个最大化 / 还原按钮。**没有**`resizable`（el-dialog 至今不内置），
 *    需要自由拉伸请用抽屉（`el-drawer` 2.11+ 有 `resizable`）。
 *
 * 多开时的层级交给 el-dialog 自己处理：每弹一个都会拿到更大的 `z-index`。
 * 「点旧窗口把它提到最前」没有实现 —— 要做得自己接管 z-index 栈，收益不抵风险。
 */
const props = withDefaults(
  defineProps<{
    modelValue: boolean
    title: string
    width?: string
    loading?: boolean
    saving?: boolean
    cancelText?: string
    confirmText?: string
    /** 标题栏可拖动（默认关） */
    draggable?: boolean
    /** 显示最大化 / 还原按钮（默认关） */
    maximizable?: boolean
    /**
     * 垂直位置：`top`（默认，`margin-top: 15vh`）或 `center`（垂直居中）。
     *
     * 内容很短的确认框居中更自然；长表单保持靠上，用户视线不用来回扫。
     */
    position?: 'top' | 'center'
  }>(),
  {
    width: '560px',
    loading: false,
    saving: false,
    cancelText: '',
    confirmText: '',
    draggable: false,
    maximizable: false,
    position: 'top',
  },
)

const emit = defineEmits<{
  'update:modelValue': [value: boolean]
  /** 点「确定」：由页面调用 submitForm()，成功后自行关闭 */
  submit: []
  /** 关闭动画结束：需要重新计量的页面可以在这时 doLayout */
  closed: []
}>()

const { t } = useI18n({ useScope: 'global' })

const { isMobile } = useBreakpoint()

const maximized = ref(false)
const dialogRef = ref<{ $el?: HTMLElement } | null>(null)

/**
 * 每次打开都把上一次拖动的位置清掉。
 *
 * `el-dialog` 的拖动是直接改 `.el-dialog` 的内联 `transform`，关闭时**不会**复位 ——
 * 用户把弹窗拖到右下角，下次再打开还是在那儿，看起来像「弹窗跑丢了」。
 */
function onOpen(): void {
  if (!props.draggable) {
    return
  }
  const el = dialogRef.value?.$el?.querySelector<HTMLElement>('.el-dialog')
  if (el) {
    el.style.transform = ''
  }
}

function onUpdate(value: boolean): void {
  emit('update:modelValue', value)
}

function onClosed(): void {
  // 关闭时收回最大化：下次打开应该回到页面声明的宽度，而不是全屏
  maximized.value = false
  emit('closed')
}
</script>

<style scoped>
.art-dialog-header {
  display: flex;
  gap: 8px;
  align-items: center;
  justify-content: space-between;
  padding-right: 24px;
}

.art-dialog-title {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.art-dialog-maximize {
  flex: 0 0 auto;
}

/*
 * 手机端：弹窗全屏 + 表单标签改为上下结构。
 *
 * 桌面弹窗固定 560px、表单用 `FORM_LABEL_WIDTH.BASE`（96px）左右排；手机上这 96px
 * 会吃掉三分之一宽度，输入框只剩 200px 左右，长一点的账户名/URL 根本看不全。
 * 标签移到输入框上方后，宽度全部让给内容（这也是 iOS/Android 原生表单的形态）。
 */
@media (max-width: 768px) {
  .art-dialog-body :deep(.el-form-item) {
    flex-direction: column;
    align-items: flex-start;
  }

  .art-dialog-body :deep(.el-form-item__label) {
    width: auto !important;
    padding: 0 0 4px;
    line-height: 1.4;
  }

  .art-dialog-body :deep(.el-form-item__content) {
    width: 100%;
    margin-left: 0 !important;
  }
}
</style>
