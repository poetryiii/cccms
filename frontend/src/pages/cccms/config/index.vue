<template>
  <div class="art-fill art-fill--keep-scroll">
    <!--
      `art-fill--keep-scroll`：配置项多、卡片头又有搜索和保存按钮，
      所以窄屏也不走「整页滚动」降级，滚动条留在卡片内的配置列表上（见 styles/app.css）。
    -->
    <el-card class="cfg" shadow="never">
      <template #header>
        <div class="cfg-head">
          <div class="cfg-head-left">
            <span class="cfg-title">{{ t('cccms.config.pageTitle') }}</span>
            <el-tag v-if="dirtyCount" type="warning" effect="light" size="small">
              {{ t('cccms.config.dirtyCount', { count: dirtyCount }) }}
            </el-tag>
            <span v-else class="cfg-count">{{ t('cccms.config.totalCount', { count: scopeItems.length }) }}</span>
          </div>

          <div class="cfg-head-right">
            <el-input v-model="keyword" :placeholder="t('cccms.config.searchPlaceholder')" clearable class="cfg-search"
              ><template #prefix><i class="ri-search-line" /></template
            ></el-input>
            <el-button @click="reload"
              ><template #icon><i class="ri-refresh-line" /></template>{{ t('core.common.refresh') }}</el-button
            >
            <el-button :disabled="!dirtyCount" @click="discard"
              ><template #icon><i class="ri-restart-line" /></template>
              {{ t('cccms.config.discard') }}
            </el-button>
            <el-button
              v-auth="'cccms:config:save'"
              type="primary"
              :loading="saving"
              :disabled="!dirtyCount"
              @click="onSave"
              ><template #icon><i class="ri-check-line" /></template>
              {{ dirtyCount ? t('cccms.config.saveCount', { count: dirtyCount }) : t('core.common.save') }}
            </el-button>
          </div>
        </div>
      </template>

      <!--
        插件切换：配置项按归属分片（'' = 系统级，永远排第一）。

        和下面的分组导航是**同一个组件**（ConfigNav，横排 + 自己横滑），
        不再用 el-tabs 另起一套样式：两处都是「切换一组配置项」，长得一样、点起来才一致。

        为什么不用左侧二级菜单：菜单每加一个节点就要多一份权限，每个角色都得重新授权，
        否则进页面直接 403；手机端二级菜单也没有合适的展开形态，横排条横滑即可。
      -->
      <nav v-if="pluginNav.length > 1" class="cfg-plugins">
        <ConfigNav inline :items="pluginNav" :active="searching ? null : activePlugin" @select="selectPlugin" />
      </nav>

      <div class="cfg-body">
        <!-- 分组导航：点击滚动到对应分组，滚动时自动高亮当前分组 -->
        <aside v-if="showAside" class="cfg-aside">
          <ConfigNav :items="asideItems" :active="asideActive" @select="scrollToGroup" />
        </aside>

        <!-- 表单 -->
        <div ref="mainRef" class="cfg-main" @scroll.passive="onMainScroll">
          <el-skeleton v-if="loading" :rows="8" animated />

          <el-empty
            v-else-if="!visibleGroups.length"
            :description="keyword ? t('cccms.config.noMatch') : t('cccms.config.empty')"
          />

          <template v-else>
            <section
              v-for="g in visibleGroups"
              :key="g.name"
              :ref="(el: unknown) => setSectionRef(g.name, el)"
              class="cfg-section"
            >
              <h3 class="cfg-section-title">{{ g.label }}</h3>

              <!--
                标签列放宽到 260px：配置标题 + 键名要排在同一行（键名是等宽字体的长下划线串），
                180px 塞不下，键名只能被挤到第二行。取值来自 `CONFIG_LABEL_WIDTH`（显式例外）。
              -->
              <el-form :label-width="CONFIG_LABEL_WIDTH" label-position="right">
                <el-form-item v-for="item in g.items" :key="item.name" :class="{ 'is-dirty': isDirty(item.name) }">
                  <template #label>
                    <div class="cfg-label">
                      <!-- 搜索结果跨 Tab 平铺：没有这枚徽标就看不出某项属于哪个插件 -->
                      <span v-if="searching" class="cfg-label-plugin">{{ pluginLabel(item.plugin || '') }}</span>
                      <span v-if="item.plugin && item.has_value === false" class="cfg-label-plugin">{{ t('cccms.config.notConfigured') }}</span>
                      <span v-if="item.admin_only === 1" class="cfg-label-guard">{{ t('cccms.config.adminOnly') }}</span>
                      <span class="cfg-label-text">{{ item.title || item.name }}</span>
                      <button type="button" class="cfg-label-key" :title="item.name" @click="copyKey(item.name)">
                        {{ displayKey(item) }}
                      </button>
                    </div>
                  </template>

                  <div class="cfg-field">
                    <el-switch
                      v-if="item.type === 'switch'"
                      v-model="values[item.name]"
                      :disabled="locked(item)"
                      :active-value="1"
                      :inactive-value="0"
                    />

                    <el-radio-group
                      v-else-if="item.type === 'radio'"
                      v-model="values[item.name]"
                      :disabled="locked(item)"
                    >
                      <el-radio v-for="opt in parseOptions(item)" :key="String(opt.value)" :value="opt.value">
                        {{ opt.label }}
                      </el-radio>
                    </el-radio-group>

                    <el-select
                      v-else-if="item.type === 'select'"
                      v-model="values[item.name]"
                      :disabled="locked(item)"
                      :placeholder="t('cccms.config.selectPlaceholder')"
                      style="width: 260px"
                    >
                      <el-option
                        v-for="opt in parseOptions(item)"
                        :key="String(opt.value)"
                        :label="opt.label"
                        :value="opt.value"
                      />
                    </el-select>

                    <el-input-number
                      v-else-if="item.type === 'input-number'"
                      v-model="values[item.name]"
                      :disabled="locked(item)"
                      :min="numberMin(item)"
                      :max="numberMax(item)"
                      controls-position="right"
                      style="width: 200px"
                    />

                    <el-input
                      v-else-if="item.type === 'textarea'"
                      :ref="(el: unknown) => setTextareaRef(item.name, el)"
                      v-model="values[item.name]"
                      :disabled="locked(item)"
                      type="textarea"
                      :autosize="{ minRows: 2, maxRows: 6 }"
                      style="max-width: 560px"
                    />

                    <el-input
                      v-else-if="item.type === 'password'"
                      v-model="values[item.name]"
                      :disabled="locked(item)"
                      type="password"
                      show-password
                      :placeholder="t('cccms.config.passwordPlaceholder')"
                      style="max-width: 420px"
                    />

                    <!-- 颜色项：预设色与主题设置抽屉共用一份，面板里也能直接敲十六进制 -->
                    <el-color-picker
                      v-else-if="isColorItem(item)"
                      v-model="values[item.name]"
                      :disabled="locked(item)"
                      :predefine="COLOR_PRESETS"
                    />

                    <el-input
                      v-else
                      v-model="values[item.name]"
                      :disabled="locked(item)"
                      :placeholder="t('cccms.config.inputPlaceholder')"
                      style="max-width: 420px"
                    />

                    <!--
                      水印内容：常用变量标签，点一下插入到光标处（写法随界面语言：中文 `{用户名}` / 英文 `{username}`）。
                      ⚠️ 必须放在上面那条 v-if / v-else-if 链**之外**：插在链中间会截断条件链，
                      使 `v-else` 对其它类型也命中，多渲染一个默认输入框（两个框绑定同一个值，输入会同步）。
                    -->
                    <div v-if="item.name === 'watermark.content'" class="cfg-vars">
                      <span class="cfg-vars-label">{{ t('cccms.config.wmVarHint') }}</span>
                      <button
                        v-for="v in WATERMARK_VARS"
                        :key="v.en"
                        type="button"
                        class="cfg-var"
                        @click="insertWatermarkVar(item.name, watermarkVarToken(v, currentLocale))"
                      >
                        <code>{{ watermarkVarToken(v, currentLocale) }}</code>
                      </button>
                    </div>

                    <!-- 版本回滚入口（有上一版时才出现） -->
                    <RollbackAction :item="item" @changed="reload" />

                    <div v-if="item.remark" class="cfg-remark">{{ item.remark }}</div>
                  </div>
                </el-form-item>
              </el-form>
            </section>
          </template>
        </div>
      </div>
    </el-card>
  </div>
