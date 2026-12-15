import react from '@vitejs/plugin-react'
import { defineConfig } from 'vite'

// The UI calls /api on its own origin; Vite forwards it to the PHP API, so no CORS is needed.
const apiTarget = process.env.API_PROXY_TARGET ?? 'http://localhost:8080'

export default defineConfig({
  plugins: [react()],
  server: {
    proxy: {
      '/api': { target: apiTarget, changeOrigin: true },
    },
  },
})
