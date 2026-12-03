<template>
  <div class="cron-editor">
    <!-- 执行周期 + 具体时间（宝塔式：选多久一次，再填几点几分） -->
    <div class="cron-row">
      <el-select v-model="cycle" class="cron-cycle">
        <el-option v-for="c in CYCLES" :key="c.value" :label="t(c.labelKey)" :value="c.value" />
      </el-select>

      <!-- 每 N 秒 -->
      <i18n-t
        v-if="cycle === 'every_n_seconds'"
        keypath="cccms.crontab.editor.intervalText"
        scope="global"
        tag="span"
        class="cron-sep"
      >
        <template #n>
          <el-input-number v-model="state.n" :min="1" :max="59" size="small" controls-position="right" />
        </template>
        <template #unit>{{ t('cccms.crontab.editor.unitSeconds') }}</template>
      </i18n-t>

      <!-- 每分钟（整分触发） -->
      <span v-else-if="cycle === 'every_minute'" class="cron-sep">
        {{ t('cccms.crontab.editor.everyMinuteRuleText') }}
      </span>

      <!-- 每 N 分钟：秒偏移对应「每 10 分钟的第 30 秒」这类老写法 -->
      <i18n-t
        v-else-if="cycle === 'every_n_minutes'"
        :keypath="minuteKeypath"
        scope="global"
        tag="span"
        class="cron-sep"
      >
        <template #n>
          <el-input-number v-model="state.n" :min="1" :max="59" size="small" controls-position="right" />
        </template>
        <template #unit>{{ t('cccms.crontab.editor.unitMinutes') }}</template>
        <template #second>
          <el-input-number v-model="state.second" :min="0" :max="59" size="small" controls-position="right" />
        </template>
      </i18n-t>

      <!-- 每小时（第几分钟；分 0 秒 0 即整点） -->
      <i18n-t
        v-else-if="cycle === 'hourly'"
        keypath="cccms.crontab.editor.hourlyText"
        scope="global"
        tag="span"
        class="cron-sep"
      >
        <template #minute>
          <el-input-number v-model="state.minute" :min="0" :max="59" size="small" controls-position="right" />
        </template>
        <template #second>
          <el-input-number v-model="state.second" :min="0" :max="59" size="small" controls-position="right" />
        </template>
      </i18n-t>

      <!-- 每 N 小时；分 / 秒偏移对应「每 N 小时的第 30 分」这类写法 -->
      <i18n-t
        v-else-if="cycle === 'every_n_hours'"
        :keypath="hourKeypath"
        scope="global"
        tag="span"
        class="cron-sep"
      >
        <template #n>
          <el-input-number v-model="state.n" :min="1" :max="23" size="small" controls-position="right" />
        </template>
        <template #unit>{{ t('cccms.crontab.editor.unitHours') }}</template>
        <template #minute>
          <el-input-number v-model="state.minute" :min="0" :max="59" size="small" controls-position="right" />
        </template>
        <template #second>
          <el-input-number v-model="state.second" :min="0" :max="59" size="small" controls-position="right" />
        </template>
      </i18n-t>

      <span v-else-if="cycle === 'every_second'" class="cron-sep">{{ t('cccms.crontab.editor.everySecondText') }}</span>

      <!-- 每周 -->
      <i18n-t
        v-else-if="cycle === 'weekly'"
        keypath="cccms.crontab.editor.weeklyText"
        scope="global"
        tag="span"
        class="cron-sep"
      >
        <template #week>
          <el-select v-model="state.week" size="small" class="cron-week">
            <el-option v-for="(w, i) in WEEK_LABELS" :key="i" :label="w" :value="i" />
          </el-select>
        </template>
        <template #hour>
          <el-input-number v-model="state.hour" :min="0" :max="23" size="small" controls-position="right" />
        </template>
        <template #minute>
          <el-input-number v-model="state.minute" :min="0" :max="59" size="small" controls-position="right" />
        </template>
        <template #second>
          <el-input-number v-model="state.second" :min="0" :max="59" size="small" controls-position="right" />
        </template>
      </i18n-t>

      <!-- 每月 -->
      <i18n-t
        v-else-if="cycle === 'monthly'"
        keypath="cccms.crontab.editor.monthlyText"
        scope="global"
        tag="span"
        class="cron-sep"
      >
        <template #day>
          <el-input-number v-model="state.day" :min="1" :max="31" size="small" controls-position="right" />
        </template>
        <template #hour>
          <el-input-number v-model="state.hour" :min="0" :max="23" size="small" controls-position="right" />
        </template>
        <template #minute>
          <el-input-number v-model="state.minute" :min="0" :max="59" size="small" controls-position="right" />
        </template>
        <template #second>
          <el-input-number v-model="state.second" :min="0" :max="59" size="small" controls-position="right" />
        </template>
      </i18n-t>

      <!-- 每天 -->
      <i18n-t
        v-else-if="cycle === 'daily'"
        keypath="cccms.crontab.editor.dailyText"
        scope="global"
        tag="span"
        class="cron-sep"
      >
        <template #hour>
          <el-input-number v-model="state.hour" :min="0" :max="23" size="small" controls-position="right" />
        </template>
        <template #minute>
          <el-input-number v-model="state.minute" :min="0" :max="59" size="small" controls-position="right" />
        </template>
        <template #second>
          <el-input-number v-model="state.second" :min="0" :max="59" size="small" controls-position="right" />
        </template>
      </i18n-t>

      <!-- 自定义 -->
      <el-input
        v-else
        v-model="expression"
        class="cron-custom"
        :placeholder="t('cccms.crontab.editor.customPlaceholder')"
      />
    </div>

    <div class="cron-result">
      <div class="cron-result-row">
        <span class="cron-result-label">{{ t('cccms.crontab.editor.labelExpression') }}</span>
        <code class="cron-expr">{{ expression }}</code>
      </div>
      <div class="cron-result-row">
        <span class="cron-result-label">{{ t('cccms.crontab.editor.labelDescription') }}</span>
        <span class="cron-desc">{{ description }}</span>
      </div>
      <div class="cron-result-row">
        <span class="cron-result-label">{{ t('cccms.crontab.editor.labelRecentRuns') }}</span>
        <span v-if="previews.length" class="cron-previews">
          <span v-for="item in previews" :key="item" class="cron-preview">{{ item }}</span>
        </span>
        <span v-else class="cron-desc">{{ t('cccms.crontab.editor.previewUnavailable') }}</span>
      </div>
    </div>
  </div>