</template>

<script setup lang="ts">
defineOptions({ name: 'cccms:config' })

import { computed, nextTick, onMounted, onUnmounted, reactive, ref, watch } from 'vue'
import { onBeforeRouteLeave } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { ElMessage } from 'element-plus'
import { confirmDanger } from '@/utils/confirm'
import { configList, configSave, type ConfigItem, type ConfigOption } from '@/api/config'
import { currentLocale } from '@/locales'
import { useUserStore } from '@/stores/user'
import { copyText } from '@/utils/clipboard'
import { PRESET_COLORS } from '@/utils/theme'
import { WATERMARK_VARS, watermarkVarToken } from '@/utils/watermark'
import { CONFIG_LABEL_WIDTH } from '@/utils/form'
import { MAX_PAGE_SIZE } from '@/utils/pagination'
// 项目没有配组件自动导入：用到哪个组件就必须手写 import，漏了会退化成未知原生标签
import ConfigNav from './ConfigNav.vue'
import RollbackAction from './RollbackAction.vue'

const { t, te } = useI18n({ useScope: 'global' })
const userStore = useUserStore()

/**
 * 仅超管可改的项（插件凭证开关、开放重定向白名单、证书校验等）。
 *
 * 后端对这类键是**整批拒绝**：非超管提交时只要命中一个，整次保存全部失败。
 * 所以必须在输入层就禁掉，否则用户改 5 个普通项 + 1 个超管项，会一起丢掉。
 */
