import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'

export default defineConfig({
  // Shared agreement UI uses the consuming application's Vue and icon packages.
  resolve: { dedupe: ['vue', 'lucide-vue-next'] },
  plugins: [vue(), {
    name: 'preload-admin-shell',
    transformIndexHtml: {
      order: 'post',
      handler(_html, context) {
        if (!context.bundle) return []
        const contains = (chunk, suffix) => chunk.type === 'chunk' && Object.keys(chunk.modules).some(id => id.replaceAll('\\', '/').endsWith(suffix))
        const shell = Object.values(context.bundle).find(chunk => contains(chunk, '/src/main.js'))
        if (!shell) return []
        // Download the shell immediately alongside the small session bootstrap;
        // preload does not evaluate it or bypass the authentication guard.
        const tags = [{ tag: 'link', attrs: { rel: 'modulepreload', crossorigin: '', href: '/' + shell.fileName }, injectTo: 'head' }]
        for (const file of shell.viteMetadata?.importedCss || []) tags.push({ tag: 'link', attrs: { rel: 'stylesheet', href: '/' + file }, injectTo: 'head' })
        const payments = Object.values(context.bundle).find(chunk => contains(chunk, '/pages/Payments.vue'))
        if (payments) {
          const files = new Set()
          const styles = new Set()
          const collect = chunk => {
            if (!chunk || files.has(chunk.fileName)) return
            files.add(chunk.fileName)
            for (const file of chunk.viteMetadata?.importedCss || []) styles.add(file)
            for (const dependency of chunk.imports) collect(context.bundle[dependency])
          }
          collect(payments)
          tags.unshift({ tag: 'script', injectTo: 'head', children: `if(location.pathname==='/payments'||location.pathname==='/bookboll-fees'){for(const [rel,files] of [['modulepreload',${JSON.stringify([...files])}],['preload',${JSON.stringify([...styles])}]]){for(const file of files){const link=document.createElement('link');link.rel=rel;if(rel==='preload')link.as='style';link.crossOrigin='';link.href='/'+file;document.head.append(link)}}}` })
        }
        return tags
      },
    },
  }],
  envDir: '.',
  server: {
    port: 5174,
    allowedHosts: ['.trycloudflare.com', '.ngrok-free.app', '.ngrok.io', '.ngrok.app'],
  },
})
