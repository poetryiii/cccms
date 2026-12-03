/**
 * `ArtTable` 的对外契约：props / emits / 实例方法。
 *
 * 从 `ArtTable.vue` 原样迁出（含全部注释）**只为拆文件**：全站 30+ 页面把 `<ArtTable>`
 * 当基座用，这些字段的任何增删都等于改 30 个页面的调用代码，所以这里必须逐字保持
 * 名字、类型、默认值语义不变。默认值仍在 `ArtTable.vue` 的 `withDefaults` 里声明
 * （`defineProps` 只能在 SFC 内调用）。
 *
 * 单独成文件的另一个好处：`useArtTable` 需要同一份 props 类型，放在这里可以避免
 * 「组件里一份、composable 里又抄一份」的漂移。
 */
import type { ArtTableColumn } from '@/types/table'

export interface ArtTableProps {
  columns: ArtTableColumn[]
  data: Record<string, any>[]
  loading?: boolean
  total?: number
  rowKey?: string
  /**
   * 表格高度：
   *   - `'100%'`（默认）撑满父容器，表格**内部**滚动 —— 仅当父容器高度确定时可用
   *     （即页面根节点用 `.art-fill`，如账户授权 / 员工管理 / 站内消息）；
   *   - 数字（px）固定高度；
   *   - `'auto'` 按内容自然铺开，由**页面整体滚动** —— 页面根节点是 `.art-scroll`
   *     （或表格被放在 `el-row / el-col / el-card` 里）时必须用它，
   *     否则 el-table 的高度反馈循环会让页面无限变高（见 `useArtTable` 里 tableHeight 的说明）。
   */
  height?: number | string | 'auto'
  /**
   * 表格本体的**默认**尺寸（`large` / `default` / `small`），透传给 `el-table`。
   *
   * 它是**回退值**：用户在工具栏「密度」下拉里选过之后会覆盖它
   * （偏好优先于 prop —— 那是用户主动设的，不该被页面的默认值顶掉）。
   * 两者都没有时才走 Element Plus 的全局尺寸配置。
   *
   * 显式声明这个 prop 是必要的：未声明的属性只会 fallthrough 到根 div，
   * 传 `size` 会静默失效（内部 el-table 收不到）。
   */
  size?: 'large' | 'default' | 'small'
  /**
   * 工具栏 / 搜索区控件的**默认**尺寸（与 `size` 分开，因为两者可以各自声明默认档位）。
   *
   * 作用范围：ArtTable 自己渲染的控件，以及**页面通过 `#toolbar` / `#toolbar-right` /
   * `#search-extra` 插槽传进来的按钮** —— 后者靠 `el-config-provider` 向下传递才能覆盖到
   * （插槽内容在父组件作用域里创建，props 直接控制不到）。
   * 分页也会跟随（`small` 档位映射为分页的 `small` 属性）。
   *
   * 与 `size` 一样是**回退值**：工具栏「密度」下拉的全局偏好会覆盖它。
   */
  buttonSize?: 'large' | 'default' | 'small'
  pageSizes?: number[]
  /** 是否显示多选列 */
  selection?: boolean
  /**
   * 整行点击即切换勾选（需同时开 `selection`，默认关闭）。
   *
   * 批量删除 / 批量分配这类场景里，让人瞄准行首那个 46px 的小方框太费劲：
   * 开启后点行内任意空白处就能勾上。行内的按钮 / 链接 / 输入框 / 勾选框
   * 仍按各自的行为处理（组件按事件源排除），不会出现「点编辑顺手把行勾上」。
   *
   * 默认关闭是为了不影响已有页面：很多表格开了 `selection` 但点行是「看详情」，
   * 变成勾选会让老交互突然变味。
   */
  rowClickSelect?: boolean
  /**
   * 是否显示展开行（el-table 的 `type="expand"`），内容由页面的 `#expand` 插槽渲染。
   *
   * 典型用途：行的「归属信息」（上级名称 / 标签等）不必常驻一列，
   * 收进行内后表格留给真正要盯的指标列。结构列不进列设置、不参与显隐记忆。
   */
  expand?: boolean
  /** 是否显示分页（树表等场景关掉） */
  pagination?: boolean
  /** 树形表格：开启后按 children 展开 */
  tree?: boolean
  /**
   * 树表的**默认展开策略**（仅 `tree` 为 true 时生效）：
   *   - `true`（默认）：全部展开，等同 `el-table` 的 `default-expand-all`；
   *   - `false`：全部收起；
   *   - 函数：按行判断，返回 true 的行默认展开（如菜单页「展开到菜单层、权限按钮收起」）。
   *
   * 只在数据变化 / 表格重新挂载时重放：当次浏览里手动展开收起不受影响，
   * 重新查询或改了列设置后会回到这个默认态。
   */
  treeExpand?: boolean | ((row: any) => boolean)
  /** 列显隐持久化的标识，默认按当前路由区分 */
  storageKey?: string
  /**
   * 回收站模式：数据由父页面换成「已删除」（后端 trashed=1），
   * 操作列统一换成「还原 / 彻底删除」，页面自带的 `slot: 'action'` 列与工具栏按钮不渲染。
   */
  recycle?: boolean
  /**
   * 初始排序（配合列的 `sortable: 'custom'` 做服务端排序）。
   *
   * 只决定**表头箭头的初始状态**，数据顺序完全由接口决定 —— 前端不排序，
   * 因为分页在服务端，前端只能对当前页排序（看着像对的，翻页就露馅）。
   * 表头列变化时表格会重新挂载（见 el-table 的 `columnKey`），所以切层级后能重新生效。
   */
  defaultSort?: { prop: string; order: 'ascending' | 'descending' }
  /**
   * 底部汇总行：返回每个单元格要显示的内容（与 el-table 的 summary-method 同签名）。
   *
   * **汇总数据必须来自后端**：分页在服务端，前端只能统计当前页 —— 那是个「看着对」的错数。
   * 不传就不渲染汇总行（后端拿不到全量汇总时正好用它关掉）。
   */
  summaryMethod?: (param: { columns: any[]; data: any[] }) => string[]
  /**
   * 底部汇总行的**按列取值**（更省事的写法，与 `summaryMethod` 二选一）。
   *
   * 键是列的 `prop`，值是后端算好的汇总值（前端只负责展示，不做统计 ——
   * 分页在服务端，只统计当前页会得到「看着对」的错数）。
   *
   * 用户在「列设置」里取消勾选某列的「汇总展示」后，该列单元格留空；
   * 一列都没勾时整个汇总行不渲染。第一个单元格仍由 `sum-text` 占据。
   */
  summaryData?: Record<string, string | number>
  /** 汇总行第一个单元格的文案 */
  summaryText?: string
  /**
   * 默认隐藏的列（列多到铺不下时用它给一组「核心列」）。
   *
   * 也可以直接写在各列上（`defaultShow: false`），两者取并集；
   * 仅在用户**从未调整过**本页列显隐时生效：一旦用户勾过列设置，
   * localStorage 里的记录优先（尊重用户意图，不被页面默认值反复覆盖）。
   */
  defaultHidden?: string[]
  /**
   * 斑马纹 / 边框。
   *
   * 提成 props 只为**可配置**，默认值与原硬编码一致（true），现有页面观感不变。
   * 真正需要的是 `$attrs` 透传：页面能传 `row-class-name`、`span-method`、
   * 树表 `lazy` + `load` 等 el-table 原生能力，而不用改组件。
   */
  stripe?: boolean
  border?: boolean
  /**
   * 全局关闭行内编辑（列的 `editable` 声明保留，只是点不进编辑态）。
   *
   * 用途：只读账号、审批通过后整表锁定。页面不用为此改列定义。
   */
  editDisabled?: boolean
  /**
   * 搜索区折叠时保留几项（默认 4）。
   *
   * 原来是写死的 3：字段多的页面里，用户最常用的两个条件常常正好被折进「展开」，
   * 每次都要多点一次。放宽到 4 后仍保留折叠能力，个别页面可用它覆盖。
   */
  searchLimit?: number
  /**
   * 勾选后是否在表格上方显示「已选择 N 项」汇总条（默认关闭）。
   *
   * 只在**有勾选时**渲染，未勾选不占高度；开启后勾选期间表格可用高度会少约 32px，
   * 所以默认关闭 —— 批量删除 / 批量分配多的页面（附件、素材、日志）再打开。
   */
  selectionSummary?: boolean
}