function locked(item: ConfigItem): boolean {
  return item.admin_only === 1 && !userStore.superAdmin
}

/** 无分组的兜底键（用于过滤，不用于展示） */
const UNGROUPED = '__ungrouped__'

const loading = ref(false)
const saving = ref(false)
const items = ref<ConfigItem[]>([])
const keyword = ref('')

/** 左侧导航当前高亮的分组（'' = 顶部「全部」） */
const activeGroup = ref('')

/** 当前插件 Tab（'' = 系统级配置） */
const activePlugin = ref('')

/** 表单当前值 */
const values = reactive<Record<string, any>>({})
/** 加载时的快照，用于判断哪些项被改过 */
const original = ref<Record<string, any>>({})

/* ---------- 取值与比较 ---------- */

function normalize(item: ConfigItem): unknown {
  const raw = item.value ?? ''
  if (item.type === 'switch') {
    return Number(raw) === 1 ? 1 : 0
  }
  if (item.type === 'input-number') {
    const num = Number(raw)
    return Number.isFinite(num) ? num : 0
  }
  return raw
}

/**
 * input-number 的下限。
 *
 * 绝大多数配置（分页条数、次数、时长…）不允许负数，统一 0；
 * 但「倾斜角度」这类配置需要负值（水印向左倾斜），故按配置名放行。
 */
function numberMin(item: ConfigItem): number {
  return item.name.includes('angle') ? -180 : 0
}

/**
 * input-number 的上限。
 *
 * 只有「默认分页条数」需要封顶：后端 `PageInput::MAX_LIMIT` 是 200，配成更大值时
 * 前端按配置值算总页数、后端每页只回 200 条，后段数据就翻不到了（见 `utils/pagination`）。
 * 其余项（时长、次数、像素）没有统一上限，保持 el-input-number 默认的无上限。
 */
function numberMax(item: ConfigItem): number {
  return item.name === 'ui.page_size' ? MAX_PAGE_SIZE : Infinity
}

/** 颜色项的预设色：与主题设置抽屉共用一份，避免两处色板走岔 */
const COLOR_PRESETS = PRESET_COLORS.map((c) => c.value)

/**
 * 是否是颜色项。
 *
 * 正常按 `sys_config.type = 'color'` 判断；`ui.theme_primary` 在旧库里还是 `input`
 * （只改 seed 不会动存量数据），这里按配置名兜底，省掉一次强制 SQL 迁移。
 */
function isColorItem(item: ConfigItem): boolean {
  return item.type === 'color' || item.name === 'ui.theme_primary'
}

function parseOptions(item: ConfigItem): ConfigOption[] {
  const raw = item.options
  if (!raw) {
    return []
  }
  if (Array.isArray(raw)) {
    return raw as ConfigOption[]
  }
  if (typeof raw === 'string') {
    try {
      const parsed = JSON.parse(raw)
      return Array.isArray(parsed) ? (parsed as ConfigOption[]) : []
    } catch {
      return []
    }
  }
  return []
}

function isDirty(name: string): boolean {
  // 配置值都是标量（string / number），全等比较即可，无需 JSON.stringify
  return values[name] !== original.value[name]
}

const dirtyKeys = computed(() => Object.keys(values).filter((key) => isDirty(key)))
const dirtyCount = computed(() => dirtyKeys.value.length)

/** 插件展示名：优先取 i18n，未登记的插件回退目录名（宁可显示原名，不做隐藏） */
function pluginLabel(name: string): string {
  if (!name) {
    return t('cccms.config.pluginSystem')
  }
  const key = `cccms.config.plugin.${name}`
  return te(key) ? t(key) : name
}

/**
 * 标签里展示的键名。
 *
 * 插件项的键是 `plugin.{插件}.{键}`：前缀在这页里是纯噪音（归属已经由插件切换条标明），
 * 留着会把 260px 的标签列挤爆——键名被压成一列单字，看着就像乱码。
 * 复制仍用完整键名（`copyKey(item.name)`），悬停 `title` 也能看到全名。
 */
function displayKey(item: ConfigItem): string {
  const prefix = `plugin.${item.plugin}.`
  return item.plugin && item.name.startsWith(prefix) ? item.name.slice(prefix.length) : item.name
}

/* ---------- 过滤与分组 ---------- */

/**
 * 是否处于搜索态。
 *
 * 搜索**跨 Tab**：配置项分散到各插件后，只搜当前 Tab 会让用户不知道该切到哪一页；
 * 搜索态下平铺全部命中项，并用徽标标出归属插件。
 */