</template>

<script setup lang="ts">
import { computed, reactive, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useCronDescription } from '@/composables/useCronDescription'
import {
  buildFromCycle,
  detectCycle,
  formatCronTime,
  nextRunTimes,
  type CronCycle,
  type CronCycleState,
} from '@/utils/cron'

const { t } = useI18n({ useScope: 'global' })
const { describe } = useCronDescription()

/**
 * Cron 表达式可视化编辑器（宝塔面板风格）。
 *
 * 不要求懂表达式：先选「执行周期」（每秒 / 每 N 秒 / 每分钟 / 每 N 分钟 /
 * 每小时 / 每 N 小时 / 每天 / 每周 / 每月），再补具体时间（几分几秒 / 几号 / 星期几）。
 * 真的需要复杂规则（如每周一三五、日与周同时限定）时，切「自定义表达式」直接写六段。
 *
 * 底部固定回显：生成的表达式 + 说明（与任务列表同源）+ 最近 3 次运行时间。
 * 编辑老任务 / 点预设时会反向识别成对应周期（能识别的才切，其余进「自定义」）。
 */

const CYCLES: Array<{ value: CronCycle; labelKey: string }> = [
  { value: 'every_second', labelKey: 'cccms.crontab.editor.cycleEverySecond' },
  { value: 'every_n_seconds', labelKey: 'cccms.crontab.editor.cycleEveryNSeconds' },
  { value: 'every_minute', labelKey: 'cccms.crontab.editor.cycleEveryMinute' },
  { value: 'every_n_minutes', labelKey: 'cccms.crontab.editor.cycleEveryNMinutes' },
  { value: 'hourly', labelKey: 'cccms.crontab.editor.cycleHourly' },
  { value: 'every_n_hours', labelKey: 'cccms.crontab.editor.cycleEveryNHours' },
  { value: 'daily', labelKey: 'cccms.crontab.editor.cycleDaily' },
  { value: 'weekly', labelKey: 'cccms.crontab.editor.cycleWeekly' },
  { value: 'monthly', labelKey: 'cccms.crontab.editor.cycleMonthly' },
  { value: 'custom', labelKey: 'cccms.crontab.editor.cycleCustom' },
]

const WEEK_LABELS = computed(() => [
  t('cccms.crontab.editor.weekSunday'),
  t('cccms.crontab.editor.weekMonday'),
  t('cccms.crontab.editor.weekTuesday'),
  t('cccms.crontab.editor.weekWednesday'),
  t('cccms.crontab.editor.weekThursday'),
  t('cccms.crontab.editor.weekFriday'),
  t('cccms.crontab.editor.weekSaturday'),
])

