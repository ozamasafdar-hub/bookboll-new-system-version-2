import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'

export default defineConfig({
  // Shared agreement UI uses the consuming application's Vue and icon packages.
  resolve: { dedupe: ['vue', 'lucide-vue-next'] },
  plugins: [vue()],
  envDir: '.',
  server: {
    port: 5173,
    allowedHosts: ['.trycloudflare.com', '.ngrok-free.app', '.ngrok.io', '.ngrok.app'],
  },
})
