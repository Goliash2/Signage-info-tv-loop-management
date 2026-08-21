import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'

// https://vitejs.dev/config/
export default defineConfig({
  plugins: [vue()],
  base: '/tv/', // Use relative paths for assets
  server: {
    port: 5173,
    proxy: {
      '/api': {
        target: 'http://localhost:8000', // Proxy to PHP backend during dev
        changeOrigin: true
      },
      '/uploads': {
        target: 'http://localhost:8000',
        changeOrigin: true
      }
    }
  }
})