const searching = computed(() => keyword.value.trim() !== '')

/**
 * 云存储凭证项与存储驱动的前缀对应关系。
 *
 * 上传分组里的凭证项只在「存储驱动」选中对应驱动时展示：避免给 OSS 填 COS 的密钥。
 * 只是**不展示**，值仍留在 `values` 里 —— 来回切换驱动不会丢掉之前填过的配置，
 * 保存时按 dirty 项一并提交。
 */
const DRIVER_PREFIX: Record<string, string> = {
  oss: 'upload.oss_',
  cos: 'upload.cos_',
  qiniu: 'upload.qiniu_',
  tos: 'upload.tos_',
}

function driverVisible(name: string): boolean {
  const owner = Object.keys(DRIVER_PREFIX).find((driver) => name.startsWith(DRIVER_PREFIX[driver]))
  return owner === undefined || owner === String(values['upload.storage_driver'] ?? '')
}

/**
 * 关键词命中的全部配置项（跨插件），并去掉「按存储驱动隐藏」的项。
 *
 * 插件导航的计数与下方列表都从这里取：两处各算一遍，边搜边看的计数迟早对不上。
 */
const hits = computed(() => {
  const kw = keyword.value.trim().toLowerCase()
  const list = kw
    ? items.value.filter((item) =>
        [item.title, item.name, item.remark].some((text) => (text || '').toLowerCase().includes(kw)),
      )
    : items.value
  return list.filter((item) => driverVisible(item.name))
})

/** 当前作用域内的项：搜索态 = 全部命中项（跨插件平铺），否则 = 当前插件 */
const scopeItems = computed(() =>
  searching.value ? hits.value : hits.value.filter((item) => (item.plugin || '') === activePlugin.value),
)

/* ---------- 插件导航 ---------- */

/**
 * 插件导航项：系统级（''）永远排第一，其余按名称排序；`count` 是当前筛选下的项数。
 *
 * 名单固定从**全量配置项**推导（不随搜索缩水）：否则搜到一半清空关键词，当前插件
 * 会被挤掉、再回落到系统级。计数走 `hits`，搜索态下 0 就是「这个插件没有命中」。
 * 只从已下发的项推导，不额外请求接口：没声明配置项的插件不会留下空入口。
 */
const pluginNav = computed(() => {
  const counts = new Map<string, number>()
  for (const item of hits.value) {
    const name = item.plugin || ''
    counts.set(name, (counts.get(name) ?? 0) + 1)
  }
  const names = Array.from(new Set(items.value.map((item) => item.plugin || '')))
  return names
    .sort((a, b) => (a === '' ? -1 : b === '' ? 1 : a.localeCompare(b)))
    .map((name) => ({ name, count: counts.get(name) ?? 0, label: pluginLabel(name) }))
})

/** 点插件导航：顺手清掉关键词——搜索是跨插件的，留着关键词点谁都不会变 */
function selectPlugin(name: string): void {
  keyword.value = ''
  activePlugin.value = name
}

/** 分组展示名：优先后端翻译下发的 group_label，回退原始 group；无分组用「未分组」 */
function groupLabel(item: ConfigItem): string {
  return item.group_label || item.group || t('cccms.config.ungrouped')
}

const visibleGroups = computed(() => {
  const bucket = new Map<string, { label: string; items: ConfigItem[] }>()
  for (const item of scopeItems.value) {
    // 分桶键仍用 group（group_label 仅用于展示，不能作过滤值）
    const name = item.group || UNGROUPED
    const cur = bucket.get(name)
    if (cur) {
      cur.items.push(item)
    } else {
      bucket.set(name, { label: groupLabel(item), items: [item] })
    }
  }
  return Array.from(bucket, ([name, value]) => ({ name, label: value.label, items: value.items }))
})

/**
 * 分组导航项。
 *
 * 由 visibleGroups 派生，不再独立数一遍：导航与列表的分组顺序、条数必须完全一致，
 * 两处各写一份过滤逻辑，改了条件只改一处就会对不上。
 */
const groups = computed(() =>
  visibleGroups.value.map((g) => ({ name: g.name, label: g.label, count: g.items.length })),
)

/**
 * 左侧导航项：顶部「全部」+ 各分组（'' 代表「全部」，与 activeGroup 的空值语义一致）。
 *
 * 只有一个分组时不再拼「全部」：它和该分组指向同一批配置项、条数也一样，
 * 并排显示就是两个一模一样的条目，点哪个效果都相同。
 */
const asideItems = computed(() => {
  if (groups.value.length <= 1) {
    return groups.value
  }
  return [{ name: '', label: t('cccms.config.all'), count: scopeItems.value.length }, ...groups.value]
})

