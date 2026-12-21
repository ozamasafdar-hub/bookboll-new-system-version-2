<script setup>
import { computed, nextTick, ref, watch } from 'vue'
import {
  ArrowLeft, ArrowRight, BarChart3, Building2, Check, ChevronDown, CircleCheck, CircleAlert,
  Crown, Eye, Globe2, LockKeyhole, Mail, MapPin, Pencil, ShieldCheck, UserPlus,
  UserRound, UserRoundCog, Users, X,
} from 'lucide-vue-next'
import { ROLE_INFO, CAP_INFO } from '../lib/permissions.js'
import { businessPhoneError } from '../lib/businessPhone.js'
import BusinessPhoneInput from './BusinessPhoneInput.vue'
import MultiSelect from './MultiSelect.vue'
import PermissionScopeEditor from './PermissionScopeEditor.vue'

const props = defineProps({
  platform: Boolean, scopedActor: Boolean, modelValue: Object, editing: Object, roles: Array, actorCaps: Array,
  warning: String, error: String, saving: Boolean, loading: Boolean, result: Object,
  businessName: String, defaultIso: String, fields: Array, matches: Array,
  unrestricted: Boolean, caps: Array, keyAccess: Array,
})
const emit = defineEmits(['update:modelValue', 'close', 'retry', 'save'])
const id = props.platform ? 'pae' : 'pve'
const form = computed(() => props.modelValue)
const step = ref(0)
const attempted = ref(false)
const body = ref(null)
const locked = computed(() => !!props.warning)
const fixedRole = computed(() => ['super_admin', 'provider_admin'].includes(form.value.role))
const newOwner = computed(() => !props.editing && form.value.role === 'provider_admin')
const steps = ['Account', 'Scope', 'Permissions', 'Review']
// Fixed roles and locked accounts have no scope or permission choices.
const shortFlow = computed(() => locked.value || fixedRole.value)
const visibleSteps = computed(() => shortFlow.value ? [0, 3] : [0, 1, 2, 3])
const title = computed(() => {
  if (props.result) return 'Team access saved'
  if (locked.value) return 'Edit contact details'
  if (props.editing) return 'Edit access'
  return props.platform ? 'Add platform staff' : 'Add team member'
})
const roleOptions = computed(() => locked.value ? [form.value.role] : [...new Set([...props.roles, ...(props.editing ? [form.value.role] : [])])])
const roleIcons = {
  super_admin: Crown, admin: ShieldCheck, platform_staff: Users, platform_viewer: Eye, data_room: BarChart3,
  country_admin: Globe2, provider_admin: Crown, facility_admin: ShieldCheck, provider_supervisor: Users,
  staff: UserRound, provider_viewer: Eye,
}
const descriptions = {
  super_admin: 'Full control of Bookboll and all accounts',
  admin: 'Manage operations, staff and refunds',
  platform_staff: 'Manage bookings, collections and events',
  platform_viewer: 'View operational records only',
  data_room: 'View summary analytics only',
  country_admin: 'Manage assigned countries',
  provider_admin: 'Full business access, including bank settings',
  facility_admin: 'Manage operations, staff and payments',
  provider_supervisor: 'Manage bookings, listings and offers',
  staff: 'Handle bookings, members and payments',
  provider_viewer: 'View assigned records only',
}
const guardrails = {
  platform_staff: 'Card refunds are restricted to admins.',
  platform_viewer: 'Viewers cannot edit, issue refunds or export data.',
  data_room: 'Customer records, editing and exports are unavailable.',
  provider_viewer: 'Viewers cannot edit, collect payments or export data.',
}
const phoneError = computed(() => props.platform ? '' : businessPhoneError(form.value.phone, false))
const invalidName = computed(() => !form.value.full_name?.trim())
const invalidEmail = computed(() => !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(form.value.email?.trim() || ''))
const customCount = computed(() => ['grant','revoke'].reduce((n, k) => n + (form.value.custom_permissions?.[k]?.length || 0), 0))
const groups = computed(() => {
  const result = {}
  for (const cap of props.caps) {
    const info = CAP_INFO[cap]
    if (cap === 'view_wallet' && !props.platform && selectedFields.value.length) continue
    if (!info || info.retired || info.side === (props.platform ? 'provider' : 'platform')) continue
    const setupOnly = cap === 'view_wallet' && ['platform_staff','platform_viewer'].includes(form.value.role)
    ;(result[info.group] ||= []).push(setupOnly ? 'View payment setup' : info.label)
  }
  return Object.entries(result)
})
function update(key, value) {
  emit('update:modelValue', { ...form.value, [key]: value })
}
function chooseRole(role) {
  if (locked.value || role === form.value.role || !props.roles.includes(role)) return
  const next = { ...form.value, role, custom_permissions: { grant: [], revoke: [] } }
  if (role === 'provider_admin') {
    for (const field of props.fields) next[field.key] = []
    if (!props.editing) next.status = 'active'
  }
  emit('update:modelValue', next)
}

