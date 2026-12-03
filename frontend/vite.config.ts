import { fileURLToPath, URL } from 'node:url'
import { existsSync, readdirSync, readFileSync, statSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'
import { brotliCompressSync, gzipSync } from 'node:zlib'
import { createLogger, defineConfig, loadEnv, type LogErrorOptions, type Logger, type Plugin } from 'vite'
import vue from '@vitejs/plugin-vue'
import tailwindcss from '@tailwindcss/vite'
import Components from 'unplugin-vue-components/vite'
import { ElementPlusResolver } from 'unplugin-vue-components/resolvers'

/**
 * 前端实例号 → 三个后端端口的规则，必须与 `server/config/ports.php` 保持一致：
 *
 *   HTTP = 8787 + 10 × (实例号 - 1)，SSE = HTTP + 1，WS = HTTP + 2
 *
 * ## 只认前端自己的配置，不读 `../server/.env`
 *
 * 前端经常在**另一台机器**上单独构建，再把 `dist` 拷进 `server/public/<子目录>`
 * （目录名还可能改），所以 `../server/.env` 这个相对路径并不总是成立。
 * 让构建依赖一个「可能不存在、还可能对应另一个实例」的后端文件，是把两个部署单元绑死。
 *
 * 取值优先级：`.env.*` 的 `VITE_INSTANCE` → 命令行环境变量 `VITE_INSTANCE` → 1。
 *
 * ## 它只影响开发环境
 *
 * - `npm run dev` 的 `/api`、`/sse`、`/storage` 代理目标与 dev server 端口（5173 起按实例偏移）；
 * - `useRealtime` 在 http 页面留空 `VITE_SSE_URL` 时的「直连兜底」端口。
 *
 * **生产构建不需要它**：`VITE_SSE_URL=/sse/stream` 走同域反代，端口由 Nginx 决定，
 * 产物与实例号无关（也就可以同一份 dist 拷给任意子目录）。
 */
function resolveInstance(env: Record<string, string>): number {
  for (const raw of [env.VITE_INSTANCE, process.env.VITE_INSTANCE]) {
    const value = Number(raw ?? '')
    if (Number.isInteger(value) && value > 0) {
      return value
    }
  }

  return 1
}

const FRONTEND_ROOT = fileURLToPath(new URL('.', import.meta.url))
// config 在命令行执行时 NODE_ENV 已由 Vite 设好（dev = development，build = production）
const ENV_MODE = process.env.NODE_ENV === 'production' ? 'production' : 'development'
const ENV = loadEnv(ENV_MODE, FRONTEND_ROOT, '')

/** 本实例号：只来自前端的 `VITE_INSTANCE`，未配置时按 1 */
const INSTANCE = resolveInstance(ENV)

/** 本实例的 HTTP 端口：8787 / 8797 / 8807 … */
const HTTP_PORT = 8787 + 10 * (INSTANCE - 1)

/** 本实例的 SSE 端口：HTTP + 1 */
const SSE_PORT = HTTP_PORT + 1

/**
 * 打包体积预算（gzip）。
 *
 * 为什么需要：`chunkSizeWarningLimit` 只是**告警**，而且告警阈值被调高过一次，
 * 于是「体积涨了」这件事在 CI 里彻底不可见。这里改成硬上限：
 * 超出即构建失败，涨体积必须显式修改预算（等于在 PR 里讨论一次）。
 *
 * 预算按「全部 JS 的 gzip 总和」算，而不是单个 chunk：分包策略调整不该触发失败，
 * 用户真正下载的总量才是成本。可用 `BUNDLE_BUDGET_KB` 临时覆盖（本地分析用）。
 */
function bundleBudget(): Plugin {
  /*
   * 预算调整必须写明理由：这是硬失败，涨体积要在评审里被看见。
   */
  const budgetKb = Number(process.env.BUNDLE_BUDGET_KB ?? 1160)

  return {
    name: 'cccms:bundle-budget',
    apply: 'build',
    closeBundle() {
      const dir = fileURLToPath(new URL('./dist/assets', import.meta.url))
      /*
       * 产物不存在就直接跳过。
       *
       * `closeBundle` 在**构建失败时也会被调用**，此时 `dist` 还没写出来 ——
       * 不加这个判断，`readdirSync` 会抛 ENOENT，把真正的报错（例如某个模块解析失败）
       * 盖成「找不到 dist/assets」，让人以为是体积预算的锅。
       */
      if (!existsSync(dir)) {
        return
      }
      let total = 0
      const rows: string[] = []

      for (const name of readdirSync(dir)) {
        if (!name.endsWith('.js')) continue
        const gz = gzipSync(readFileSync(join(dir, name))).length
        total += gz
        rows.push(`    ${(gz / 1024).toFixed(1).padStart(7)} KB  ${name}`)
      }

      const totalKb = total / 1024
      console.log(`\n[体积预算] JS gzip 合计 ${totalKb.toFixed(1)} KB / 上限 ${budgetKb} KB\n${rows.join('\n')}`)

      if (totalKb > budgetKb) {
        throw new Error(
          `JS 体积 ${totalKb.toFixed(1)} KB 超过预算 ${budgetKb} KB。` +
            '请先确认增量是否必要（大依赖按需引入 / 路由懒加载），确需放宽时显式调高 vite.config.ts 里的预算。',
        )
      }
    },
  }
}

/**
 * 发版标识。
 *
 * 为什么要：后台是常驻系统，用户一开一整天、不刷新是常态。前人发版后，
 *   1) 旧页面动态 `import()` 新 chunk 会 404（文件名带 hash，旧文件已被覆盖）；
 *   2) 用户不知道自己用的是旧版本，旧前端配新接口时字段对不上极难排查。
 *
 * 做法：构建期把 buildId 编进产物（`__BUILD_ID__`），同时产出一份 `dist/version.json`；
 * 运行时轮询这个文件比对，不一致就提示刷新（见 composables/useVersionCheck.ts）。
 * 刻意不引 version-rocket：它自带弹窗 DOM 与样式，与本项目主题令牌 / i18n 体系冲突。
 */
function buildVersionFile(): Plugin {
  const buildId = Date.now().toString(36)
  return {
    name: 'cccms:build-version',
    apply: 'build',
    config: () => ({ define: { __BUILD_ID__: JSON.stringify(buildId) } }),
    closeBundle() {
      const dist = fileURLToPath(new URL('./dist', import.meta.url))
      writeFileSync(join(dist, 'version.json'), JSON.stringify({ buildId, time: new Date().toISOString() }, null, 2))
    },
  }
}

/**
 * 预压缩（gzip + brotli）。
 *
 * 为什么要：根目录 README「Nginx 部署」里的 gzip / brotli 命中数是 0 —— 线上要么靠面板现压
 * （每次请求都要吃一次 CPU），要么根本没压（传输量翻数倍）。
 * 构建期压好，Nginx 用 `gzip_static on` 直接发文件，双赢。
 *
 * 为什么不用 `vite-plugin-compression`：它只是 `zlib` 的薄封装，为 20 行逻辑新增一个
 * devDependency 不划算；而且这里的压缩发生在 `closeBundle`，能确保压缩的是最终产物。
 *
 * 只压「文本类」且 > 1KB 的文件：字体/图片本身已压缩，重复压缩只会变大约 100 字节。
 */
function preCompress(): Plugin {
  const targets = ['.js', '.css', '.html', '.svg', '.json']
  const threshold = 1024

  return {
    name: 'cccms:pre-compress',
    apply: 'build',
    closeBundle() {
      const dist = fileURLToPath(new URL('./dist', import.meta.url))
      let count = 0

      const walk = (dir: string): void => {
        for (const name of readdirSync(dir)) {
          const full = join(dir, name)
          if (statSync(full).isDirectory()) {
            walk(full)
            continue
          }
          if (!targets.some((ext) => name.endsWith(ext))) continue
          const raw = readFileSync(full)
          if (raw.length < threshold) continue
          writeFileSync(`${full}.gz`, gzipSync(raw, { level: 9 }))
          writeFileSync(`${full}.br`, brotliCompressSync(raw))
          count++
        }
      }

      walk(dist)
      console.log(`\n[预压缩] 已产出 ${count} 组 .gz / .br（Nginx 需开启 gzip_static / brotli_static）`)
    },
  }
}

/**
 * dev 日志过滤器：吞掉「SSE 长连接被后端重启掐断」这一条红色报错。
 *
 * 现象：控制台周期性刷 `http proxy error: /stream?token=...` + `read ECONNRESET` 堆栈。
 *
 * 原因：`/sse` 是代理到推送进程（8788 起）的长连接。后端一重启 —— Windows 下
 * `windows.php` 的文件监控直接 `taskkill /F /T` 整棵进程树（见 `server/windows.php:129`），
 * 线上则是 `restart` —— 所有已建立的连接都被 RST，http-proxy 就抛一次 ECONNRESET。
 * 前端本来就带退避重连（`composables/useRealtime.ts`），这条日志对排查没有价值，
 * 但它带完整堆栈、频率还高（重连一次刷一次），会把真正的报错淹掉。
 *
 * 只吞「ECONNRESET + `/stream?token=`」这一个组合：
 *   - ECONNREFUSED（推送进程根本没起来）照常报，那才是要立刻看见的问题；
 *   - `/api`、`/storage` 的错误一概不动，堆栈原样打。
 *
 * 代价：`customLogger` 会接管日志门限，`--logLevel` 对 dev 不再生效（这里与默认的 info 一致）。
 */
function devLogger(): Logger {
  const logger = createLogger()
  // 用 Object.create 而不是对象展开：`hasWarned` 必须沿用 createLogger 内部那一份状态，
  // 否则 dev 退出码里「是否出过错」的判断会永远读到 false。
  const custom = Object.create(logger) as Logger

  custom.error = (msg: string, options?: LogErrorOptions): void => {
    const code = (options?.error as (Error & { code?: string }) | null | undefined)?.code
    if (code === 'ECONNRESET' && msg.includes('/stream?token=')) {
      return
    }
    logger.error(msg, options)
  }

  return custom
}

export default defineConfig({
  base: '',
  // 见 devLogger()：只过滤 SSE 被重启掐断这一种 proxy 报错
  customLogger: devLogger(),
  plugins: [
    vue(),
    /*
     * Element Plus 组件按需引入。
     *
     * 之前是 `main.ts` 里 `app.use(ElementPlus)`：模板里的 `<el-xxx>` 全靠全量注册，
     * 代价是整包进产物（改动前 element-plus chunk 294.0 KB gzip）。
     * 这里让模板里**真正出现过的**组件各自 `import { ElXxx } from 'element-plus'`，
     * 没用到的不再进包；模板写法一个字都不用改，新增组件也不会漏注册。
     *
     * `importStyle: false` 是这套改法能落地的前提：
     *   - 本项目 39 个 `--el-*` 变量 + 32 处 `.el-*` 覆盖写在 `assets/styles/element.css`，
     *     它依赖 `element-plus/dist/index.css` **先于**自己加载；
     *   - 按组件注入 CSS 会把顺序打散到各个 chunk 里，覆盖层级就不可控了。
     * 所以样式继续走 `main.ts` 的一条全量 `import 'element-plus/dist/index.css'`（顺序不变），
     * 本次只把 **JS** 变成按需。CSS 那一步（约 44 KB gzip）留作后续独立改造。
     *
     * 刻意关掉 `dts`：生成的 `components.d.ts` 会把模板里的 `<el-xxx>` 从「未类型化」
     * 变成「强类型」，于是 `vue-tsc --noEmit` 立刻翻出全仓几十处历史类型不匹配
     *（`DefaultRow` vs 业务行类型、`Arrayable<number>` vs `number` 等）。那些都是独立的
     * 存量问题，不该混在「按需引入」这次改动里；关掉后类型检查的行为与改动前完全一致。
     */
    Components({
      resolvers: [ElementPlusResolver({ importStyle: false })],
      dts: false,
    }),
    tailwindcss(),
    bundleBudget(),
    buildVersionFile(),
    preCompress(),
  ],
  /*
   * 实例号注入到客户端：`useRealtime` 的「直连兜底」端口要靠它推导，
   * 否则 http 页面留空 VITE_SSE_URL 时会连到实例 1 的推送进程。
   * 值在构建期被替换成字面量，运行期不读取任何环境变量。
   */
  define: {
    __CCCMS_INSTANCE__: JSON.stringify(INSTANCE),
  },
  resolve: {
    alias: {
      '@': fileURLToPath(new URL('./src', import.meta.url)),
    },
  },
  /*
   * 开发体验：预打包 + 预热首屏文件。
   *
   * `optimizeDeps.include` 只列「首屏就会用到、体积大、依赖关系深」的包：
   * 明面上的收益是首次启动后不再出现「点菜单 → 页面空白 → 浏览器自动 reload」的现象。
   * `warmup` 只列布局与最常进的 2~3 个页面 —— 它是全量预转换，列太多反而拖慢启动。
   */
  optimizeDeps: {
    include: ['element-plus', 'echarts/core', '@vueuse/core', 'vue-i18n', 'axios', 'nprogress'],
  },
  server: {
    // dev server 端口也按实例偏移：同机跑两份 dev 时不会互相抢 5173
    port: 5173 + (INSTANCE - 1),
    warmup: {
      clientFiles: [
        './index.html',
        './src/main.ts',
        './src/layouts/BasicLayout.vue',
        './src/layouts/components/*.vue',
        './src/pages/cccms/dashboard/index.vue',
        './src/pages/cccms/login/index.vue',
      ],
    },
    proxy: {
      // 前端统一以 /api 前缀调用，转发到 Webman（去掉 /api）
      '/api': {
        target: `http://127.0.0.1:${HTTP_PORT}`,
        changeOrigin: true,
        // 追加 X-Forwarded-For：否则后端只能看到 Vite 的 127.0.0.1，
        // 操作日志里的 IP 永远是 127.0.0.1（后端按「可信代理 + 取最右非可信 IP」解析，
        // 还需要把 127.0.0.1/::1 配进「配置管理 → 安全 → 可信代理」）
        xfwd: true,
        rewrite: (path) => path.replace(/^\/api/, ''),
      },
      // 实时推送（SSE）：8788 是独立的推送进程，默认由前端直连，属于跨域请求 ——
      // 必须先在 server/.env 配 CORS_ORIGIN 才放行，且 dev server 换端口（5173 被占用
      // 会自动用 5174）就要跟着改白名单，否则浏览器只报 net::ERR_FAILED 200 (OK)。
      // 这里代理成同源，端口漂移与 CORS 配置都不再相关（见 .env.development 的 VITE_SSE_URL）。
      // SSE 是长连接：http-proxy 默认按流透传，不要加 buffer / timeout 相关选项。
      '/sse': {
        target: `http://127.0.0.1:${SSE_PORT}`,
        changeOrigin: true,
        rewrite: (path) => path.replace(/^\/sse/, ''),
      },
      // 附件（本地存储）也代理到后端：缩略图 <img src="/storage/..."> 与「查看」新窗口
      // 都从 5173 发请求，若不代理，Vite 会把 /storage 当 SPA 路由回退到 index.html，
      // 于是「查看」跳到 #/dashboard。生产由 Nginx 托管/反代（见 02-安装部署 §5）。
      '/storage': {
        target: `http://127.0.0.1:${HTTP_PORT}`,
        changeOrigin: true,
      },
    },
  },
  build: {
    /*
     * 与 package.json 的 browserslist 保持一致（Safari 16.4 是 Tailwind CSS 4 的下限：
     * 它依赖 @property 与 color-mix()，更低版本会直接掉样式，且不会报错）。
     * 显式写 target 而不是依赖 Vite 默认值：默认值会随 Vite 版本变，构建产物却不该悄悄变。
     */
    target: ['chrome100', 'edge100', 'firefox100', 'safari16.4'],
    chunkSizeWarningLimit: 2000,
    rollupOptions: {
      output: {
        /*
         * 用函数式分包：echarts 是按需引入（echarts/core），写死模块名会匹配不到。
         *
         * ⚠️ 这里**刻意没有** `element-plus` 桶，这是踩过的坑：
         * 只要把 EP 的模块手动塞进同一个 chunk，Rollup 会把这个 chunk 当成「整体保留」，
         * `element-plus/es/index.mjs` 里 `export default makeInstaller([…全部组件])` 的副作用
         * 就摇不掉了 —— 实测同一个入口，带 `element-plus` 桶是 972.8 KB（ElAffix 等未使用组件全在），
         * 去掉后是 286.5 KB（只剩真正用到的 ElButton / ElTable / ElMessage）。
         * 也就是说「按需引入」能不能生效，取决于这里有没有给它单独分桶。
         * 副作用是 EP 组件会按 Rollup 默认算法落到各自的使用方 / 共享 chunk 里，chunk 数会略增。
         */
        manualChunks(id) {
          if (!id.includes('node_modules')) {
            return undefined
          }
          if (id.includes('echarts') || id.includes('zrender')) {
            return 'echarts'
          }
          if (id.includes('vue-router') || id.includes('pinia') || /node_modules[\\/]@?vue[\\/]/.test(id)) {
            return 'vue'
          }
          return undefined
        },
      },
    },
  },
})
