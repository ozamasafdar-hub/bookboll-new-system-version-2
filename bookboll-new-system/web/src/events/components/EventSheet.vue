<script setup>
import { onMounted, onBeforeUnmount, ref, useId } from 'vue'
import { X } from 'lucide-vue-next'
defineProps({ title: String, closeLabel: String })
const emit = defineEmits(['close'])
const heading = useId()
const dialog = ref(null)
onMounted(() => dialog.value.showModal())
onBeforeUnmount(() => dialog.value.close())
</script>

<template>
  <dialog ref="dialog" :aria-labelledby="heading" @cancel.prevent="emit('close')" @click.self="emit('close')">
    <div class="sheet">
      <header>
        <h2 :id="heading">{{ title }}</h2>
        <button type="button" :aria-label="closeLabel" class="ev-icon" @click="emit('close')"><X aria-hidden="true" :size="20" /></button>
      </header>
      <div class="sheet-body"><slot /></div>
    </div>
  </dialog>
</template>

<style scoped>
dialog {
  background: transparent; color: inherit; max-height: 100dvh; padding: 0; border: 0;
  width: min(460px, 100%); max-width: none; border-radius: 22px; margin: auto;
}
dialog::backdrop { background: rgb(4 15 33 / 55%); backdrop-filter: blur(3px); }
.sheet { background: var(--ev-paper); }
header { position: sticky; top: 0; display: flex; justify-content: space-between; align-items: center; background: inherit; border-bottom: 1px solid var(--ev-border); padding: 13px 18px 13px 24px; z-index: 1; }
.sheet-body { padding: 24px; display: grid; gap: 18px; }
@media(max-width: 540px) {
  dialog { margin: auto auto 0; border-radius: 22px 22px 0 0; }
  .sheet-body { padding: 20px 18px calc(20px + env(safe-area-inset-bottom)); }
}
</style>