// Keep out-of-scope selections visible until the administrator resolves them.
const scope = computed(() => props.fields.map(field => {
  const ids = (form.value[field.key] || []).map(Number)
  const choices = field.choices || field.items
  const options = choices.map(item => ({ value: Number(item.id), label: item.name || item.business_name }))
  const pins = ids.map(value => {
    const item = field.items.find(i => String(i.id) === String(value))
    return { value, label: item?.name || item?.business_name || '#' + value,
      invalid: !!field.choices && !options.some(o => String(o.value) === String(value)) }
  })
  return { ...field, ids, options, pins, showPins: pins.length > 1 || pins.some(pin => pin.invalid) }
}))
const selectedFields = computed(() => props.unrestricted ? [] : scope.value.filter(f => f.ids.length))
const requiredField = computed(() => scope.value.find(f => f.required && !f.ids.length))
const scopeError = computed(() => {
  if (locked.value || props.unrestricted) return ''
  if (props.scopedActor && !selectedFields.value.length) return 'Choose locations within your assigned access.'
  if (requiredField.value) return 'Choose at least one option under ' + requiredField.value.label + '.'
  if (scope.value.some(f => f.pins.some(pin => pin.invalid))) {
    return props.platform ? 'Remove the highlighted cities or change the countries.' : 'Remove the highlighted selections or change the venues.'
  }
  return ''
})
const wholeLabel = computed(() => props.platform ? 'All locations' : 'Whole business')
const scopeLabel = computed(() => {
  if (scopeError.value) return 'Check selections'
  if (!selectedFields.value.length) return wholeLabel.value
  if (!props.platform) return 'Selected business records'
  const n = props.matches.length
  return n + (n === 1 ? ' matching venue' : ' matching venues')
})
const noMatches = computed(() => props.platform && !!selectedFields.value.length && !props.matches.length)
async function go(index) {
  if (props.saving || props.loading || !visibleSteps.value.includes(index)) return
  step.value = index
  attempted.value = false
  await nextTick()
  body.value?.scrollTo({ top: 0 })
  body.value?.focus({ preventScroll: true })
}
async function next() {
  attempted.value = true
  if (step.value === 0 && (invalidName.value || invalidEmail.value || phoneError.value || !form.value.role)) {
    await nextTick()
    body.value?.querySelector('[aria-invalid="true"]')?.focus()
    return
  }
  if (step.value === 1 && scopeError.value) {
    await nextTick()
    body.value?.querySelector('[role="alert"]')?.scrollIntoView({ block: 'nearest' })
    return
  }
  go(shortFlow.value ? 3 : step.value + 1)
}
watch(() => [props.error, props.result], async () => {
  await nextTick()
  body.value?.scrollTo({ top: 0 })
})
</script>

