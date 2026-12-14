import { fileURLToPath, URL } from 'node:url'

import { defineConfig, loadEnv } from 'vite'
import vue from '@vitejs/plugin-vue'
import vueDevTools from 'vite-plugin-vue-devtools'

// https://vite.dev/config/
export default defineConfig(({ mode }) => {
  const env = loadEnv(mode, process.cwd(), '')

  return {
    plugins: [vue(), vueDevTools()],
    resolve: {
      alias: {
        '@': fileURLToPath(new URL('./src', import.meta.url)),
      },
    },
    server: {
      proxy: {
        // 开发环境把 /api 转发到后端，前端仍请求相对路径。
        // 后端迁移完成后可用 VITE_DEV_PROXY_TARGET 覆盖，无需改代码。
        '/api': {
          target: env.VITE_DEV_PROXY_TARGET || 'https://api.xinyueyishuwang.com/',
          changeOrigin: true,
        },
      },
    },
  }
})
