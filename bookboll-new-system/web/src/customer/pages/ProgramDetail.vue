<script setup>
import VenueDirections from '../components/VenueDirections.vue'
import RewardHint from '../components/RewardHint.vue'
import { ref, computed, watch } from 'vue'
import { useRoute } from 'vue-router'
import { membershipAudienceLabel, membershipCategoryLabel } from '../../lib/membershipCategories.js'
import { accessDuration, billingDate, programmeDates, datedTermPricing, hasCurrentAccess, membershipFormat, prepaidAccess } from '../../lib/membershipBilling.js'
import MembershipCheckoutPanel from '../components/MembershipCheckoutPanel.vue'
import MembershipCoachProfiles from '../../../../shared/MembershipCoachProfiles.vue'
import { coachProfiles } from '../../../../shared/membershipCoaches.mjs'
import { customer } from '../../lib/customerSession.js'
import { loadProgram, loadOnlineMemberships } from '../data.js'
import { trackStorefrontEvent } from '../../lib/storefrontEvents.js'
import { useSeo } from '../../lib/seo.js'
import { MapPin, Clock, ArrowLeft, Store } from 'lucide-vue-next'
const route = useRoute(), data = ref(null), loading = ref(true), error = ref(''), photo = ref(0)
const program = computed(() => data.value?.program)
const photos = computed(() => data.value?.photos?.length ? data.value.photos : data.value?.image ? [data.value.image] : [])
const details = computed(() => program.value?.listing_details || {})
const formatLabel = computed(() => {
  if (plan.value) return ['weekly','monthly','yearly'].includes(plan.value.interval) ? 'Recurring membership' : 'One-time membership'
  return membershipFormat(details.value) || 'Membership'
})
const coaches = computed(() => coachProfiles(program.value))
const planId=ref(null)
const plan=computed(()=>data.value?.plans?.find(p=>p.id===planId.value))
const packageTerms = computed(() => {
  if (plan.value || details.value.promotion !== 'package') return null
  return datedTermPricing(details.value)
    ? { ...details.value, available_payment_options:program.value.available_payment_options, monthly_sales_close_at:program.value.monthly_sales_close_at, timezone:program.value.venue_timezone }
    : details.value
})
const weekdays = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday']
const classSchedule = computed(() => [...(details.value.schedule || [])].sort((a, b) =>
  a.weekday - b.weekday || a.start_time.localeCompare(b.start_time)))