const expression = defineModel<string>({ required: true })

/** 周期 + 具体时间（buildFromCycle / detectCycle 的可变副本） */
const state = reactive<CronCycleState>({ cycle: 'daily', n: 10, hour: 2, minute: 0, second: 0, day: 1, week: 1 })

/**
 * 周期切换：用户主动换挡时清掉「每天 / 每周 / 每月」留下的秒（以及小时的分）偏移，
 * 否则从「每天 05:30:05」切到「每 N 分钟」会意外带上 5 秒偏移。
 *
 * 只有下拉框的 set 会走这里；编辑回显是 `detectCycle()` 直接 Object.assign，
 * 所以库里已有的偏移（如每 10 分钟的第 30 秒）不会被清掉。
 */
const cycle = computed<CronCycle>({
  get: () => state.cycle,
  set: (v) => {
    if (v !== state.cycle) {
      state.second = 0
      if (v === 'every_n_hours' || v === 'hourly') {
        state.minute = 0
      }
    }
    state.cycle = v
  },
})

/**
 * 每 N 分钟的文案：N = 1（仅 `30 * * * * *` 这类带秒偏移的写法会落到这里）时说「每分钟」，
 * N > 1 时说「每 N 分钟」。秒偏移始终展示，老任务回显后可以继续编辑。
 */
const minuteKeypath = computed(() =>
  state.n === 1 ? 'cccms.crontab.editor.everyMinuteText' : 'cccms.crontab.editor.intervalAtSecondText',
)

/** 每 N 小时的文案：N = 1 时说「每小时」，N > 1 时说「每 N 小时」 */
const hourKeypath = computed(() =>
  state.n === 1 ? 'cccms.crontab.editor.everyHourText' : 'cccms.crontab.editor.intervalAtMinuteText',
)

/* ---- 周期 + 时间 → 表达式（custom 直通，不经过 buildFromCycle） ---- */

const built = computed(() => (state.cycle === 'custom' ? expression.value : buildFromCycle(state)))

/* ---- 说明与预览 ---- */

/**
 * 说明与任务列表**完全同源**：都调 `describeCron()` + `useCronDescription()`，
 * 直接看表达式本身（而不是编辑器自己的周期状态），因此手写自定义表达式时也能给出准确说明。
 */
const description = computed(() => describe(expression.value))

const previews = computed(() => {
  try {
    return nextRunTimes(expression.value, 3).map(formatCronTime)
  } catch {
    return []
  }
})

/* ---- 双向同步 ---- */

// 周期 / 时间变了 → 非自定义模式下重新生成表达式
watch(built, (v) => {
  if (state.cycle !== 'custom') {
    expression.value = v
  }
})

// 外部值变化（编辑回显 / 点预设）→ 反向识别周期；自己刚生成的值、以及自定义编辑中都不回灌
watch(
  expression,
  (v) => {
    if (v === built.value) {
      return
    }
    Object.assign(state, detectCycle(v ?? ''))
  },
  { immediate: true },
)
</script>

<style scoped>
.cron-editor {
  width: 100%;
}

.cron-row {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  align-items: center;
}

.cron-cycle {
  width: 160px;
  flex-shrink: 0;
}

.cron-week {
  width: 96px;
}

.cron-custom {
  flex: 1;
  min-width: 240px;
}

.cron-sep {
  font-size: 13px;
  color: var(--art-sub);
  white-space: nowrap;
}

.cron-row :deep(.el-input-number) {
  width: 92px;
}

.cron-result {
  display: flex;
  flex-direction: column;
  gap: 6px;
  padding: 10px 12px;
  margin-top: 12px;
  background: var(--art-primary-light, var(--el-color-primary-light-9));
  border-radius: 6px;
}

.cron-result-row {
  display: flex;
  gap: 10px;
  align-items: baseline;
}

.cron-result-label {
  flex-shrink: 0;
  width: 56px;
  font-size: 12px;
  color: var(--art-muted);
}

.cron-expr {
  font-family: Consolas, Monaco, monospace;
  font-size: 14px;
  font-weight: 600;
  color: var(--art-main);
}

.cron-desc {
  font-size: 12px;
  color: var(--art-sub);
}

.cron-previews {
  display: flex;
  flex-wrap: wrap;
  gap: 4px 8px;
}

.cron-preview {
  font-family: Consolas, Monaco, monospace;
  font-size: 12px;
  color: var(--art-sub);
}
</style>
