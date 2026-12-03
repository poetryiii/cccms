import { ref, type Ref } from 'vue'
import { dictDataList, dictTypeList } from '@/api/dict'
import { i18n, t } from '@/locales'

export interface DictOption {
  label: string
  value: string
}

/**
 * 字典下拉的统一入口。
 *
 * 背景：后端字典（`/dict` 类型 + `/dict/data` 数据）早就有，`dict_type.type` 是**全局唯一**的
 * 业务标识（如 `user_status`），但全站只有「字典管理」一页在用，其它页面的下拉都是硬编码，
 * 导致改一个状态名要改代码重新发版。
 *
 * 两段查询是后端接口决定的：`/dict/data` 只接受 `type_id`（数字），
 * 所以先用 `?type=标识` 拿到类型 id，再取数据。两步结果都缓存：
 *  - 类型 id 几乎不变，缓存整个会话；
 *  - 数据列表带 `status`（停用的不进下拉），缓存 5 分钟，`refresh()` 可强制重取。
 *
 * 不引 `useFetch` 之类的通用缓存层：这里只有「两个接口 + 一张 Map」。
 */

interface TypeCacheEntry {
  id: number
}

const typeCache = new Map<string, TypeCacheEntry>()
const optionCache = new Map<string, { at: number; list: DictOption[] }>()
const inflight = new Map<string, Promise<DictOption[]>>()

/** 数据列表缓存时长：字典改动后最多 5 分钟生效（后端另有 10 分钟 Redis 兜底） */
const OPTION_TTL = 5 * 60 * 1000

/**
 * 字典显示名解析：**命中语言包 key 就翻译，否则原样返回**。
 *
 * 约定来源：系统内置的状态机枚举（用户状态、任务状态等）文案本来在 `src/locales` 里，
 * 一旦挪进数据库就只剩一种语言，英文界面会退化成中文。所以内置字典的 `label` 存
 * **语言包 key**（如 `cccms.user.enabled`），库里照样可被管理员改名，前端按当前语言渲染。
 * 管理员自己填的中文/英文字面量命不中 key，原样显示，不受影响。
 *
 * 在渲染/计算属性里调用才能跟着语言切换重绘（`t()` 会读响应式的 locale）。
 */
export function dictLabel(label: string): string {
  if (!label) {
    return ''
  }

  return i18n.global.te(label) ? t(label) : label
}

/** 按业务标识查类型 id；查不到返回 0（页面表现为空下拉，不抛错） */
async function resolveTypeId(code: string): Promise<number> {
  const cached = typeCache.get(code)
  if (cached) {
    return cached.id
  }

  const page = await dictTypeList({ type: code, page: 1, limit: 20 })
  const rows = (page.list ?? []) as { id: number; type?: string; status?: number }[]
  // 后端是 like 查询，必须再精确比对一次，否则 `user_stat` 会误命中 `user_status`
  const hit = rows.find((row) => row.type === code)
  if (!hit) {
    return 0
  }
  typeCache.set(code, { id: hit.id })
  return hit.id
}

/** 取一组字典选项（带缓存与并发合并），失败时返回空数组并静默 */
export async function loadDictOptions(code: string, force = false): Promise<DictOption[]> {
  if (!code) {
    return []
  }

  const cached = optionCache.get(code)
  if (!force && cached && Date.now() - cached.at < OPTION_TTL) {
    return cached.list
  }

  const running = inflight.get(code)
  if (running) {
    return running
  }

  const task = (async () => {
    try {
      const typeId = await resolveTypeId(code)
      if (!typeId) {
        return []
      }
      const rows = await dictDataList(typeId)
      const list = rows.filter((row) => row.status === 1).map((row) => ({ label: row.label, value: String(row.value) }))
      optionCache.set(code, { at: Date.now(), list })
      return list
    } catch {
      // 字典拉取失败不该阻断页面：下拉为空，用户仍可用其它条件筛选
      return []
    } finally {
      inflight.delete(code)
    }
  })()

  inflight.set(code, task)
  return task
}

/**
 * 组件内使用：`const { options, label } = useDict('user_status')`。
 *
 * 返回的 `label()` 在字典还没拉回来时回落原值，所以模板里可以无条件调用。
 */
export function useDict(code: string): {
  options: Ref<DictOption[]>
  loading: Ref<boolean>
  label: (value: unknown) => string
  refresh: () => Promise<void>
} {
  const options = ref<DictOption[]>(optionCache.get(code)?.list ?? [])
  const loading = ref(false)

  async function refresh(): Promise<void> {
    loading.value = true
    try {
      options.value = await loadDictOptions(code, true)
    } finally {
      loading.value = false
    }
  }

  function label(value: unknown): string {
    const key = value === null || value === undefined ? '' : String(value)
    const hit = options.value.find((item) => item.value === key)
    return hit ? dictLabel(hit.label) : key
  }

  if (!options.value.length) {
    void refresh()
  }

  return { options, loading, label, refresh }
}