const datedSessions = computed(() => [...(details.value.dated_sessions || [])].sort((a,b)=>a.date.localeCompare(b.date) || a.start_time.localeCompare(b.start_time)))
const termDates = computed(() => programmeDates(details.value))
const audience = computed(() => membershipAudienceLabel(program.value || {}))
const memberships = ref([]), checkingMemberships = ref(false), membershipError = ref(false)
let membershipRead = 0
async function readMemberships() {
  const version = ++membershipRead
  const programId = program.value?.id
  const signedIn = Boolean(customer.value?.id)
  memberships.value = []
  membershipError.value = false
  checkingMemberships.value = Boolean(programId && signedIn)
  if (!checkingMemberships.value) return
  try {
    const result = await loadOnlineMemberships(programId)
    if (version !== membershipRead) return
    if (!result.success) throw Error('Memberships unavailable')
    memberships.value = (result.data?.memberships || []).filter(m => m.program === programId)
  } catch {
    if (version === membershipRead) membershipError.value = true
  } finally {
    if (version === membershipRead) checkingMemberships.value = false
  }
}
watch([() => program.value?.id, () => customer.value?.id], readMemberships, { immediate:true })
const usedTrial = computed(() => memberships.value.length > 0)
const previousTrial = computed(() => memberships.value.find(m => m.trial && m.status === 'expired'))
const currentMembership = computed(() => memberships.value.find(m => hasCurrentAccess(m, planId.value)))
const canStartTrial = computed(() => !plan.value && details.value.promotion === 'trial' && !usedTrial.value && !checkingMemberships.value)
let listingRead = 0
async function load() {
  const version = ++listingRead
  data.value = null
  loading.value = true
  error.value = ''
  photo.value = 0
  try {
    const result = await loadProgram(route.params.id)
    if (version !== listingRead) return
    data.value = result
    planId.value = result?.program?.listing_details?.access_window === 'fixed' ? null : result?.plans?.find(p => String(p.id) === route.query.plan)?.id ??
      (Number(result?.program?.monthly_price) > 0 ? null : result?.plans?.[0]?.id ?? null)
    if (result?.program) trackStorefrontEvent('ViewContent', { kind:'membership' })
  } catch {
    if (version === listingRead) error.value = 'This listing could not be loaded. Please try again.'
  } finally {
    if (version === listingRead) loading.value = false
  }
}
watch(() => route.params.id, load, { immediate:true })
useSeo(() => ({ title: program.value?.name || 'Membership listing', description: program.value?.description?.slice(0,160) || 'Explore membership plans and join online.', path: `/programs/${route.params.id}` }))
</script>
<template>
  <main class="academy-page">
    <router-link to="/programs" class="academy-back"><ArrowLeft :size="16"/> Explore memberships</router-link>
    <p v-if="loading" class="academy-empty">Loading listing…</p>
    <section v-else-if="error || !program" class="academy-empty"><h1>{{ error ? 'Could not load listing' : 'This listing is not available' }}</h1><p>{{ error || 'Explore other academies and membership listings in your area.' }}</p><button v-if="error" @click="load">Try again</button></section>
    <template v-else>
      <div class="academy-gallery" :aria-label="program.name + ' photos'">
        <template v-if="photos.length">
          <img :src="photos[photo]" :alt="program.name + ' · photo ' + (photo + 1) + ' of ' + photos.length"/>
          <div v-if="photos.length > 1" class="academy-thumbs" aria-label="Choose listing photo">
            <button v-for="(src,i) in photos" :key="i" type="button" :aria-label="'View photo ' + (i + 1)" :aria-pressed="photo === i" @click="photo = i"><img :src="src" alt="" loading="lazy"/></button>
          </div>
        </template>
        <div v-else class="academy-fallback"><Store :size="60"/></div>
      </div>
      <div class="academy-layout">
      <article>
        <p class="academy-kicker">{{ membershipCategoryLabel(program.category) }}<template v-if="program.sport_category"> · {{ program.sport_category }}</template></p>
        <h1>{{ program.name }}</h1>
        <RewardHint :subject="program.id" kind="memberships" detail />
        <p v-if="data.location" class="academy-location">
          <MapPin :size="17" aria-hidden="true" /> {{ data.location.name }}
          <VenueDirections :url="data.location.directions_url" />
        </p>
        <section v-if="program.description"><h2>About this programme</h2><p class="academy-description">{{ program.description }}</p></section>
        <section v-if="classSchedule.length || datedSessions.length || termDates">
          <h2><Clock :size="18"/> Class schedule</h2>
          <p v-if="termDates"><strong>Programme dates</strong> · {{termDates}}</p>
          <p>Venue local time<span v-if="program.venue_timezone"> · {{ program.venue_timezone }}</span></p>
          <h3 v-if="classSchedule.length && datedSessions.length">Every week</h3><ul v-if="classSchedule.length" class="class-times"><li v-for="slot in classSchedule" :key="slot.weekday + '/' + slot.start_time"><strong>{{ weekdays[slot.weekday - 1] }}</strong> {{ slot.start_time }} – {{ slot.end_time }}</li></ul>
          <h3 v-if="datedSessions.length && classSchedule.length">Additional class dates</h3><ul v-if="datedSessions.length" class="class-times"><li v-for="slot in datedSessions" :key="slot.date+slot.start_time"><time :datetime="slot.date">{{billingDate(slot.date)}}</time><span>{{slot.start_time}} – {{slot.end_time}}</span></li></ul>
        </section>
        <section v-else-if="program.schedule_description"><h2><Clock :size="18"/> Schedule</h2><p class="academy-description">{{ program.schedule_description }}</p></section>
        <section>
          <h2>Membership at a glance</h2>
          <dl class="academy-facts">
            <div><dt>Format</dt><dd>{{ formatLabel }}</dd></div>
            <div v-if="audience"><dt>Who can join</dt><dd>{{ audience }}</dd></div>
            <div v-if="!plan && !termDates && details.duration_unit"><dt>Access duration</dt><dd>{{ accessDuration(details.duration_count, details.duration_unit) }}</dd></div>
            <div v-if="!plan && details.session_count"><dt>Included sessions</dt><dd>{{ details.session_count }}</dd></div>
            <div v-if="details.age_group"><dt>Age group</dt><dd>{{ details.age_group }}</dd></div>
            <div v-if="details.level"><dt>Level</dt><dd>{{ details.level }}</dd></div>
            <div v-if="packageTerms && !datedTermPricing(packageTerms)"><dt>Package length</dt><dd>{{ packageTerms.package_months }} months</dd></div>
          </dl>
        </section>
        <section v-if="coaches.length">
          <h2>{{ coaches.length === 1 ? 'Your coach' : 'Your coaches' }}</h2>
          <MembershipCoachProfiles :profiles="coaches"/>
        </section>
        <section v-for="(title,key) in {inclusions:'What is included',access:'Access and availability',requirements:'What you need'}" :key="key" v-show="details[key]"><h2>{{ title }}</h2><p class="academy-description">{{ details[key] }}</p></section>
        <section v-if="data.location?.address"><h2>Location</h2><p>{{ data.location.address }}</p></section>
      </article>
      <aside>
        <h2>{{ currentMembership ? 'Your membership' : 'Choose your membership' }}</h2>
        <label v-if="data.plans?.length && details.access_window!=='fixed'">Choose a plan
          <select v-model="planId"><option v-if="Number(program.monthly_price)>0" :value="null">Standard</option><option v-for="p in data.plans" :key="p.id" :value="p.id">{{p.name}}</option></select>
        </label>
        <p v-if="checkingMemberships" role="status">Checking your membership…</p>
        <div v-else-if="membershipError" role="alert"><p>We couldn’t check whether you already have this plan.</p><button type="button" class="academy-trial" @click="readMemberships">Try again</button></div>
        <template v-else-if="currentMembership">
          <p v-if="currentMembership.payment_action?.kind === 'renew'">Your next instalment is due. Review the amount and pay in My memberships.</p>
          <p v-else-if="currentMembership.payment_action?.kind === 'resolve_invoice'">Your payment needs attention. Open My memberships to review the outstanding invoice.</p>
          <p v-else-if="datedTermPricing(currentMembership)">You are enrolled for {{programmeDates(currentMembership)}}. View your payment plan and access in My memberships.</p>
          <p v-else-if="prepaidAccess(currentMembership)">You already have this pass.<template v-if="currentMembership.sessions_remaining != null"> You have {{currentMembership.sessions_remaining}} {{Number(currentMembership.sessions_remaining)===1?'visit':'visits'}} remaining.</template> View your access in My memberships.</p>
          <p v-else>Your plan is {{ currentMembership.auto_status === 'trialing' ? 'in its free trial' : currentMembership.status }}. You can check payment dates and manage access in My memberships.</p>
          <router-link class="academy-call" to="/my-memberships">{{ currentMembership.payment_action?.kind === 'renew' ? 'View renewal payment' : 'Manage membership' }}</router-link>
        </template>
        <p v-else-if="program.sales_closed && termDates" role="status">Enrolment has closed for this programme.</p>
        <div v-else-if="program.membership_model === 'contact_only'">
          <p>Contact the provider to arrange your membership.</p>
          <a v-if="program.subscription_phone" class="academy-call" :href="'tel:' + program.subscription_phone.replace(/[^+\d]/g, '')">Call to subscribe · {{ program.subscription_phone }}</a>
        </div>
        <MembershipCheckoutPanel v-else-if="Number(plan?.amount ?? program.monthly_price) > 0" :program-id="program.id" :rules="program.serviceRules" :plan-id="planId" :package-terms="packageTerms" :standard-monthly-price="Number(program.monthly_price)" :currency="program.currency" :has-trial="canStartTrial" :previous-trial="!plan && Boolean(previousTrial)" :checking-memberships="checkingMemberships"/>
        <p v-else>Online enrolment is currently unavailable.</p>
      </aside></div>
    </template>
  </main>
