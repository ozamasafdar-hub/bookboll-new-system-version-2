<script setup>
import { ref, watch } from 'vue'
import { ArrowLeft, CircleAlert, Landmark, X } from 'lucide-vue-next'
import { dialogFocus as vDialogFocus } from '../lib/dialogFocus.js'

const props=defineProps({title:String, wallet:String, sandbox:Boolean, preview:Boolean, back:String, busy:Boolean, error:String})
const emit=defineEmits(['close','back'])
const body=ref(null), titleEl=ref(null), alert=ref(null)
function close(){ if (!props.busy) emit('close') }
watch(()=>[props.title,props.error],()=>{
  if (!body.value) return
  body.value.scrollTop=0
  const target=props.error ? alert : titleEl
  target.value?.focus({preventScroll:true})
},{flush:'post'})
</script>

<template>
  <Teleport to="body">
    <div class="bank-shade" @click.self="close">
      <section class="bank-drawer" v-dialog-focus="close" role="dialog" aria-modal="true" aria-labelledby="bank-title" :aria-busy="busy">
        <header>
          <div class="bank-context"><Landmark :size="16"/><span>{{wallet}}</span><small v-if="sandbox">Wise sandbox</small><small v-else-if="preview">Preview</small></div>
          <button type="button" class="bank-close" :disabled="busy" aria-label="Close payout bank settings" @click="close"><X :size="19"/></button>
          <h2 id="bank-title" ref="titleEl" tabindex="-1">{{title}}</h2>
        </header>
        <div class="bank-body" ref="body">
          <div v-if="error" ref="alert" tabindex="-1" class="bank-error" role="alert"><CircleAlert :size="17"/><span>{{error}}</span></div>
          <slot/>
        </div>
        <footer v-if="back || $slots.actions">
          <button v-if="back" class="btn" type="button" :disabled="busy" @click="emit('back')"><ArrowLeft :size="16"/>{{back}}</button>
          <slot name="actions"/>
        </footer>
      </section>
    </div>
  </Teleport>
</template>

<style scoped>
.bank-shade{position:fixed;inset:0;z-index:1100;background:#06132866;display:flex;justify-content:flex-end}
.bank-drawer{display:flex;flex-direction:column;background:var(--surface);color:var(--text);width:min(100%,510px);height:100%;max-height:100dvh;box-shadow:0 0 36px #07173225;outline:none;font-size:14px;line-height:1.45;overflow-wrap:anywhere;--pad:clamp(16px,4vw,24px)}
.bank-drawer header{padding:18px var(--pad) 20px;border-bottom:1px solid var(--border);position:relative}
.bank-context{display:flex;gap:7px;align-items:center;flex-wrap:wrap;font-size:13px;color:var(--text-secondary);padding-inline-end:42px}
.bank-context svg{color:var(--info-ink)}
.bank-context small{color:var(--warning-ink);background:var(--warning-bg);border-radius:6px;padding:3px 7px;font-weight:600;font-size:11px}
.bank-close{position:absolute;inset-inline-end:14px;top:12px;border:0;background:transparent;color:var(--text-secondary);width:42px;height:42px;display:grid;place-items:center;cursor:pointer;border-radius:10px}
.bank-close:hover{background:var(--info-bg)}
.bank-drawer h2{margin:12px 0 0;font-size:23px;line-height:1.25;letter-spacing:-.55px;outline:none}
.bank-body{padding:var(--pad);overflow-y:auto;overscroll-behavior:contain;flex:1;display:flex;flex-direction:column;gap:16px}
.bank-body>:deep(*){flex-shrink:0;min-width:0}
.bank-drawer footer{border-top:1px solid var(--border);display:flex;gap:12px;align-items:center;padding:14px var(--pad) calc(14px + env(safe-area-inset-bottom));flex-wrap:wrap}
.bank-drawer footer:empty{display:none}
.bank-drawer footer :deep(.btn-primary){margin-inline-start:auto}
.bank-drawer :deep(.btn){min-height:44px;white-space:normal;justify-content:center;gap:6px}
.bank-drawer :deep(button:disabled){cursor:default;opacity:.6}
.bank-drawer :deep(h3){font-size:15px;margin:0}
.bank-drawer :deep(p){margin:0;color:var(--text-secondary);font-size:13px;line-height:1.55}
.bank-drawer :deep(form){display:grid;gap:16px;grid-template-columns:minmax(0,1fr)}
.bank-drawer :deep(label){font-size:13px;font-weight:600;display:grid;gap:7px;min-width:0;color:var(--text);grid-template-columns:minmax(0,1fr)}
.bank-drawer :deep(input:not([type=checkbox])),.bank-drawer :deep(select){min-width:0;box-sizing:border-box;width:100%;font:inherit;font-size:14px;font-weight:400;min-height:44px;border:1px solid var(--border);border-radius:9px;color:var(--text);background-color:var(--surface);padding:10px 12px}
.bank-drawer :deep(select){padding-inline-end:30px}
.bank-drawer :deep(.bank-check){cursor:pointer;display:flex;align-items:flex-start;gap:10px;font-weight:500;font-size:14px;line-height:1.5}
.bank-drawer :deep(input[type=checkbox]){flex:none;width:18px;height:18px;accent-color:var(--primary);margin:2px 0 0}
.bank-drawer :deep(.bank-summary){display:flex;gap:10px;align-items:center;background:var(--info-bg);padding:12px;color:var(--info-ink);font-size:13px;border-radius:10px}
.bank-drawer :deep(.bank-summary svg),.bank-error svg{flex:none}
.bank-error,.bank-drawer :deep(p[role=alert]){display:flex;align-items:center;gap:8px;border-radius:9px;padding:12px;background:var(--danger-bg,#fee2e2);color:var(--danger-ink);font-size:13px}
.bank-drawer :deep(:is(input,select,button):focus-visible){outline:2px solid var(--info-ink);outline-offset:2px}
.bank-drawer :deep(input:user-invalid){border-color:var(--danger-ink)}
@media(max-width:540px){
 .bank-drawer{width:100%}
 .bank-drawer :deep(input:not([type=checkbox])),.bank-drawer :deep(select){font-size:16px}
 .bank-drawer footer{gap:8px}
 .bank-drawer footer :deep(.btn){padding-inline:12px}
}
</style>
