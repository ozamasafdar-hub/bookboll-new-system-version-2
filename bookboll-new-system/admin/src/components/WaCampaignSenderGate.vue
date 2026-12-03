<script setup>
defineProps({ readiness: Object, canManage: Boolean })
defineEmits(['retry', 'setup'])
</script>
<template>
  <div class="sender-gate" role="status">
    <span v-if="!readiness">Checking your WhatsApp sender…</span>
    <template v-else-if="readiness.error">
      <span>{{ readiness.error }}</span>
      <button type="button" class="btn btn-secondary btn-sm" @click="$emit('retry')">Retry</button>
    </template>
    <template v-else>
      <div><strong>Connect your WhatsApp sender</strong>
        <p>{{ canManage ? 'Finish sender setup before choosing your campaign audience.' : 'Ask your WhatsApp manager to connect the sender. You can then create a campaign here.' }}</p>
      </div>
      <button v-if="canManage" type="button" class="btn btn-primary btn-sm" @click="$emit('setup')">Set up WhatsApp</button>
    </template>
  </div>
</template>
<style scoped>
.sender-gate{display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px;padding:16px;border:1px solid var(--border);border-radius:8px;background:var(--surface,#fff)}
.sender-gate p{margin:4px 0 0;color:var(--text-muted)}
</style>
