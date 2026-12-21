<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { ArrowLeft, ArrowRight, Building2, Check, Globe, Dumbbell, Eye, EyeOff, GraduationCap, LoaderCircle, Pencil, Store, Users, Volleyball } from 'lucide-vue-next'
import SetupCourt from '../components/SetupCourt.vue'
import SetupThemeToggle from '../components/SetupThemeToggle.vue'
import BrandMark from '../components/BrandMark.vue'
import BusinessPhoneInput from '../components/BusinessPhoneInput.vue'
import { BUSINESS_TYPES } from '../lib/businessTypes.js'
import { businessPhoneError, normalizeBusinessPhone } from '../lib/businessPhone.js'
import { apiFetch, getAdminToken, setAdminToken } from '../lib/api.js'
import { authUser, signOut } from '../lib/auth.js'
import { businessHomeUrl } from '../lib/crossApp.js'
import { adminLogoSquareStyle, adminBrand } from '../lib/adminBrand.js'
import { firstError } from '../lib/venues.js'
import '../styles/providerSetup.css'

const types = BUSINESS_TYPES.map(type => ({
  ...type, icon:({sports_facility:Volleyball,gym:Dumbbell,academy:GraduationCap,classes:Users})[type.key] || Store,
}))
const panel = ref('business'), formElement = ref(null), heading = ref(null)
const businessName = ref(''), businessPhone = ref(''), username = ref(''), businessTypes = ref([])
const countries = ref([]), countryId = ref(''), countryError = ref(false)
const phoneCountryIso = computed(() => countries.value.find(c => String(c.id) === String(countryId.value))?.iso2 || '')
const fullName = ref(''), email = ref(''), password = ref(''), reveal = ref(false)
const attempted = ref(false), busy = ref(false), error = ref(''), registered = ref(false)
const status = ref(''), slugEdited = ref(false)
const businessFields = ['businessName','businessPhone','username','businessTypes','country']
const addressValid = computed(() => /^[a-z0-9][a-z0-9-]{1,28}[a-z0-9]$/.test(username.value))
const issues = computed(() => ({
  businessName: businessName.value.trim() ? '' : 'Enter your business name.',
  username: !addressValid.value ? 'Use 3–30 letters, numbers or hyphens. Start and end with a letter or number.'
    : status.value === 'taken' ? 'This address is taken. Try another.' : '',
  businessTypes: businessTypes.value.length ? '' : 'Choose at least one business type.',
  businessPhone: businessPhoneError(businessPhone.value),
  country: countryId.value && !phoneCountryIso.value && !countries.value.some(c=>String(c.id)===String(countryId.value)) ? 'Choose an available country.' : '',
  fullName: fullName.value.trim() ? '' : 'Enter your full name.',
  email: /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email.value.trim()) ? '' : 'Enter a valid email address.',
  password: password.value.length >= 8 ? '' : 'Use at least 8 characters.',
}))
const invalid = key => attempted.value && !!issues.value[key]
async function fetchCountries() {
  countryError.value = false
  const res = await apiFetch('/business/countries',{ token:'', timeout:15000 })
  countries.value = res.data?.countries || []
  countryError.value = !res.success || !countries.value.length
}
onMounted(fetchCountries)

