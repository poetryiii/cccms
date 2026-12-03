// 样式顺序有讲究：Tailwind(含 preflight) → Element Plus → 覆盖层 → 业务全局
import '@/assets/styles/index.css'
import 'element-plus/dist/index.css'
import 'element-plus/theme-chalk/dark/css-vars.css'
// 图标字体是**子集**（`npm run icons:build` 生成）：全量 remixicon.css 会连带把
// eot / ttf / woff / 3 MB 的 svg 一起塞进 dist，而实际只用到几十个字形。
// 新增图标后 predev / prebuild 会自动重新生成，`npm run icons:report` 会拦住过期的情况。
import '@/assets/styles/remixicon-subset.css'
import '@/assets/styles/element.css'
import '@/assets/styles/app.css'
import 'nprogress/nprogress.css'

import { createApp } from 'vue'
import { createPinia } from 'pinia'
import { ElLoading } from 'element-plus'

import App from './App.vue'
import router from './router'
import { reportClientError } from './api/clientError'
import { ensureLocaleMessages, getLocale, i18n } from './locales'
import { setupDirectives } from './directives'
import { useAppStore } from './stores/app'
import { useSettingStore } from './stores/setting'

const app = createApp(App)
const pinia = createPinia()

app.use(pinia)
/*
 * Element Plus 的语言包不在这里写死：App.vue 用 ElConfigProvider 按当前语言响应式下发，
 * 这样切换语言后日期选择器 / 分页等内置文案会立即跟随，无需刷新页面。
 * ⚠️ 不能在这里写 `provideGlobalConfig` / `app.use(ElementPlus, { zIndex: 3000 })`：
 * installer 会以 global=true 写入全局配置（不含 locale），之后 ElConfigProvider 因
 * 「全局配置已存在」而无法再注入 locale，ElMessageBox / ElMessage 等命令式组件
 * （挂在 body 下）会回退成英文。zIndex 改在 App.vue 的 ElConfigProvider 上传。
 *
 * 组件本身不再全量注册：模板里的 `<el-xxx>` 由 `unplugin-vue-components` 按需引入
 * （见 vite.config.ts）。这里只补「指令 / 服务式」的那个入口 —— `v-loading`（22 个文件在用）
 * 和 `$loading` 是靠 `ElLoading` 这个插件注册的，全量注册被去掉后必须显式接上。
 */
app.use(ElLoading)
app.use(i18n)
setupDirectives(app)
app.use(router)

// 先用本地/内置默认值应用主题，避免白屏闪烁
useSettingStore(pinia).init()

/**
 * 再拉后台下发的品牌与 UI 默认值（系统名称/Logo/默认主题/分页/多标签/维护公告）。
 * 最多等 2.5 秒：拿不到就用兜底值，绝不因为一个配置请求把应用卡住。
 *
 * 语言包与它并列等待、**不并入 2.5 秒竞速**：非中文的语言包是动态 chunk
 * （见 `locales/index.ts` 的 `lazyLocaleLoaders`），缺了它首屏渲染出来的就是
 * 一堆 key 路径。少等一个本地 chunk 换一次「先闪原文再变中文」不划算。
 * 竞速本身也覆盖了「后台默认语言是英文」的情况：`load()` 内部已经 await 过语言包。
 */
const appStore = useAppStore(pinia)
const ready = Promise.all([
  Promise.race([
    appStore.load(),
    new Promise<void>((resolve) => {
      window.setTimeout(resolve, 2500)
    }),
  ]),
  ensureLocaleMessages(getLocale()),
])

/*
 * 未捕获异常的兜底上报。
 *
 * 必须挂在 `app.mount` 之前：挂载过程中的渲染异常同样需要被接住，而 Vue 的
 * `errorHandler` 只覆盖组件树内的错误，事件回调 / 定时器里的 reject 要靠
 * `unhandledrejection` 补。两条路径都走 `reportClientError`（自带去重与限流）。
 */
app.config.errorHandler = (err, _instance, info) => {
  reportClientError({
    message: (err as Error)?.message ?? String(err),
    stack: (err as Error)?.stack ?? '',
    info,
  })
}

window.addEventListener('unhandledrejection', (event) => {
  const reason = event.reason as { message?: string; stack?: string } | undefined
  reportClientError({
    message: reason?.message ?? String(event.reason),
    stack: reason?.stack ?? '',
    info: 'unhandledrejection',
  })
})

void ready.finally(() => {
  app.mount('#app')

  // 移除首屏 loading（index.html 内联）
  const loader = document.getElementById('cccms-loader')
  if (loader) {
    loader.classList.add('is-hide')
    window.setTimeout(() => loader.remove(), 300)
  }
})