<template>
  <div class="access-shade" @click.self="!saving && emit('close')">
    <section class="staff-drawer" :class="id" v-dialog="() => !saving && emit('close')" :aria-labelledby="id+'-title'">
      <header class="drawer-head">
        <span class="mark"><component :is="result ? CircleCheck : editing ? UserRoundCog : UserPlus" :size="22" /></span>
        <div>
          <h2 :id="id+'-title'">{{ title }}</h2>
          <p>{{ platform ? 'Platform team' : businessName || 'Your business team' }}<template v-if="editing"> · {{ editing.full_name }}</template></p>
        </div>
        <button class="dismiss" :aria-label="platform ? 'Close access editor' : 'Close team editor'" :disabled="saving" @click="emit('close')"><X :size="20" /></button>
      </header>
      <nav v-if="!result" class="progress-steps" :class="{ short: shortFlow }" aria-label="Staff access steps">
        <button v-for="(i, order) in visibleSteps" :key="i" :class="{ past: i < step }"
          :disabled="i > step || saving || loading" :aria-current="i === step ? 'step' : undefined" @click="go(i)">
          <span><Check v-if="i < step" :size="15" /><template v-else>{{ order + 1 }}</template></span>{{ steps[i] }}
        </button>
      </nav>
      <div class="drawer-scroll" ref="body" tabindex="-1" role="region" :aria-label="result ? title : steps[step]" :aria-busy="saving || (loading && !error)">
        <div v-if="error" class="notice danger" role="alert">
          <CircleAlert :size="18" /><span>{{ error }} <button v-if="loading" class="link" @click="emit('retry')">Try again</button></span>
        </div>
        <div v-if="result" class="success" role="status">
          <CircleCheck :size="44" />
          <h3>{{ form.full_name }} is on the team</h3>
          <p>{{ result.delivery === 'preview' ? 'Access saved. Invitation emails are off in preview.' : result.delivery === 'sent' ? 'Invitation sent. They can now set a password.' : 'Ask them to use Forgot password on the sign-in page to set up their account.' }}</p>
        </div>
        <template v-else-if="loading">
          <p v-if="!error" role="status" class="note">Loading access settings…</p>
        </template>
        <template v-else>
          <div v-if="warning" class="notice warning"><LockKeyhole :size="17" /><span>{{ warning }}</span></div>
          <template v-if="step === 0">
            <div class="contacts">
              <div>
                <label :for="id+'-name'">Full name</label>
                <div class="entry"><UserRound :size="17" />
                  <input :id="id+'-name'" :value="form.full_name" autocomplete="name" placeholder="First and last name" required
                    :aria-invalid="attempted && invalidName" :aria-describedby="attempted && invalidName ? id+'-name-error' : undefined"
                    @input="update('full_name', $event.target.value)" />
                </div>
                <small v-if="attempted && invalidName" :id="id+'-name-error'" class="invalid">Enter a full name.</small>
              </div>
              <div>
                <label :for="id+'-email'">Email address</label>
                <div class="entry"><Mail :size="17" />
                  <input :id="id+'-email'" :value="form.email" type="email" autocomplete="email" placeholder="name@example.com" required
                    :aria-invalid="attempted && invalidEmail" :aria-describedby="attempted && invalidEmail ? id+'-email-error' : undefined"
                    @input="update('email', $event.target.value)" />
                </div>
                <small v-if="attempted && invalidEmail" :id="id+'-email-error'" class="invalid">Enter a valid email address.</small>
              </div>
              <div v-if="!platform" class="phone">
                <label for="pve-phone">Phone <small>Optional</small></label>
                <BusinessPhoneInput input-id="pve-phone" :model-value="form.phone || ''" :default-iso="defaultIso"
                  :invalid="attempted && !!phoneError" :described-by="attempted && phoneError ? 'pve-phone-error' : undefined" @update:model-value="update('phone', $event)" />
                <small v-if="attempted && phoneError" id="pve-phone-error" class="invalid">{{ phoneError }}</small>
              </div>
            </div>
            <fieldset class="role-picker">
              <legend>Team role</legend>
              <div class="role-list">
                <label v-for="role in roleOptions" :key="role" :class="{ selected: role === form.role }" :data-role="role">
                  <span class="role-icon"><component :is="roleIcons[role] || Users" :size="19" /></span>
                  <span><strong>{{ ROLE_INFO[role]?.label || role }}</strong>
                    <small>{{ descriptions[role] || ROLE_INFO[role]?.tagline }}</small>
                  </span>
                  <input type="radio" :name="id+'-role'" :checked="role === form.role" :value="role"
                    :disabled="locked || !roles.includes(role)" @change="chooseRole(role)" />
                </label>
              </div>
              <p v-if="attempted && !form.role" role="alert" class="invalid">Choose a role.</p>
              <p v-if="customCount && !locked" class="note">Changing roles resets custom permissions.</p>
            </fieldset>
            <fieldset class="sign-in" :disabled="locked || newOwner">
              <legend>Account status</legend>
              <p v-if="!['active','inactive'].includes(form.status)" class="note">Current status · {{ form.status }}</p>
              <div v-if="!locked || ['active','inactive'].includes(form.status)" class="status-options">
                <label v-for="status in ['active','inactive']" :key="status" :class="{ selected: form.status === status }">
                  <input type="radio" :name="id+'-status'" :value="status" :checked="form.status === status" @change="update('status',status)" />
                  <component :is="status === 'active' ? CircleCheck : LockKeyhole" :size="16" />{{ status === 'active' ? 'Active' : 'Inactive' }}
                </label>
              </div>
              <p v-if="form.status === 'inactive'" class="note">Sign-in is blocked. Account history is kept.</p>
              <p v-else-if="newOwner" class="note">New owners start active with full business access.</p>
            </fieldset>
          </template>
          <template v-else-if="step === 1">
            <div class="scope-intro">
              <h3>{{ platform ? 'Where can they work?' : 'What can they access?' }}</h3>
              <p class="note">{{ scopedActor ? 'Stay within your assigned locations.' : 'Leave optional fields empty to include all matches.' }}</p>
            </div>
            <div v-for="field in scope" :key="field.key" class="scope-field">
              <div class="field-label"><component :is="field.icon" :size="17" />{{ field.label }} <small v-if="field.required">Required</small></div>
              <MultiSelect :max-display="field.showPins ? 0 : 1" :disabled="locked" :model-value="field.ids" :options="field.options"
                :placeholder="(field.required ? 'Choose ' : 'All ') + field.label.toLowerCase()" @update:model-value="update(field.key, $event)" />
              <div v-if="field.showPins" class="pins">
                <button v-for="pin in field.pins" :key="pin.value" :class="{ invalid: pin.invalid }" :disabled="locked"
                  :aria-label="'Remove ' + pin.label" @click="update(field.key, field.ids.filter(v => v !== pin.value))">
                  <CircleAlert v-if="pin.invalid" :size="14" />{{ pin.label }}<X v-if="!locked" :size="14" />
                </button>
              </div>
            </div>
            <div v-if="scopeError && (attempted || (!requiredField && selectedFields.length))" class="notice danger" role="alert"><CircleAlert :size="18" />{{ scopeError }}</div>
            <div v-else-if="!scopeError" class="notice" :class="{ warning: noMatches }" aria-live="polite">
              <component :is="platform ? Globe2 : Building2" :size="19" />
              <div><strong>{{ scopeLabel }}</strong>
                <p v-if="noMatches">No venues currently match all selections.</p>
                <p v-else-if="!selectedFields.length">Includes current and future {{ platform ? 'locations' : 'business records' }}.</p>
                <p v-else-if="!platform && caps.includes('view_wallet')">Wallet totals require whole-business access.</p>
              </div>
            </div>
            <details v-if="platform && selectedFields.length && matches.length && !scopeError" class="disclosure">
              <summary>View matching venues <ChevronDown :size="16" /></summary>
              <ul><li v-for="venue in matches" :key="venue.id"><MapPin :size="14" />{{ venue.name }}</li></ul>
            </details>
          </template>

          <template v-else-if="step === 2">
            <PermissionScopeEditor :role="form.role" :platform-scope="platform" permissions-only :editable-capabilities="actorCaps"
              :permissions="form.custom_permissions" @update:permissions="update('custom_permissions', $event)" />
            <p v-if="guardrails[form.role] || !platform" class="note security-note">
              <LockKeyhole :size="15" />{{ guardrails[form.role] || 'Only owners can change bank settings. Bookboll handles online refunds.' }}
            </p>
          </template>

          <template v-else>
            <section class="review person" :data-role="form.role">
              <span class="role-icon"><component :is="roleIcons[form.role] || Users" :size="22" /></span>
              <div>
                <h3>{{ form.full_name }}</h3>
                <p>{{ form.email }}</p>
                <p v-if="form.phone && !platform">{{ form.phone }}</p>
                <div class="badges"><strong>{{ ROLE_INFO[form.role]?.label || form.role }}</strong>
                  <span :class="{ active: form.status === 'active' }">{{ form.status }}</span>
                </div>
              </div>
              <button class="link" aria-label="Edit account" :disabled="saving" @click="go(0)"><Pencil :size="14" /> Edit</button>
            </section>
            <section class="review">
              <div class="review-heading">
                <MapPin :size="18" /><h3>Access scope</h3>
                <button v-if="!locked && !unrestricted" class="link" aria-label="Edit scope" :disabled="saving" @click="go(1)"><Pencil :size="14" /> Edit</button>
              </div>
              <p :class="{ invalid: noMatches }">{{ scopeLabel }}</p>
              <dl v-if="selectedFields.length">
                <div v-for="f in selectedFields" :key="f.key"><dt>{{ f.label }}</dt><dd>{{ f.pins.map(p => p.label).join(', ') }}</dd></div>
              </dl>
            </section>
            <section class="review">
              <div class="review-heading">
                <ShieldCheck :size="18" /><h3>Permissions</h3>
                <button v-if="!locked && !fixedRole" class="link" aria-label="Edit permissions" :disabled="saving" @click="go(2)"><Pencil :size="14" /> Edit</button>
              </div>
              <p>{{ customCount ? customCount + (customCount === 1 ? ' change' : ' changes') + ' from role defaults' : 'Using role defaults' }}</p>
              <div class="summary-list">
                <div v-for="item in keyAccess" :key="item.label">
                  <component :is="item.icon" :size="16" /><span>{{ item.label }}<small v-if="item.note">{{ item.note }}</small></span>
                  <b :class="{ active: item.allowed }"><Check v-if="item.allowed" :size="13" /><LockKeyhole v-else :size="12" />{{ item.allowed ? 'Allowed' : 'Blocked' }}</b>
                </div>
              </div>
              <details class="disclosure">
                <summary>View all permissions <ChevronDown :size="16" /></summary>
                <div v-for="[group, labels] in groups" :key="group">
                  <h4>{{ group }}</h4>
                  <ul><li v-for="label in labels" :key="label"><Check :size="14" />{{ label }}</li></ul>
                </div>
              </details>
            </section>
            <p v-if="editing && !locked" class="note security-note"><LockKeyhole :size="15" />Access changes sign this person out.</p>
            <p v-else-if="platform && !editing" class="note security-note"><Mail :size="15" />New staff set a password using Forgot password on the sign-in page.</p>
          </template>
        </template>
      </div>
      <footer class="drawer-actions">
        <button v-if="result" class="btn btn-primary" @click="emit('close')"><Check :size="17" />Done</button>
        <template v-else>
          <button class="btn btn-secondary" :disabled="saving" @click="step ? go(shortFlow ? 0 : step - 1) : emit('close')">
            <ArrowLeft v-if="step" :size="17" />{{ step ? 'Back' : 'Cancel' }}
          </button>
          <button v-if="step < 3" class="btn btn-primary" :disabled="saving || loading" @click="next">
            {{ step === 2 || shortFlow ? 'Review access' : 'Continue' }}<ArrowRight :size="17" />
          </button>
          <button v-else class="btn btn-primary" :disabled="saving || loading" @click="emit('save')">
            <Check :size="17" />{{ saving ? 'Saving…' : locked ? 'Save details' : editing ? 'Save access' : platform ? 'Create account' : 'Add team member' }}
          </button>
        </template>
      </footer>
    </section>
  </div>
</template>

<style scoped src="./staffAccess.css"></style>