let timer, version = 0
onBeforeUnmount(() => { clearTimeout(timer); version++ })
watch(businessName, name => {
  if (!slugEdited.value) username.value = name.normalize('NFD').toLowerCase().replace(/[\u0300-\u036f]/g,'')
    .replace(/[^a-z0-9]+/g,'-').slice(0,30).replace(/^-|-$/g,'')
})
function editAddress(event) {
  slugEdited.value = true
  username.value = event.target.value.toLowerCase().replace(/[^a-z0-9-]/g,'').slice(0,30)
  event.target.value = username.value
}
watch(username, () => {
  version++
  clearTimeout(timer)
  status.value = ''
  if (addressValid.value) timer = setTimeout(checkUsername,350)
}, {flush:'sync'})
async function checkUsername() {
  clearTimeout(timer)
  const request = ++version
  status.value = 'checking'
  const res = await apiFetch('/business/username-available',{ query:{username:username.value}, token:'', timeout:6000 })
  if (request !== version) return
  status.value = !res.success ? 'deferred' : res.data?.available ? 'ok' : 'taken'
}
async function focusError() {
  await nextTick()
  const el = formElement.value?.querySelector('[aria-invalid="true"],[role="alert"]')
  el?.focus({preventScroll:true})
  el?.scrollIntoView({block:'center'})
}
async function go(next) {
  attempted.value = false
  error.value = ''
  reveal.value = false
  panel.value = next
  await nextTick()
  heading.value?.focus({preventScroll:true})
  window.scrollTo(0,0)
}
async function submit() {
  if (busy.value || registered.value) return
  attempted.value = true
  error.value = ''
  if (panel.value === 'business') {
    if (businessFields.some(key => issues.value[key])) return focusError()
    if (!status.value || status.value === 'checking') {
      busy.value = true
      try { await checkUsername() } finally { busy.value = false }
    }
    if (businessFields.some(key => issues.value[key])) return focusError()
    return go('account')
  }
  if (authUser.value || getAdminToken()) {
    error.value = 'Sign out before creating a new business.'
    return
  }
  if (Object.values(issues.value).some(Boolean)) return focusError()
  busy.value = true
  try {
    const res = await apiFetch('/business/register',{ method:'POST',token:'',body:{
      name:fullName.value.trim(), email:email.value.trim(), password:password.value, password_confirmation:password.value,
      business_name:businessName.value.trim(), business_types:businessTypes.value, phone:normalizeBusinessPhone(businessPhone.value),
      username:username.value, country_id:countryId.value ? Number(countryId.value) : null,
    } })
    if (!res.success) {
      if (Object.keys(res.errors || {}).some(key => /^(username|phone|business_name|business_types|country_id)\b/.test(key))) {
        await go('business')
        if (res.errors.username) status.value = 'taken'
      }
      error.value = firstError(res,'Could not create your account. Please try again.')
      return focusError()
    }
    password.value = ''
    registered.value = true
    // Stay on the dashboard origin. Normal startup fetches /me and checks the owner's agreements.
    if (res.data?.token && !getAdminToken()) {
      setAdminToken(res.data.token)
      if (getAdminToken() === res.data.token) window.location.replace('/setup')
    }
  } finally { busy.value = false }
}
</script>

