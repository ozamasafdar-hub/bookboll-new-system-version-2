<script setup>
import { CheckCircle2, Clock3, CircleX, Undo2, LockKeyhole, Globe2, TriangleAlert, TicketCheck, Users } from 'lucide-vue-next'
defineProps({ kind: { type: String, required: true } })
const icons = {
  confirmed: CheckCircle2, paid: CheckCircle2, pending: Clock3, private: LockKeyhole, public: Globe2,
  cancelled: CircleX, refunded: Undo2, warning: TriangleAlert, admission: TicketCheck, full: Users,
}
</script>

<template>
  <span class="event-tag" :class="'is-' + kind">
    <component :is="icons[kind]" aria-hidden="true" :size="15" />
    <slot />
  </span>
</template>

<style scoped>
.event-tag {
  display: inline-flex; gap: 6px; align-items: center; width: fit-content; max-width: 100%;
  padding: 5px 10px; border-radius: 30px; font-size: .8125rem; font-weight: 600; line-height: 1.35;
  color: var(--tag-color); background: color-mix(in srgb, var(--tag-color) 10%, var(--ev-paper));
  --tag-color: var(--ev-secondary);
}
.is-paid, .is-confirmed { --tag-color: var(--ev-green); }
.is-public, .is-admission { --tag-color: var(--ev-blue); }
.is-pending, .is-warning, .is-full { --tag-color: var(--ev-amber); }
.is-cancelled { --tag-color: var(--ev-red); }
.is-private, .is-refunded { --tag-color: var(--ev-purple); }
</style>
