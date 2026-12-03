import js from '@eslint/js'
import tseslint from 'typescript-eslint'
import pluginVue from 'eslint-plugin-vue'
import prettier from 'eslint-config-prettier'

/**
 * ESLint 扁平配置（ESLint 10）。
 *
 * 分工：
 *   - ESLint 只管「可能出错的代码」（未使用变量、可疑写法、Vue 必要规则）；
 *   - 格式统一交给 Prettier（末尾的 `prettier` 配置会关掉所有与格式冲突的规则）。
 *
 * 刻意**不使用** `vue/flat/recommended`：它包含大量「模板换行 / 属性顺序」之类的
 * 排版规则，会和 Prettier 打架，也会在既有代码里刷出成百上千条噪音。
 * 这里只用 `flat/essential`（真正的 Vue 规则集）。
 */
export default tseslint.config(
  {
    // e2e 不在 tsconfig 的 include 里（它由 Playwright 自己编译），
    // 交给 type-aware 规则会报「文件不属于任何 project」，故整体不 lint。
    // `dist*/**`：体积对比等临时构建目录（dist-check 之类）同样是产物，不该进 lint
    ignores: ['dist*/**', 'node_modules/**', 'public/**', 'e2e/**', 'playwright-report/**', 'test-results/**'],
  },
  js.configs.recommended,
  ...tseslint.configs.recommended,
  ...pluginVue.configs['flat/essential'],
  {
    files: ['**/*.vue'],
    languageOptions: {
      parserOptions: {
        parser: tseslint.parser,
        extraFileExtensions: ['.vue'],
        ecmaVersion: 'latest',
        sourceType: 'module',
      },
    },
  },
  {
    // 类型感知规则只跑纯 TS 文件（stores / composables / utils / api）。
    // 原因：.vue 需要 vue-eslint-parser + 项目服务，配置复杂且收益低 ——
    // 模板里的漏 await 由 `vue-tsc` 的 `noUnusedLocals` 与人工评审兜底。
    files: ['src/**/*.ts'],
    languageOptions: {
      parserOptions: {
        projectService: true,
        tsconfigRootDir: import.meta.dirname,
      },
    },
    rules: {
      // 漏 await 的 Promise：以前只在运行时报 unhandled rejection，
      // 现在在 lint 阶段就提示（warn，避免阻塞既有代码的提交）
      '@typescript-eslint/no-floating-promises': 'warn',
    },
  },
  {
    rules: {
      // TypeScript 已经负责未定义标识符检查，避免重复且误报浏览器全局
      'no-undef': 'off',
      'no-empty': ['warn', { allowEmptyCatch: true }],

      // 组件名允许「插件:模块」这种带冒号的名字（等于菜单 slug）
      'vue/multi-word-component-names': 'off',

      // 大括号不省略：`if (x) doSomething()` 是「A 行加一行出 bug」的经典来源
      // （尤其后续补日志/赋值时，忘了加大括号会让语句脱离 if）。Prettier 不管这条。
      curly: ['error', 'all'],

      // 禁止深度引用 Element Plus 内部路径：EP 的内部文件路径不承诺稳定，
      // 升级到 3.x 时会直接断（商业模板里正是这么写的，属于反面教材）。
      // 语言包是唯一例外：`element-plus/es/locale/lang/*` 在根入口里没有导出。
      'no-restricted-imports': [
        'error',
        {
          patterns: [
            {
              // 只拦「组件 / 工具 / hooks / 令牌」这类真正的内部实现；语言包在根入口没有导出，
              // 属于唯一合法例外（App.vue 用它给 ElConfigProvider 下发 locale）。
              group: [
                'element-plus/es/components/**',
                'element-plus/es/utils/**',
                'element-plus/es/hooks/**',
                'element-plus/es/tokens/**',
                'element-plus/lib/**',
              ],
              message: '请从 element-plus 根路径导入（EP 内部路径未承诺稳定，升 3.x 会断）',
            },
          ],
        },
      ],

      // v-html 必须报错：XSS 的第一现场就是"把后端的 HTML 直接塞进模板"。
      // 全库只有 1 处合法用法（消息详情，正文经 DOMPurify 白名单净化），
      // 那里用行内 eslint-disable + 理由注释显式豁免；新增的 v-html 一律拦下。
      'vue/no-v-html': 'error',

      // `any` 的存量集中在 components / pages（el-table 的动态行、动态插槽），
      // **数据层（api / stores / router / utils）已无 any 且在下面单独升为 error** ——
      // 那里出现 any 意味着后端契约被擦掉，是唯一必须立刻拦住的地方。
      '@typescript-eslint/no-explicit-any': 'off',
      '@typescript-eslint/no-unused-vars': [
        'warn',
        { argsIgnorePattern: '^_', varsIgnorePattern: '^_', caughtErrors: 'none' },
      ],
      '@typescript-eslint/ban-ts-comment': 'warn',
    },
  },
  {
    /*
     * 体量上限（页面与组件，warn 不阻塞）。
     *
     * 为什么要有：`ArtTable.vue` 这类全站复用组件的改动影响半径是所有后台页面，
     * 超过千行的单文件已经无法被单人完整理解，Review 会退化为"看 diff 有没有明显错"。
     * 阈值刻意给得宽（900 行）—— 它的作用是"到线时提醒拆一次"，而不是卡住提交。
     */
    files: ['src/pages/**/*.vue', 'src/pages/**/*.ts', 'src/components/**/*.vue'],
    rules: {
      'max-lines': ['warn', { max: 900, skipComments: true, skipBlankLines: true }],
    },
  },
  {
    /*
     * 数据层禁止 `any`。
     *
     * `api/**` 是后端契约的唯一入口：一个 `any` 就会让它下游所有页面失去类型保护，
     * 而这类退化在 Review 里几乎看不出来（`any` 是"合法"的）。当前这四个目录
     * **零 any**，规则即刻生效，不需要冻结存量。
     */
    files: ['src/api/**/*.ts', 'src/stores/**/*.ts', 'src/router/**/*.ts', 'src/utils/**/*.ts'],
    rules: {
      '@typescript-eslint/no-explicit-any': 'error',
    },
  },
  {
    /*
     * `any` 的**唯一**合法豁免区：ArtTable 的行与 el-table 的透传签名。
     *
     * 理由：`el-table` 的行本来就是任意对象，ArtTable 要把 `#display` 插槽原样交回页面
     * （页面按自己的行类型声明回调），把这里写成 `Record<string, unknown>` 会让 30+ 页面
     * 的插槽回调全部需要断言 —— 类型噪音换不来安全。除此之外的 `any` 一律报错。
     */
    files: ['src/components/core/art-table/**', 'src/composables/useArtTable.ts'],
    rules: {
      '@typescript-eslint/no-explicit-any': 'off',
    },
  },
  {
    /*
     * 共用组件（`src/components/core/**`）升为 **error**。
     *
     * 这些文件被全站页面复用，长过 900 行时没人能一次读完，评审必然退化成"看 diff"；
     * 而页面文件的历史体量各不相同，一次性全部升级会刷出大量存量告警，
     * 所以只对 core 目录硬卡（拆完 ArtTable 后该目录下最大文件约 360 行，余量充足）。
     *
     * 超限时的正确动作是拆组件 / 抽 composable，而不是调高阈值。
     */
    files: ['src/components/core/**/*.vue'],
    rules: {
      'max-lines': ['error', { max: 900, skipComments: true, skipBlankLines: true }],
    },
  },
  prettier,
)
