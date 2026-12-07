import { resolve } from 'node:path'
import { defineConfig, loadEnv } from 'vite'
import react from '@vitejs/plugin-react'

// https://vite.dev/config/
export default defineConfig(({ mode }) => {
  const env = loadEnv(mode, process.cwd(), '')
  return {
    plugins: [react()],
    resolve: {
      alias: {
        axios: resolve(__dirname, 'src/shims/axios.ts'),
        'react-router-dom': resolve(__dirname, 'src/router/react-router-dom.tsx'),
      },
    },
    server: {
      proxy: {
        '/api': {
          target: env.API_PROXY_TARGET || 'https://support-test.bsquareg-developers.com',
          changeOrigin: true,
        },
      },
    },
  }
})