<template>
  <main class="ps-page">
    <header class="ps-top">
        <a class="ps-mark" :href="businessHomeUrl()"><span :style="adminLogoSquareStyle"><img v-if="adminBrand.logo" :src="adminBrand.logo" alt=""/><BrandMark v-else/></span>Bookboll <small>for Business</small></a>
        <SetupThemeToggle />
        <router-link class="ps-link" :to="authUser ? '/admin' : '/login'">{{ authUser ? 'Dashboard' : 'Sign in' }}</router-link>
    </header>
    <section class="ps-sheet" :class="{ 'ps-account': panel==='account' }">
      <div class="ps-heading">
        <h1 ref="heading" tabindex="-1">{{ registered ? 'Account created' : panel==='business' ? 'Your business' : 'Create your account' }}</h1>
        <SetupCourt v-if="panel==='business'" />
      </div>
      <router-link v-if="registered" class="ps-primary" to="/login?setup=1">Continue setup <ArrowRight :size="18"/></router-link>
      <form v-else ref="formElement" novalidate class="ps-form" @submit.prevent="submit">
        <fieldset :disabled="busy" class="ps-fields" v-if="panel==='business'" key="business">
          <div class="ps-field ps-company">
            <label for="signup-business">Business name</label>
            <div class="ps-with-icon"><Building2 :size="18" aria-hidden="true"/><input id="signup-business" v-model="businessName" required maxlength="150" placeholder="City Padel Club" autocomplete="organization" :aria-invalid="invalid('businessName')" aria-describedby="business-error"/></div>
            <small v-if="invalid('businessName')" class="ps-error" id="business-error">{{ issues.businessName }}</small>
          </div>
          <div class="ps-field">
            <label for="signup-username">Website address</label>
            <div class="ps-slug ps-with-icon"><Globe :size="18" aria-hidden="true"/><input id="signup-username" :value="username" @input="editAddress" required maxlength="30" placeholder="city-padel-club" autocomplete="off" autocapitalize="none" spellcheck="false" :aria-invalid="invalid('username') || status==='taken'" aria-describedby="address-info"/><span>.bookboll.com</span></div>
            <div id="address-info" aria-live="polite" class="ps-caption">
              <small v-if="invalid('username') || status==='taken'" class="ps-error">{{ issues.username }}</small>
              <small v-else>Your site goes live at this permanent address when you sign up.</small>
              <small v-if="status==='ok'" class="ps-ok"><Check :size="14"/> Available</small>
              <small v-if="status==='checking'">Checking…</small>
            </div>
          </div>
          <fieldset class="ps-types">
            <legend>Business type <small>Choose all that apply</small></legend>
            <div class="ps-options">
              <label v-for="type in types" :key="type.key" :class="'ps-'+type.key">
                <input type="checkbox" v-model="businessTypes" :value="type.key" :aria-invalid="invalid('businessTypes')" aria-describedby="types-error"/>
                <span class="ps-type-icon"><component :is="type.icon" :size="21" aria-hidden="true"/></span>{{ type.label }}
                <Check class="ps-picked" v-if="businessTypes.includes(type.key)" :size="14" aria-hidden="true"/>
              </label>
            </div>
            <small v-if="invalid('businessTypes')" id="types-error" class="ps-error">{{ issues.businessTypes }}</small>
          </fieldset>
          <div class="ps-contact">
          <div class="ps-field">
            <label for="signup-country">Country <small>Optional</small></label>
            <select id="signup-country" v-model="countryId" autocomplete="country-name">
              <option value="">Select country</option>
              <option v-for="c in countries" :key="c.id" :value="c.id">{{ c.name }}</option>
            </select>
            <button v-if="countryError" type="button" class="ps-link" @click="fetchCountries">Reload countries</button>
          </div>
          <div class="ps-field">
            <label for="signup-business-phone">Business phone</label>
            <BusinessPhoneInput v-model="businessPhone" input-id="signup-business-phone" :default-iso="phoneCountryIso" :invalid="invalid('businessPhone')" described-by="phone-error"/>
            <small v-if="invalid('businessPhone')" class="ps-error" id="phone-error">{{ issues.businessPhone }}</small>
          </div>
          </div>
        </fieldset>
        <template v-else>
          <div class="ps-summary">
            <Building2 :size="20" aria-hidden="true"/>
            <div><strong>{{ businessName }}</strong><small>{{ username }}.bookboll.com</small></div>
            <button type="button" class="ps-link" :disabled="busy" @click="go('business')"><Pencil :size="15"/> Edit</button>
          </div>
          <div v-if="authUser" class="ps-fields">
            <p>Signed in as {{ authUser.email }}. Sign out to create a new business.</p>
            <button type="button" class="ps-primary" @click="signOut()">Sign out and continue</button>
          </div>
          <fieldset v-else :disabled="busy" class="ps-fields" key="account">
            <div class="ps-field">
              <label for="signup-name">Full name</label>
              <input id="signup-name" v-model="fullName" maxlength="100" autocomplete="name" required :aria-invalid="invalid('fullName')" aria-describedby="name-error"/>
              <small v-if="invalid('fullName')" id="name-error" class="ps-error">{{ issues.fullName }}</small>
            </div>
            <div class="ps-field">
              <label for="signup-email">Email</label>
              <input id="signup-email" v-model="email" maxlength="255" type="email" placeholder="you@company.com" autocomplete="email" required :aria-invalid="invalid('email')" aria-describedby="email-error"/>
              <small v-if="invalid('email')" id="email-error" class="ps-error">{{ issues.email }}</small>
            </div>
            <div class="ps-field">
              <label for="signup-password">Password</label>
              <div class="ps-secret">
                <input id="signup-password" v-model="password" :type="reveal?'text':'password'" placeholder="At least 8 characters" autocomplete="new-password" required :aria-invalid="invalid('password')" aria-describedby="password-error"/>
                <button type="button" class="ps-link" :aria-label="reveal?'Hide password':'Show password'" @click="reveal=!reveal"><component :is="reveal ? EyeOff : Eye" :size="19"/></button>
              </div>
              <small v-if="invalid('password')" id="password-error" class="ps-error">{{ issues.password }}</small>
            </div>
            <small>Review the <a class="ps-link" :href="businessHomeUrl('/terms')" target="_blank" rel="noopener">provider terms</a> and <a class="ps-link" :href="businessHomeUrl('/booking-fees')" target="_blank" rel="noopener">booking fees</a>.</small>
          </fieldset>
        </template>
        <p v-if="error" tabindex="-1" role="alert" class="ps-error">{{ error }}</p>
        <footer v-if="panel==='business' || !authUser" class="ps-actions">
          <button v-if="panel==='account'" type="button" class="ps-link" :disabled="busy" @click="go('business')"><ArrowLeft :size="17"/> Back</button>
          <button class="ps-primary" :disabled="busy" type="submit">
            {{ busy ? (panel==='account' ? 'Creating account…' : 'Checking…') : panel==='account' ? 'Create account' : 'Continue' }}
            <LoaderCircle v-if="busy" class="ps-spin" :size="18"/><ArrowRight v-else :size="18"/>
          </button>
        </footer>
      </form>
    </section>
  </main>
</template>
