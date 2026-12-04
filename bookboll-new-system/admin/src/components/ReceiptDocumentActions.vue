<script setup>
import { ref } from 'vue'
import { Download, Share2 } from 'lucide-vue-next'
import { API_BASE, getAdminToken } from '../lib/api.js'
const props = defineProps({
  path: { type: String, required: true },
  filename: String,
  title: String,
  description: String,
})
const working = ref(false),
  status = ref(''),
  shareOptions = ref(false)
async function copyDetails() {
  try {
    await navigator.clipboard.writeText(props.description)
    status.value = 'Receipt details copied.'
  } catch {
    status.value = 'Select and copy the receipt details below.'
  }
}
async function documentAction(share) {
  if (working.value) return
  working.value = true
  status.value = ''
  try {
    const result = await fetch(API_BASE + props.path, {
      headers: { Authorization: 'Bearer ' + getAdminToken(), from: 'admin-web', Accept: 'application/pdf' },
    })
    if (!result.ok || !result.headers.get('Content-Type')?.includes('application/pdf'))
      throw Error('The receipt could not be downloaded. Try again.')
    const file = new File([await result.blob()], props.filename, {
      type: 'application/pdf',
    })
    if (share && navigator.canShare?.({ files: [file] })) {
      try {
        await navigator.share({ files: [file], title: props.title })
        return
      } catch (e) {
        if (e.name === 'AbortError') return
        if (e.name !== 'NotAllowedError') throw e
      }
    }
    if (share) {
      shareOptions.value = true
      return
    }
    const url = URL.createObjectURL(file),
      link = document.createElement('a')
    link.href = url
    link.download = file.name
    link.click()
    setTimeout(() => URL.revokeObjectURL(url), 30000)
    status.value = 'Receipt downloaded.'
  } catch (e) {
    status.value = e.message || 'The receipt is unavailable.'
  } finally {
    working.value = false
  }
}
</script>
<template>
  <div class="receipt-tools">
    <button type="button" :disabled="working" @click="documentAction(false)">
      <Download />Download receipt</button
    ><button type="button" :disabled="working" @click="documentAction(true)"><Share2 />Share receipt</button>
    <div v-if="shareOptions" class="receipt-share">
      <span>{{ description }}</span
      ><button type="button" @click="copyDetails">Copy receipt details</button
      ><button type="button" @click="documentAction(false)">Save PDF to share</button
      ><button type="button" @click="shareOptions = false">Close</button>
    </div>
    <small v-if="status" role="status">{{ status }}</small>
  </div>
</template>
<style scoped>
.receipt-tools {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
  margin-top: 5px;
}
.receipt-tools > button {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  min-height: 38px;
  background: #2355cb;
  border: 0;
  border-radius: 7px;
  padding: 6px 12px;
  color: white;
  line-height: 1.4;
  font-size: 12px;
  font-weight: 600;
  cursor: pointer;
  text-decoration: none;
}
.receipt-tools > button:nth-child(2) { background:#e9efff; color:#214bb4; }
.receipt-tools > button:hover { filter:brightness(.92); }
.receipt-tools > button:disabled { opacity:.65; }
.receipt-tools svg {
  width: 14px;
  height: 14px;
}
.receipt-tools small {
  flex-basis: 100%;
}
.receipt-tools :is(a, button):focus-visible {
  outline: 2px solid var(--primary);
}
.receipt-share {
  flex-basis: 100%;
  border-inline-start: 2px solid var(--primary);
  padding: 8px 12px;
  background: var(--bg);
  font-size: 12px;
}
.receipt-share span {
  display: block;
  user-select: all;
}
.receipt-share button {
  color: var(--primary);
  border: 0;
  background: transparent;
  padding: 7px 12px 3px 0;
  cursor: pointer;
}
</style>
