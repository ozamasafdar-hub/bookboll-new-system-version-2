<script setup>
import { appLang } from '../../lib/autoTranslate.js'
import { computed, inject, ref, watch, nextTick, onMounted } from 'vue'
import { useRoute } from 'vue-router'
import { customer, isCustomer } from '../../lib/customerSession.js'
import { isWhiteLabel, brandShows } from '../../lib/brand.js'
import { Smartphone } from 'lucide-vue-next'
import '../personalPages.css'
defineProps({ title: String, description: String, navigation: { type: Boolean, default: true } })
const route = useRoute()
const download = inject('customerAppDownload', null)
const navigationBar = ref(null)
async function revealCurrentPage() {
  await nextTick()
  const bar = navigationBar.value
  const selected = bar?.querySelector('.selected')
  if (!selected) return
  const outer = bar.getBoundingClientRect(), item = selected.getBoundingClientRect()
  bar.scrollBy({ left: item.left < outer.left ? item.left - outer.left : item.right > outer.right ? item.right - outer.right : 0 })
}
onMounted(revealCurrentPage)
watch(() => route.path, revealCurrentPage)
watch(navigationBar, revealCurrentPage)
const current = computed(() => {
  const path = route.path.replace(/^\/ar(?=\/)/, '')
  return path === '/my-credit-wallet' ? '/my-wallet' : path
})
const navLabel = (en,ar) => appLang.value === 'ar' ? ar : en
const links = computed(() => [
  { to: '/my-bookings', label: appLang.value === 'ar' ? (isWhiteLabel.value ? 'حجوزاتي' : 'حجوزاتي وفعالياتي') : (isWhiteLabel.value ? 'Bookings' : 'Bookings & events') },
  { to: '/my-memberships', label: navLabel('Memberships','العضويات') },
  ...(!isWhiteLabel.value ? [{ to: '/my-wallet', label: navLabel('Wallet','المحفظة') }] : []),
  ...(!isWhiteLabel.value ? [{ to: '/my-communities', label: navLabel('Communities','المجتمعات') }, { to: `/u/${customer.value?.id}`, label: navLabel('My profile','ملفي الشخصي') }] : []),
  ...(!isWhiteLabel.value ? [{ to:'/my-documents', label: navLabel('Documents','المستندات') }] : []),
  { to: '/account', label: navLabel('Account settings','إعدادات الحساب') },
])
</script>
<template>
  <div class="personal-page">
    <header v-if="title" class="personal-header">
      <div><h1>{{ title }}</h1><p v-if="description">{{ description }}</p></div>
      <div class="personal-actions"><button v-if="download?.available.value" type="button" class="personal-button" @click="download.open()"><Smartphone :size="17" />Get the app</button><slot name="actions" /></div>
    </header>
    <nav v-if="navigation && isCustomer" ref="navigationBar" class="personal-nav" data-no-translate :aria-label="navLabel('My account pages','صفحات حسابي')">
      <router-link v-for="link in links" :key="link.to" :to="appLang === 'ar' ? '/ar' + link.to : link.to" :class="{ selected: current === link.to }" :aria-current="current === link.to ? 'page' : undefined">{{ link.label }}</router-link>
    </nav>
    <slot />
  </div>
</template>
