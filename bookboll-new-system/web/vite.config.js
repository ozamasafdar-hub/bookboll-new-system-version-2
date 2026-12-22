import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'
import { resolve } from 'node:path'

// Build the isolated, synthetic review page only in the Railway preview workspace.
// The normal storefront entry, routing, tracking and authentication stay untouched.
const buildEventPreview = process.env.VITE_BOOKBOLL_WORKSPACE === 'true'
  && process.env.VITE_TRACKING_ENV === 'test'
  && process.env.VITE_EVENTS_PREVIEW !== 'false'

export default defineConfig({
  // Shared agreement UI uses the consuming application's Vue and icon packages.
  resolve: { dedupe: ['vue', 'lucide-vue-next'] },
  plugins: [vue()],
  build: buildEventPreview ? {
    rollupOptions: {
      input: {
        marketplace: resolve('index.html'),
        events: resolve('events-preview/index.html'),
      },
    },
  } : {},
  envDir: '.',
  server: {
    port: 5173,
    allowedHosts: ['.trycloudflare.com', '.ngrok-free.app', '.ngrok.io', '.ngrok.app'],
  },
})