/**
 * 左侧导航高亮：多分组时看滚动位置（'' = 顶部的「全部」）；
 * 单分组时列表里只有那一项，始终高亮它，否则导航里一条高亮都没有，看着像没生效。
 */
const asideActive = computed(() => {
  if (groups.value.length > 1) {
    return activeGroup.value
  }
  return groups.value[0]?.name ?? null
})

/**
 * 分组导航是否显示。
 *
 * 只要当前作用域里有配置项就显示：此前按「分组数 > 1」隐藏，导致配置项少的插件
 * 连左侧栏都不见了，反被当成页面缺失。
 * 配置项少时左侧只有一两条也不该消失——版面稳定比省下那 170px 更要紧。
 */
const showAside = computed(() => groups.value.length > 0)

/* ---------- 左侧分组导航：点击跳转 + 滚动联动高亮 ---------- */

/** 右侧滚动容器 */
const mainRef = ref<HTMLElement | null>(null)

/** 各分组 section 的 DOM（按分组 key 索引） */
const sectionRefs = new Map<string, HTMLElement>()

/** 点击导航后的短暂锁定：平滑滚动途中的中间位置不应改写目标高亮 */
let highlightLocked = false
let unlockTimer: ReturnType<typeof setTimeout> | undefined

function setSectionRef(name: string, el: unknown): void {
  if (el) {
    sectionRefs.set(name, el as HTMLElement)
  } else {
    sectionRefs.delete(name)
  }
}

/** 分组 section 顶部在滚动内容中的位置 */
function sectionOffset(el: HTMLElement, main: HTMLElement): number {
  return el.getBoundingClientRect().top - main.getBoundingClientRect().top + main.scrollTop
}

/** 按当前滚动位置算出应高亮的分组：顶部为「全部」，滚到底取最后一组 */
function syncActiveGroup(): void {
  const main = mainRef.value
  const list = visibleGroups.value
  if (!main || !list.length) {
    activeGroup.value = ''
    return
  }

  // 内容不足一屏：没有可滚动的位置，只清掉已不存在的分组高亮
  if (main.scrollHeight <= main.clientHeight + 2) {
    if (!list.some((g) => g.name === activeGroup.value)) {
      activeGroup.value = ''
    }
    return
  }

  if (main.scrollTop <= 2) {
    activeGroup.value = ''
    return
  }

  // 滚到底：最后一组往往撑不满一屏，直接判定为最后一组
  if (main.scrollTop + main.clientHeight >= main.scrollHeight - 2) {
    activeGroup.value = list[list.length - 1].name
    return
  }

  // 取「顶部已越过 24px」的最后一个分组
  const threshold = main.scrollTop + 24
  let current = list[0].name
  for (const g of list) {
    const el = sectionRefs.get(g.name)
    if (el && sectionOffset(el, main) <= threshold) {
      current = g.name
    }
  }
  activeGroup.value = current
}

function scrollToGroup(name: string): void {
  const main = mainRef.value
  activeGroup.value = name

  highlightLocked = true
  clearTimeout(unlockTimer)
  unlockTimer = setTimeout(() => {
    highlightLocked = false
    syncActiveGroup()
  }, 420)

  if (!main) {
    return
  }
  if (!name) {
    main.scrollTo({ top: 0, behavior: 'smooth' })
    return
  }
  const el = sectionRefs.get(name)
  if (el) {
    main.scrollTo({ top: Math.max(sectionOffset(el, main) - 12, 0), behavior: 'smooth' })
  }
}

/** 滚动时同步高亮（模板上以 passive 方式绑定） */
function onMainScroll(): void {
  if (highlightLocked) {
    return
  }
  syncActiveGroup()
}

/* ---------- 加载与保存 ---------- */

async function reload(): Promise<void> {
  loading.value = true
  try {
    const list = await configList()
    items.value = list

    const next: Record<string, any> = {}
    for (const item of list) {
      next[item.name] = normalize(item)
    }

    // 清掉已删除的键，再覆盖当前值
    Object.keys(values).forEach((key) => {
      if (!(key in next)) {
        delete values[key]
      }
    })
    Object.assign(values, next)
    original.value = JSON.parse(JSON.stringify(next))
  } finally {
    loading.value = false
    // 列表重绘后重算高亮（分组可能增减）
    void nextTick(syncActiveGroup)
  }
}

/** 可见分组变了：回到顶部并重置高亮（搜索、切 Tab 都会换掉整组配置项） */
function resetGroupScroll(): void {
  activeGroup.value = ''
  void nextTick(() => {
    mainRef.value?.scrollTo({ top: 0 })
    syncActiveGroup()
  })
}

watch(keyword, resetGroupScroll)
watch(activePlugin, resetGroupScroll)

// 配置项增减可能让当前插件消失（插件被停用 / 配置项全部删除）：回落到第一个
watch(pluginNav, (nav) => {
  if (!nav.some((entry) => entry.name === activePlugin.value)) {
    activePlugin.value = nav[0]?.name ?? ''
  }
})

