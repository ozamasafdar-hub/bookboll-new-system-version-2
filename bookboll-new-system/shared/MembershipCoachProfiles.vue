<script setup>
import { computed } from 'vue'
import { hasCoachDetails } from './membershipCoaches.mjs'

const props = defineProps({ profiles: { type: Array, required: true } })
const visible = computed(() => props.profiles.filter(hasCoachDetails))
</script>

<template>
  <ul v-if="visible.length" class="coach-profiles">
    <li v-for="(coach, index) in visible" :key="index" class="coach-profile">
      <img v-if="coach.photo_url" class="coach-photo" :src="coach.photo_url" :alt="coach.name ? '' : 'Coach portrait'" loading="lazy"/>
      <div v-if="coach.name || coach.message" class="coach-intro">
        <strong v-if="coach.name" class="coach-name">{{ coach.name }}</strong>
        <span v-if="coach.message" class="coach-message">{{ coach.message }}</span>
      </div>
    </li>
  </ul>
</template>

<style scoped>
.coach-profiles {display:grid;gap:0;list-style:none;margin:0;padding:0;min-width:0}
.coach-profile {display:flex;gap:14px;align-items:flex-start;min-width:0;padding:14px 0}
.coach-profile:first-child {padding-top:0}
.coach-profile:last-child {padding-bottom:0}
.coach-profile+.coach-profile {border-top:1px solid var(--border)}
.coach-photo {width:64px;height:76px;border-radius:9px;object-fit:cover;flex:none}
.coach-intro {min-width:0;align-self:center;display:grid;gap:4px;overflow-wrap:anywhere}
.coach-name {font-size:1rem;line-height:1.4;color:var(--text)}
.coach-message {font-size:.9rem;line-height:1.6;white-space:pre-line;color:var(--text-muted)}
@media(max-width:500px){.coach-photo{width:52px;height:64px}}
</style>