/**
 * 对外事件契约。
 *
 * 与原 `defineEmits` 完全一致：少一个事件、多一个参数都会让页面里已有的
 * `@selection-change` / `@cell-change` 处理函数静默失效，因此逐字保留。
 */
export interface ArtTableEmits {
  refresh: []
  'page-change': [value: number]
  'size-change': [value: number]
  'sort-change': [value: { prop: string; order: string | null }]
  'selection-change': [rows: any[]]
  /** 还原：不传 row = 还原当前勾选 */
  restore: [row?: Record<string, any>]
  /** 彻底删除：不传 row = 彻底删除当前勾选 */
  'force-delete': [row?: Record<string, any>]
  /**
   * 行内编辑提交了一个新值（行数据**已经**被就地改过，页面只需决定何时落库）。
   *
   * 校验/拦截放在这里：不满意就提示并把 `row[prop]` 改回 `oldValue`，
   * 或用暴露的 `revertCellChange()` 统一回滚。
   */
  'cell-change': [payload: { row: Record<string, any>; prop: string; value: unknown; oldValue: unknown }]
}

/**
 * `emit` 在 composable 里的宽松签名。
 *
 * 事件名与载荷的强类型留在 SFC 的 `defineEmits<ArtTableEmits>()` 上 ——
 * `defineEmits` 返回的是「每个事件一个重载」的交叉类型，无法赋给 `(event: 字面量联合)`，
 * 但可以赋给参数为 `any` 的签名。页面侧的类型安全不受影响（他们看到的是 SFC 的 props/emits）。
 */
export type ArtTableEmitFn = (event: any, ...args: any[]) => void

/**
 * `el-table` 实例的可用方法（只声明组件真正会调的那几个）。
 *
 * 页面通过模板 `ref` 拿到的 `tableRef` 也是它 —— 与拆分前一致。
 */
export interface ArtTableInstance {
  sort: (prop: string, order: 'ascending' | 'descending') => void
  clearSort: () => void
  clearSelection: () => void
  toggleRowSelection: (row: Record<string, any>, selected?: boolean) => void
  toggleRowExpansion: (row: Record<string, any>, expanded?: boolean) => void
  toggleAllSelection: () => void
  doLayout: () => void
  /** 组件根节点：量宽（按内容自适应列宽）时要取表格里的 th / td */
  $el?: HTMLElement
}