/**
 * 语言切换后只刷新**展示文案**（配置项名 / 分组名 / 选项标签）。
 *
 * 这三样都是后端按 `Accept-Language` 翻译后下发的（见 `ConfigLogic::localize()`），
 * 不跟着前端 i18n 变，必须重新请求一次。
 *
 * 但不能直接调 `reload()`：它会把 `values` 整体覆盖成服务端值 —— 用户正编辑到一半的
 * 改动会凭空消失，`original` 同时被重置使 `dirtyCount` 归零，于是连「未保存」的离开
 * 确认都不再弹（静默丢数据）。这里只原地覆盖纯展示字段，`value` 一律不动。
 */
async function relocalize(): Promise<void> {
  try {
    const list = await configList()
    const fresh = new Map(list.map((item) => [item.name, item]))

    items.value.forEach((item) => {
      const next = fresh.get(item.name)
      if (!next) {
        return
      }
      item.title = next.title
      // group 是过滤用的原始值（不随语言变），group_label 才是展示名，两个都要跟上
      item.group = next.group
      item.group_label = next.group_label
      item.options = next.options
      item.remark = next.remark
    })
  } catch {
    // 切语言的附带刷新失败不该打断页面：文案短暂不一致，好过弹一个错误框
  }
}

watch(currentLocale, () => {
  void relocalize()
})

function discard(): void {
  Object.assign(values, JSON.parse(JSON.stringify(original.value)))
  ElMessage.info(t('cccms.config.discarded'))
}

async function onSave(): Promise<void> {
  if (!dirtyCount.value) {
    return
  }
  // 只提交变更项，避免用陈旧值覆盖其他字段
  const payload: Record<string, unknown> = Object.fromEntries(dirtyKeys.value.map((key) => [key, values[key]]))

  saving.value = true
  try {
    const res = await configSave(payload)
    ElMessage.success(t('cccms.config.savedCount', { count: res?.updated ?? dirtyCount.value }))
    await reload()
  } finally {
    saving.value = false
  }
}

async function copyKey(name: string): Promise<void> {
  if (await copyText(name)) {
    ElMessage.success(t('cccms.config.copied', { name }))
  } else {
    ElMessage.warning(t('cccms.config.copyFailed'))
  }
}

/* ---------- 水印内容：常用变量标签 ---------- */

/** textarea 的组件实例（按配置名索引）：点变量标签时要往光标处插入 */
const textareaRefs = new Map<string, { textarea?: HTMLTextAreaElement }>()

function setTextareaRef(name: string, el: unknown): void {
  if (el) {
    textareaRefs.set(name, el as { textarea?: HTMLTextAreaElement })
  } else {
    textareaRefs.delete(name)
  }
}

/** 把变量占位符插入到水印内容的**光标处**（未聚焦 / 无光标时追加到末尾） */
function insertWatermarkVar(name: string, token: string): void {
  const current = String(values[name] ?? '')
  const el = textareaRefs.get(name)?.textarea
  const start = el?.selectionStart ?? current.length
  const end = el?.selectionEnd ?? current.length

  values[name] = current.slice(0, start) + token + current.slice(end)

  if (el) {
    void nextTick(() => {
      el.focus()
      const pos = start + token.length
      el.setSelectionRange(pos, pos)
    })
  }
}

/* ---------- 未保存提示 ---------- */

onBeforeRouteLeave(async () => {
  if (!dirtyCount.value) {
    return true
  }

  return confirmDanger(t('cccms.config.leaveConfirm'), t('cccms.config.leaveTitle'), {
    confirmButtonText: t('cccms.config.leaveConfirmButton'),
    cancelButtonText: t('cccms.config.stayButton'),
  })
})

function handleBeforeUnload(event: BeforeUnloadEvent): void {
  if (dirtyCount.value) {
    event.preventDefault()
  }
}

onMounted(() => {
  window.addEventListener('beforeunload', handleBeforeUnload)
  void reload()
})

onUnmounted(() => {
  window.removeEventListener('beforeunload', handleBeforeUnload)
  clearTimeout(unlockTimer)
})
</script>

<style scoped>
.cfg {
  display: flex;
  flex: 1;
  flex-direction: column;
  min-width: 0;
  max-width: 100%;
  min-height: 0;
}

.cfg :deep(.el-card__body) {
  display: flex;
  /* 插件 Tab 在上、cfg-body 在下；cfg-body 内部再左右分栏（aside + main） */
  flex-direction: column;
  flex: 1;
  min-width: 0;
  min-height: 0;
  padding: 0;
}

