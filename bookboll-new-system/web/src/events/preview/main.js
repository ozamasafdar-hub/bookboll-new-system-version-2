import { createApp } from 'vue'
import Preview from './Preview.vue'

const local = import.meta.env.DEV && ['127.0.0.1', 'localhost', '[::1]'].includes(location.hostname)
if (local || location.origin === 'https://bookboll-marketplace-preview.up.railway.app') {
  createApp(Preview).mount('#app')
} else {
  location.replace('/')
}
