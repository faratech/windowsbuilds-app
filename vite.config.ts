import { defineConfig } from 'vitest/config'
import react from '@vitejs/plugin-react'

// https://vite.dev/config/
export default defineConfig({
  plugins: [react()],
  base: '/builds/',
  server: {
    port: 3000,
    proxy: {
      // The builds API is mounted under /api/builds on the FastAPI service.
      '/api': {
        target: 'http://localhost:8000',
        changeOrigin: true,
      }
    }
  },
  build: {
    outDir: 'dist',
    sourcemap: false,
    minify: 'terser',
    // Emit dist/.vite/manifest.json so update-controller.sh can resolve the
    // hashed entry assets deterministically instead of guessing with `ls -t`.
    manifest: true,
    // deploy.sh flattens dist/assets/* into /js/WindowsBuilds/ instead of
    // /builds/assets/, while XenForo <head> already modulepreloads entry +
    // vendor chunks; disable Vite's runtime /builds/assets/ preload helper so
    // lazy ES dynamic imports resolve cleanly relative to /js/WindowsBuilds/.
    modulePreload: false,
    rollupOptions: {
      output: {
        manualChunks(id: string) {
          if (id.includes('node_modules/react-dom') || id.includes('node_modules/react/')) {
            return 'vendor'
          }
        }
      }
    }
  },
  test: {
    environment: 'jsdom',
    globals: false,
    setupFiles: ['./src/test/setup.ts'],
    include: ['src/**/*.test.{ts,tsx}'],
    restoreMocks: true,
  }
})