/* ---- 插件切换条：只负责横滑与分隔线，列表样式与左侧分组导航共用 ConfigNav ---- */
.cfg-plugins {
  flex: none;
  padding: 10px 18px;
  overflow-x: auto;
  overflow-y: hidden;
  border-bottom: 1px solid var(--art-card-border);
  -webkit-overflow-scrolling: touch;
}

.cfg-head {
  display: flex;
  flex-wrap: wrap;
  gap: 12px;
  align-items: center;
  justify-content: space-between;
}

.cfg-head-left {
  display: flex;
  gap: 10px;
  align-items: center;
}

.cfg-title {
  font-size: 15px;
  font-weight: 600;
  color: var(--art-main);
}

.cfg-count {
  font-size: 12px;
  color: var(--art-muted);
}

.cfg-head-right {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  align-items: center;
}

.cfg-search {
  width: 220px;
}

.cfg-body {
  display: flex;
  flex: 1;
  /* 作为 .el-card__body 的 flex 子项：不给 min-width 时 min-content 会参与撑宽，
     手机上右侧内容一宽就把卡片撑出屏幕（卡片本身 overflow:hidden，横向滚动条就落在内部容器上） */
  min-width: 0;
  min-height: 0;
}

/* ---- 左侧分组（列表本身是 ConfigNav，这里只管容器） ---- */
.cfg-aside {
  flex: 0 0 170px;
  padding: 10px;
  overflow-y: auto;
  border-right: 1px solid var(--art-card-border);
}

/* ---- 右侧表单 ---- */
.cfg-main {
  flex: 1;
  /* 宽度只跟随容器：内容（长备注 / 长配置名 / 单选文案）再长也换行，不撑出屏幕 */
  min-width: 0;
  max-width: 100%;
  padding: 18px 24px 24px;
  overflow-x: hidden;
  overflow-y: auto;
}

.cfg-section {
  min-width: 0;
}

.cfg-section + .cfg-section {
  margin-top: 8px;
}

.cfg-section-title {
  padding-left: 10px;
  margin: 18px 0 14px;
  font-size: 13px;
  font-weight: 600;
  color: var(--art-main);
  border-left: 3px solid var(--el-color-primary);
}

/*
 * 标签行：配置标题在左、配置键（点一下复制）紧挨在其右侧，整排靠左。
 *
 * 原来是竖排（键名独占第二行）+ 表单标签右对齐，一个配置项白占两行高度，
 * 而且键名被推到右边缘，和标题看起来不是一组。
 * 键名是等宽字体的长下划线串：不给它换行就会顶穿标签列，所以它允许在**自己的框内折行**
 * （标题固定不缩，宽度都留给键名），折行后仍然在标题右侧。
 */
.cfg-label {
  display: flex;
  /* wrap：键名放不下时整块掉到第二行，而不是被压成一列单字 */
  flex-wrap: wrap;
  gap: 6px;
  align-items: center;
  justify-content: flex-start;
  max-width: 100%;
  line-height: 1.4;
  text-align: left;
}

/* 标题不参与压缩：否则长键名会把标题压成一列单字 */
.cfg-label-text {
  flex: 0 0 auto;
  color: var(--art-main);
  overflow-wrap: anywhere;
}

.cfg-label-plugin,
.cfg-label-guard {
  flex: 0 0 auto;
  padding: 0 7px;
  font-size: 11px;
  line-height: 18px;
  white-space: nowrap;
  border-radius: 999px;
}

.cfg-label-plugin {
  color: var(--el-color-primary);
  background: var(--el-color-primary-light-9);
}

/* 仅超管：用警告色区分「你不能改」和「这项还没配」 */
.cfg-label-guard {
  color: var(--el-color-warning);
  background: var(--el-color-warning-light-9);
}

.cfg-label-key {
  /* 宽度跟着内容走（悬停下划线只压在键名上）；nowrap 让它在放不下时整块换行，
     而不是每个字母单独占一行；真超长（>整列宽）才省略号，全名悬停可见 */
  flex: 0 1 auto;
  max-width: 100%;
  padding: 0;
  overflow: hidden;
  font-family: Consolas, Monaco, monospace;
  font-size: 11px;
  line-height: 1.3;
  color: var(--art-muted);
  text-align: left;
  text-overflow: ellipsis;
  white-space: nowrap;
  cursor: pointer;
  background: transparent;
  border: none;
}

/* 表单标签整排居左：`label-position="right"` 会把内容顶到标签列的右边缘 */
.cfg :deep(.el-form-item__label) {
  justify-content: flex-start;
  text-align: left;
}

.cfg-label-key:hover {
  color: var(--el-color-primary);
  text-decoration: underline;
}

.cfg-field {
  width: 100%;
  min-width: 0;
  max-width: 100%;
}

.cfg-gray {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
  align-items: center;
  margin-top: 2px;
}

