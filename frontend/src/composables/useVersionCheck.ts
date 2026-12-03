import { onBeforeUnmount, onMounted } from 'vue'
import { useI18n } from 'vue-i18n'
import { ElNotification } from 'element-plus'

/** 轮询间隔：5 分钟。后台是常驻系统，太久发现不了发版，太勤又白费请求。 */
const CHECK_INTERVAL = 5 * 60 * 1000

/**
 * 前端发版检测。
 *
 * 背景：后台用户一开一整天、不刷新是常态。发版后旧页面的 `import()` 会 404
 * （chunk 文件名带 hash，旧的已被覆盖），用户只看到「点了没反应」。
 * 这里定时比对 dist/version.json，不一致就提示刷新；chunk 404 的兜底在 router.onError。
 *
 * 三个克制的地方：
 *   - 只在 `PROD` 生效：dev 下每次热更新 chunk 名都在变，轮询纯属噪音；
 *   - 页面不可见时跳过：既省请求，也避免用户切回标签页时被一堆提示淹没；
 *   - 只提示一次（`notified`）：部署中短暂出现新旧文件并存时不会反复弹。
 */
export function useVersionCheck(): void {
  if (!import.meta.env.PROD) {
    return
  }

  const { t } = useI18n({ useScope: 'global' })
  let timer: ReturnType<typeof setInterval> | undefined
  let notified = false

  function notify(): void {
    notified = true
    ElNotification({
      title: t('core.update.title'),
      message: t('core.update.desc'),
      type: 'info',
      duration: 0,
      position: 'bottom-right',
      onClick: () => window.location.reload(),
    })
  }

  async function check(): Promise<void> {
    if (notified || document.visibilityState !== 'visible') {
      return
    }
    try {
      // 用 document.baseURI（已去掉 hash）拼路径：应用可能部署在子目录，
      // 直接写 '/version.json' 会在子目录部署时 404。
      const url = new URL('version.json', document.baseURI).href
      const response = await fetch(url, { cache: 'no-store' })
      if (!response.ok) {
        return
      }
      const data = (await response.json()) as { buildId?: string }
      if (data.buildId && data.buildId !== __BUILD_ID__) {
        notify()
      }
    } catch {
      // 部署间隙、网络抖动、文件不存在：一律静默，不值得打扰用户
    }
  }

  function onVisibilityChange(): void {
    if (document.visibilityState === 'visible') {
      void check()
    }
  }

  onMounted(() => {
    timer = setInterval(check, CHECK_INTERVAL)
    document.addEventListener('visibilitychange', onVisibilityChange)
  })

  onBeforeUnmount(() => {
    clearInterval(timer)
    document.removeEventListener('visibilitychange', onVisibilityChange)
  })
}
