import { computed, reactive, ref, type Ref } from 'vue'
import { ElMessage, type FormInstance } from 'element-plus'

export interface UseFormDialogOptions<T extends object> {
  /** 空表单：既是重置基准，也是**回填白名单**（只回填这里声明过的字段） */
  empty: () => T
  /** 判断「新建 / 编辑」的字段名，默认 id（0 / '' 视为新建） */
  idKey?: keyof T
  /** 提交：id 为空表示新增。抛错交给调用方或请求拦截器 */
  submit: (form: T, isEdit: boolean) => Promise<unknown>
  /**
   * 提交前的业务校验。
   * 返回 `false` 静默中断，返回字符串则按 warning 提示并中断（例如「选了指定用户却没选人」）。
   * 放在这里而不是页面里，是为了保证「表单校验 → 业务校验 → 提交」的顺序始终一致。
   */
  beforeSubmit?: (form: T) => boolean | string
  /**
   * 编辑时拉详情。列表行数据不全（或需要 `own / inherited` 这类只读字段）时用。
   *
   * 传入后 `openEdit(id)` 会先请求详情再回填，回填仍受白名单约束。
   */
  read?: (id: string | number) => Promise<Partial<T>>
  /**
   * 弹窗打开后（表单已回填）执行：同步树勾选、聚焦第一个输入框等。
   *
   * 放在这里而不是页面里，是因为「回填完成」这个时机只有一条正确的等待路径
   * （详情异步 + `nextTick`），各页面自己写很容易少 `await`。
   */
  afterOpen?: (isEdit: boolean) => void | Promise<void>
  /** 页面里的 el-form ref，用于提交前校验 */
  formRef?: Ref<FormInstance | undefined>
  /**
   * 提交成功后**是否保持打开**（默认关闭）。
   *
   * 返回 `true` 时不关窗、也不弹成功提示，由页面自己展示结果。
   * 典型场景：保存成功但需要用户再看一眼的提示（如角色授权体检结果）——
   * 关掉窗再弹一个提示，人就看不到"改哪一处"了。
   */
  keepOpenAfterSubmit?: (result: unknown) => boolean | Promise<boolean>
  /** 成功提示文案（由页面传入以走 i18n） */
  successMessage?: (isEdit: boolean) => string
  /** 成功后回调：通常是刷新列表 */
  onSuccess?: () => void | Promise<void>
}

/**
 * CRUD 小弹窗的表单状态机。
 *
 * 抽出来的原因：`dept` / `post` / `notice` / `user` / `role` / `tenant` / `menu` / `dict`
 * 八个页面的弹窗是同构的（40~80 行样板），差异只有「字段 / 规则 / 提交接口」；
 * 复制粘贴的直接代价是「关掉再打开还留着上次的红框」这种修复要改八遍（实际只改了两遍）。
 *
 * 两个约定：
 *  1. **回填白名单**：只赋值 `empty()` 里出现过的 key。编辑时服务端返回的 `children`、
 *     关联对象等多余字段不会被塞进表单、也不会随提交回传给后端；
 *  2. **submitForm 返回 `Promise<boolean>`**：父级必须看返回值决定是否关窗，
 *     否则「校验失败但弹窗已关」的错觉会反复出现。
 */
export function useFormDialog<T extends object>(options: UseFormDialogOptions<T>) {
  const idKey = (options.idKey ?? 'id') as keyof T
  const visible = ref(false)
  const saving = ref(false)
  const form = reactive(options.empty()) as T

  const isEdit = computed<boolean>(() => {
    const value = form[idKey]
    return value !== 0 && value !== '' && value !== null && value !== undefined
  })

  /** 只回填 empty() 声明过的字段 */
  function assign(source: Partial<T>): void {
    const target = form as Record<string, unknown>
    for (const key of Object.keys(form)) {
      if (key in source) {
        target[key] = (source as Record<string, unknown>)[key]
      }
    }
  }

  function reset(): void {
    Object.assign(form, options.empty())
  }

  /** 打开新建弹窗；preset 用于「在某节点下新增」这类预置值 */
  function openCreate(preset?: Partial<T>): void {
    reset()
    if (preset) {
      assign(preset)
    }
    visible.value = true
    void options.afterOpen?.(false)
  }

  /**
   * 打开编辑弹窗。
   *
   * 传行对象：直接回填（列驱动列表里行数据已足够）；
   * 传 id：走 `read()` 拉详情（列表行缺字段时用，异步）。
   */
  async function openEdit(record: Partial<T> | string | number): Promise<void> {
    reset()
    const byId = typeof record === 'string' || typeof record === 'number'
    if (byId && options.read) {
      // 先拿到详情再开窗：否则用户会看到弹窗先空着、字段再逐个跳出来
      assign(await options.read(record))
    } else if (!byId) {
      assign(record as Partial<T>)
    }
    visible.value = true
    await options.afterOpen?.(true)
  }

  async function submitForm(): Promise<boolean> {
    if (options.formRef?.value) {
      const valid = await options.formRef.value.validate().catch(() => false)
      if (!valid) {
        return false
      }
    }

    const check = options.beforeSubmit?.(form as T)
    if (check === false) {
      return false
    }
    if (typeof check === 'string') {
      ElMessage.warning(check)
      return false
    }

    const wasEdit = isEdit.value
    saving.value = true
    try {
      const result = await options.submit({ ...form }, wasEdit)
      const keepOpen = options.keepOpenAfterSubmit ? await options.keepOpenAfterSubmit(result) : false

      if (!keepOpen) {
        visible.value = false
        if (options.successMessage) {
          ElMessage.success(options.successMessage(wasEdit))
        }
      }
      await options.onSuccess?.()
      return true
    } finally {
      saving.value = false
    }
  }

  return { visible, saving, form, isEdit, openCreate, openEdit, reset, submitForm }
}