.cfg-remark {
  margin-top: 4px;
  font-size: 12px;
  line-height: 1.6;
  color: var(--art-muted);
  /* 备注里常有很长的 URL / 英文字段名，不换行就会把表单撑宽 */
  overflow-wrap: anywhere;
  word-break: break-word;
}

/* 变更项左侧高亮 */
.cfg :deep(.el-form-item.is-dirty) {
  position: relative;
}

.cfg :deep(.el-form-item.is-dirty)::before {
  position: absolute;
  top: 8px;
  bottom: 8px;
  left: -12px;
  width: 3px;
  content: '';
  background: var(--el-color-warning);
  border-radius: 2px;
}

.cfg :deep(.el-form-item) {
  margin-bottom: 20px;
}

/* ---- 水印内容的常用变量标签（胶囊标签，点一下插入到光标处） ---- */
.cfg-vars {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  align-items: center;
  margin-top: 8px;
}

.cfg-vars-label {
  font-size: 12px;
  color: var(--art-muted);
}

.cfg-var {
  display: inline-flex;
  align-items: center;
  height: 24px;
  padding: 0 10px;
  font-family: Consolas, Monaco, monospace;
  font-size: 12px;
  line-height: 1;
  color: var(--el-color-primary);
  cursor: pointer;
  user-select: none;
  background: var(--el-color-primary-light-9);
  border: 1px solid var(--el-color-primary-light-7);
  border-radius: 999px;
  transition:
    color 0.15s ease,
    background 0.15s ease,
    border-color 0.15s ease;
}

.cfg-var code {
  font-family: inherit;
}

.cfg-var:hover {
  background: var(--el-color-primary-light-8);
  border-color: var(--el-color-primary-light-5);
}

.cfg-var:active {
  transform: scale(0.97);
}

/*
 * 手机端：左侧 170px 分组导航改成顶部横向胶囊条，表单标签改为上下结构。
 *
 * 原来左右并排 + `label-width="180px"`：375px 屏上分组导航独占 170px，
 * 右侧只剩约 150px，而标签本身就要 180px —— 输入框直接被标签盖住，
 * 这正是「右侧内容被遮挡」的原因。分组导航横排后两者都不再抢宽度。
 */
@media (max-width: 768px) {
  /* 插件切换条贴边留白收一档 */
  .cfg-plugins {
    padding: 8px 12px;
  }

  .cfg-head-right {
    width: 100%;
  }

  .cfg-search {
    flex: 1 1 100%;
    width: 100%;
  }

  .cfg-body {
    flex-direction: column;
  }

  .cfg-head-left {
    flex-wrap: wrap;
    min-width: 0;
  }

  /* 分组导航本身可以横向滑动，但只在自己的容器里滚，不撑宽 body */
  .cfg-aside {
    flex: none;
    width: 100%;
    max-width: 100%;
    padding: 8px 10px;
    overflow-x: auto;
    overflow-y: hidden;
    -webkit-overflow-scrolling: touch;
    border-right: 0;
    border-bottom: 1px solid var(--art-card-border);
  }

  .cfg-main {
    width: 100%;
    max-width: 100%;
    padding: 12px 12px 20px;
  }

  .cfg-section-title {
    margin: 14px 0 10px;
  }

  .cfg-main :deep(.el-form) {
    width: 100%;
    min-width: 0;
    max-width: 100%;
  }

  /* 标签从左侧 180px 挪到输入框上方 */
  .cfg-main :deep(.el-form-item) {
    width: 100%;
    min-width: 0;
    max-width: 100%;
    flex-direction: column;
    align-items: flex-start;
    margin-bottom: 16px;
  }

  .cfg-main :deep(.el-form-item__label) {
    width: auto !important;
    max-width: 100%;
    justify-content: flex-start;
    /* 桌面端标签是右对齐（贴输入框），竖排后改成左对齐，各项标题才在同一条竖线上 */
    text-align: left;
    padding: 0 0 4px;
    line-height: 1.4;
    overflow-wrap: anywhere;
  }

  .cfg-main :deep(.el-form-item__content) {
    width: 100%;
    min-width: 0;
    max-width: 100%;
    margin-left: 0 !important;
  }

  /* 单选 / 多选文案遇到窄屏可以换行，避免一行顶出屏幕 */
  .cfg-main :deep(.el-radio),
  .cfg-main :deep(.el-checkbox) {
    align-items: flex-start;
    white-space: normal;
  }

  .cfg-main :deep(.el-radio__label),
  .cfg-main :deep(.el-checkbox__label) {
    overflow-wrap: anywhere;
    word-break: break-word;
  }

  /* 表单里写死的 200 / 260px 宽度在窄屏上撑满一行，避免右侧被裁 */
  .cfg-field :deep(.el-select),
  .cfg-field :deep(.el-input),
  .cfg-field :deep(.el-input-number) {
    width: 100% !important;
  }
}
</style>