</template>
<style scoped>
.academy-trial{display:block;width:100%;margin:10px 0;padding:12px;border:1px solid var(--border);border-radius:8px;color:var(--text);background:var(--surface);cursor:pointer}.academy-call{width:100%;cursor:pointer}
.academy-facts{display:grid;grid-template-columns:1fr 1fr;gap:20px}.academy-facts dt{font-size:12px;color:var(--text-muted);margin-bottom:6px}.academy-facts dd{margin:0;font-size:14px;white-space:pre-wrap}.academy-page{max-width:1160px;margin:0 auto;padding:30px 24px 80px;color:var(--text)}.academy-back{display:inline-flex;align-items:center;gap:8px;font-size:13px;color:var(--text-muted);text-decoration:none;margin-bottom:22px}.academy-gallery>img,.academy-fallback{width:100%;height:340px;object-fit:cover;border-radius:18px;background:var(--surface);display:grid;place-items:center}.academy-thumbs{display:flex;gap:10px;margin-top:12px;overflow:auto}.academy-thumbs button{padding:3px;background:transparent;border:2px solid transparent;border-radius:8px;cursor:pointer}.academy-thumbs button[aria-pressed=true]{border-color:var(--brand,#2563eb)}.academy-thumbs img{width:78px;height:55px;object-fit:cover;border-radius:5px}.academy-layout{display:grid;grid-template-columns:minmax(0,1fr) 340px;gap:64px;margin-top:35px}.academy-kicker{font-size:11px;letter-spacing:.1em;text-transform:uppercase;color:var(--brand-ink,var(--brand,#2563eb));font-weight:700}.academy-layout h1{font-size:34px;line-height:1.2;letter-spacing:-.02em;margin:12px 0}.academy-location{display:flex;flex-wrap:wrap;align-items:center;gap:0 7px;overflow-wrap:anywhere;color:var(--text-muted);font-size:14px}.academy-layout article section{padding:24px 0;border-top:1px solid var(--border);margin-top:24px}.academy-layout h2{display:flex;align-items:center;gap:8px;font-size:20px;margin:0 0 14px}.academy-layout p{line-height:1.7;color:var(--text-muted);font-size:14px}.academy-description{white-space:pre-wrap}.academy-layout aside{border:1px solid var(--border);border-radius:16px;padding:26px;background:var(--surface);align-self:start;position:sticky;top:100px}.academy-layout aside h2{margin-top:12px}.academy-price{border-top:1px solid var(--border);margin-top:22px;padding-top:20px}.academy-price strong{font-size:23px}.academy-price small{display:block;font-size:11px;line-height:1.6;color:var(--text-muted);margin:8px 0}.academy-call{display:flex;justify-content:center;align-items:center;gap:10px;padding:14px;border-radius:8px;background:var(--brand,#2563eb);color:white;font-weight:700;text-decoration:none;margin-top:20px}.academy-number{text-align:center;font-variant-numeric:tabular-nums}.academy-direct{border-top:1px solid var(--border);padding-top:16px;margin-top:16px;color:var(--text-muted);font-size:12px;line-height:1.6}.academy-empty{padding:80px 20px;text-align:center}@media(max-width:700px){.academy-facts{display:grid;grid-template-columns:1fr 1fr;gap:20px}.academy-facts dt{font-size:12px;color:var(--text-muted);margin-bottom:6px}.academy-facts dd{margin:0;font-size:14px;white-space:pre-wrap}.academy-page{padding:20px 16px 60px}.academy-gallery>img,.academy-fallback{height:230px}.academy-layout{grid-template-columns:1fr;gap:20px}.academy-layout h1{font-size:28px}.academy-layout aside{position:static;grid-row:2}}
.academy-layout aside{position:static}.academy-layout aside select{width:100%;margin:6px 0 12px}.class-times{list-style:none;padding:0;margin:12px 0}.class-times li{display:flex;justify-content:space-between;padding:10px 0;border-bottom:1px solid var(--border);font-variant-numeric:tabular-nums}
.academy-thumbs button:focus-visible{outline:2px solid var(--brand);outline-offset:2px}
</style>
