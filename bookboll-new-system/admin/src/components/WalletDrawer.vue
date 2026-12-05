<script setup>
import { X } from 'lucide-vue-next'
import { dialogFocus as vDialogFocus } from '../lib/dialogFocus.js'
defineProps({title:String,subtitle:String})
const emit=defineEmits(['close'])
const close=()=>emit('close')
</script>
<template><Teleport to="body"><div class="wallet-backdrop" @click.self="close"><section class="wallet-drawer" v-dialog-focus="close" role="dialog" aria-modal="true" :aria-label="title"><header><slot name="header"><div><span>{{subtitle}}</span><h2>{{title}}</h2></div><button aria-label="Close transaction details" @click="close"><X :size="21"/></button></slot></header><div class="wallet-drawer-body"><slot/></div></section></div></Teleport></template>
<style scoped>
.wallet-backdrop{position:fixed;inset:0;z-index:980;background:#0b182952;display:flex;justify-content:flex-end}.wallet-drawer{display:flex;flex-direction:column;width:min(560px,100vw);height:100dvh;background:var(--surface);color:var(--text);box-shadow:-12px 0 50px #0002;outline:none}.wallet-drawer>header{display:flex;align-items:center;justify-content:space-between;padding:24px 28px;border-bottom:1px solid var(--border);gap:20px}.wallet-drawer header span{font-size:12px;color:var(--text-muted)}.wallet-drawer h2{font-size:21px;line-height:1.4;margin:5px 0 0;letter-spacing:-.4px}.wallet-drawer button{border:0;border-radius:6px;padding:6px;background:transparent;color:var(--text-muted);cursor:pointer}.wallet-drawer-body{padding:26px 28px;overflow:auto;overscroll-behavior:contain;display:flex;flex-direction:column;gap:26px}
@media(max-width:700px){.wallet-drawer>header{padding:20px}.wallet-drawer-body{padding:22px 20px}}

.wallet-drawer-body :deep(dl){display:grid;grid-template-columns:1fr 1.3fr;gap:13px 20px;font-size:12px;line-height:1.6;margin:0}.wallet-drawer-body :deep(dt){color:var(--text-muted)}.wallet-drawer-body :deep(dd){margin:0;text-align:right;overflow-wrap:anywhere}.wallet-drawer-body :deep(h3){font-size:14px;margin:0 0 16px}
</style>
