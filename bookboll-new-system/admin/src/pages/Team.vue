<script setup>
import BusinessSupportDialog from '../components/BusinessSupportDialog.vue'
import AccountSecurity from '../components/AccountSecurity.vue'
import BusinessPlanManagement from '../components/BusinessPlanManagement.vue'
import BusinessFeeManagement from '../components/BusinessFeeManagement.vue'
import '../styles/management.css'
import BusinessSetup from '../components/BusinessSetup.vue'
import BusinessContact from '../components/BusinessContact.vue'
import BusinessPhoneInput from '../components/BusinessPhoneInput.vue'
import { businessContactLinks, normalizeBusinessPhone } from '../lib/businessPhone.js'
import BusinessInvite from '../components/BusinessInvite.vue'
import BusinessTeamCard from '../components/BusinessTeamCard.vue'
import { brandPreviewUrl, wildcardDnsAvailable } from '../lib/brand.js'
import BusinessAssignment from '../components/BusinessAssignment.vue'
import AccountPicker from '../components/AccountPicker.vue'
import { financeRequest } from '../lib/financeApi.js'
import { newRequestKey } from '../lib/finance.js'
import { businessTeam, businessFormErrors, orderBusinessTeam, ownerAccessWarning } from '../lib/businessTeam.js'
import { useRoute } from 'vue-router'
import { ref, onMounted, computed, watch } from 'vue'
import { apiFetch } from '../lib/api.js'
import { askConfirm } from '../lib/confirm.js'
import { pushToast } from '../lib/toast.js'
import { markDirty, clearDirty, confirmDiscardIfDirty } from '../lib/unsavedGuard.js'
import { useCurrentUser } from '../lib/currentUser.js'
import { Clock3, UserRoundX, PhoneOff, ArrowDownWideNarrow, Phone, MessageCircle, Copy, KeyRound, RefreshCw, ExternalLink, Plus, Search, Trash2, Pencil as Edit2, X, Shield, ShieldCheck, Eye, BarChart3, UserCog, User, MapPin, Building2, AtSign, Users, UsersRound, ChevronDown, Info, Crown, CircleArrowDown } from 'lucide-vue-next'
import PaginationBar from '../components/PaginationBar.vue'
import FilterBar from '../components/FilterBar.vue'
import { idIn } from '../lib/geoFilter.js'
import PermissionScopeEditor from '../components/PermissionScopeEditor.vue'
import PlatformAccessEditor from '../components/PlatformAccessEditor.vue'
import ProviderAccessEditor from '../components/ProviderAccessEditor.vue'
import RoleSelect from '../components/RoleSelect.vue'
import { usePagination } from '../lib/usePagination.js'
import { ROLE_INFO, roleLabel as roleLabelFn, PLATFORM_ROLES, PROVIDER_ROLES, CAP, effectiveCaps } from '../lib/permissions.js'
import { logAudit, AUDIT } from '../lib/audit.js'
import MultiSelect from '../components/MultiSelect.vue'
import { BUSINESS_TYPES, normalizeBusinessTypes, businessTypeLabel } from '../lib/businessTypes.js'

function unwrapPage(block) {
  if (!block) return []
  if (Array.isArray(block)) return block
  if (Array.isArray(block.data)) return block.data
  return []
}

function apiErr(res, fallback = 'Request failed.') {
  if (!res) return fallback
  const errors = res.errors
  if (errors && typeof errors === 'object') {
    for (const v of Object.values(errors)) {
      if (Array.isArray(v) && v[0]) return String(v[0])
      if (typeof v === 'string' && v) return v
    }
  }
  return res.message || fallback
}

// Roles a super admin can assign (platform + provider) and a provider can assign
// to their own team (everything below Owner).
const ASSIGNABLE_TEAM_ROLES = PROVIDER_ROLES.filter(r => r !== 'provider_admin')

const { loadUserContext, isCountryAdmin, role: actorRole, currentUser, currentOwnerUserId, currentUsername, assignedCountryIds, assignedLocationIds } = useCurrentUser()

const isSuperAdmin = computed(() => actorRole.value === 'super_admin')
const globalTeamAdmin = computed(() => isSuperAdmin.value || ['admin','country_admin'].includes(actorRole.value))

// Platform-side roles (Bookboll) all get the management view; provider roles get
// the "My Team" view. Country Admin / Platform Staff are platform-side.
const isPlatformSide = computed(() =>
  isSuperAdmin.value
  || isCountryAdmin.value
  || actorRole.value === 'platform_staff'
  || actorRole.value === 'admin'
)
const providerVenueLimited = computed(() => !isPlatformSide.value && actorRole.value !== 'provider_admin' && assignedLocationIds.value.length > 0)

// Roles the CURRENT user may assign — you can never grant a role at or above your
// own authority. Super → all; Country Admin → Platform Staff + provider; Platform
// Staff & providers → provider roles only.
const assignableRoles = computed(() => {
  if (isSuperAdmin.value) return [...PLATFORM_ROLES, ...PROVIDER_ROLES]
  if (actorRole.value === 'admin') return ['platform_staff','platform_viewer','data_room', ...ASSIGNABLE_TEAM_ROLES]
  if (actorRole.value === 'provider_admin') return [...PROVIDER_ROLES]
  if (isPlatformSide.value) return [...ASSIGNABLE_TEAM_ROLES]
  const tier = {senior_employee:'staff', junior_employee:'provider_viewer', guard:'provider_viewer'}[actorRole.value] || actorRole.value
  const index = ASSIGNABLE_TEAM_ROLES.indexOf(tier)
  return index < 0 ? [] : ASSIGNABLE_TEAM_ROLES.slice(index + 1)
})

// ── Jurisdiction (which businesses a platform user may manage) ────────────────
// A business's countries are derived from its locations (+ optional anchor on the
// owner row), the same way wallets are auto-created per location country.
function businessCountryIds(ownerId) {
  const set = new Set()
  for (const l of locations.value) {
    if (String(l.owner_user_id) !== String(ownerId)) continue
    const city = cities.value.find(c => c.id === l.city_id)
    if (city?.country_id) set.add(city.country_id)
  }
  const owner = allUsers.value.find(u => String(u.id) === String(ownerId))
  if (owner?.country_id) set.add(owner.country_id)
  const biz = businesses.value.find(b => String(b.owner_user_id) === String(ownerId))
  if (biz?.country_id) set.add(biz.country_id)
  return set
}
// The current platform user's country jurisdiction (null = global/unrestricted).
const jurisdictionCountryIds = computed(() => {
  if (globalTeamAdmin.value) return null
  const ids = assignedCountryIds.value
  if (isCountryAdmin.value) {
    // Pre-migration fallback: a Country Admin with no assigned list uses their country_id.
    if (ids.length) return new Set(ids)
    return currentUser.value?.country_id ? new Set([currentUser.value.country_id]) : new Set()
  }
  if (actorRole.value === 'platform_staff') return ids.length ? new Set(ids) : null  // empty = inherited-global
  return null
})
const jurisdictionLocationSet = computed(() => new Set(assignedLocationIds.value))
// May the current platform user manage the business owned by `ownerId`?
function businessInJurisdiction(ownerId) {
  if (globalTeamAdmin.value) return true
  // Platform Staff pinned to specific venues → only businesses that own one of them.
  if (actorRole.value === 'platform_staff' && jurisdictionLocationSet.value.size) {
    return locations.value.some(l => l.owner_user_id === ownerId && jurisdictionLocationSet.value.has(Number(l.id)))
  }
  const j = jurisdictionCountryIds.value
  if (!j) return true                 // unrestricted (super, or global platform staff)
  for (const c of businessCountryIds(ownerId)) if (j.has(c)) return true
  return false
}

// ── Shared ────────────────────────────────────────────────────────────────────
const locations       = ref([])
const listings        = ref([])   // venue scope deferred — kept empty for now
const programs        = ref([])
const countries       = ref([])
const cities          = ref([])
const businesses      = ref([])   // Laravel /admin/businesses
const SCOPED_ROLES = ['facility_admin', 'provider_supervisor', 'staff', 'provider_viewer', 'admin', 'country_admin', 'platform_staff','platform_viewer','data_room']
const isScopedRole = (r) => SCOPED_ROLES.includes(r)
const commissionRates = ref({})
const route = useRoute()
const teamView = computed(() => route?.path === '/team/platform' ? 'platform' : 'businesses')
const businessReview = ref(false)
const securityAccount = ref(null), planBusiness = ref(null), feeBusiness = ref(null)
const directoryStatus = ref(''), directoryRole = ref(''), directoryLogin = ref('')
const platformRoleIcons={super_admin:Crown,admin:ShieldCheck,platform_staff:Users,platform_viewer:Eye,data_room:BarChart3}
const loadError = ref(''), loadingDirectory = ref(true)
const businessQuickFilter = ref('all'), businessSort = ref('name')
const directoryRoles = computed(() => teamView.value === 'platform' ? [...new Set([...PLATFORM_ROLES, ...platformTeam.value.map(u => u.role)])] : PROVIDER_ROLES)
function accountMatch(u) { return (!directoryStatus.value || u.status === directoryStatus.value) && (!directoryRole.value || u.role === directoryRole.value) && (!directoryLogin.value || (directoryLogin.value === 'never' ? !u.last_login : !!u.last_login)) }
watch(teamView, () => { directoryRole.value = ''; directoryStatus.value = ''; directoryLogin.value = '' })
function websiteLink(p) { return p.brand_enabled && p.brand_custom_domain && wildcardDnsAvailable() ? `https://${p.brand_custom_domain}` : brandPreviewUrl(p.brand_subdomain || p.username, { preview: !p.brand_enabled }) }
async function copyWebsite(p) { try { await navigator.clipboard.writeText(websiteLink(p)); pushToast('Website link copied.', 'success') } catch { pushToast('Open the website and copy its address from the browser.', 'info') } }
async function allPages(path, key, query = {}) {
 const rows = []; let page = 1, result
 do { result = await apiFetch(path, { query: { ...query, records_per_page: 200, page } }); if (!result.success) throw new Error(apiErr(result)); rows.push(...unwrapPage(result.data?.[key])); page++ } while (page <= Number(result.data?.[key]?.last_page || 1))
 return { ...result, data: { ...result.data, [key]: rows } }
}
const assignmentBusiness = ref(null)
const contactBusiness = ref(null)
async function copyBusinessPhone(phone) { try { await navigator.clipboard.writeText(normalizeBusinessPhone(phone)); pushToast('Business phone copied.', 'success') } catch { pushToast('Select and copy the displayed number.', 'info') } }
function contactCountryIso(business) { return countries.value.find(c => String(c.id) === String(business?.country_id))?.iso_code || countries.value.find(c => String(c.id) === String(business?.country_id))?.iso2 || '' }
const businessApiReady = ref(false)
const businessCapabilityLoading = ref(false)
let businessRequestKey = newRequestKey()
async function assignmentSaved() { assignmentBusiness.value=null; pushToast('Account moved to business','success'); await load(); await loadUserContext() }

/*
 * Optional owner on the Add business form.
 *
 * Creating a business still refuses an owner — BusinessIdentityService::store
 * accepts `owner_user_id` only as null, because attaching an account is a move
 * that has to be audited: it takes the person OUT of the platform team and can
 * be blocked (last super admin, already in a business, inactive). So the owner
 * chosen here is applied straight after creation through the SAME reviewed path
 * the "Assign platform account" button uses — preview, blockers, commit — rather
 * than a second, unaudited way in.
 */
const businessOwnerCandidates = ref([])
const businessOwnerRoles = ref([])
const businessOwnerLoading = ref(false)
const businessOwnerNotice = ref('')
const businessOwnerAck = ref(false)
const businessOwner = computed(() =>
  businessOwnerCandidates.value.find(c => String(c.id) === String(adminForm.value.assign_owner_user_id)) || null)
/**
 * Attach an existing account to a just-created business: preview, then commit.
 *
 * Nothing here is new policy — it is the same two calls BusinessAssignment.vue
 * makes. Blockers are reported verbatim rather than summarised, because they
 * name the specific thing to fix ("This is the last active super admin").
 *
 * @returns {Promise<{ok: boolean, message: string}>}
 */
async function assignOwnerToBusiness(businessId, userId, role) {
  const preview = await financeRequest(`/admin/businesses/${businessId}/assignment-preview`, {
    method: 'POST',
    body: { user_id: userId, role, scope: 'all', location_ids: [] },
  })
  if (!preview.ok || !preview.data?.preview_token) {
    return { ok: false, message: preview.message || 'the assignment could not be reviewed.' }
  }
  // The token is only valid for the exact move it was minted for; check the
  // server agreed to the move we asked for before committing it.
  if (String(preview.data.user_id) !== String(userId)
    || String(preview.data.business_id) !== String(businessId)
    || preview.data.role !== role) {
    return { ok: false, message: 'the reviewed assignment did not match the request.' }
  }
  const blockers = preview.data.blockers || []
  if (blockers.length) return { ok: false, message: blockers.join(' ') }

  const commit = await financeRequest(`/admin/businesses/${businessId}/assignments`, {
    method: 'POST',
    body: { preview_token: preview.data.preview_token, idempotency_key: newRequestKey() },
  })
  if (!commit.ok || !commit.data?.membership?.id) {
    return { ok: false, message: commit.message || 'the assignment was not confirmed.' }
  }
  return { ok: true, message: '' }
}

async function loadBusinessOwnerCandidates(search = '') {
  businessOwnerLoading.value = true
  businessOwnerNotice.value = ''
  const result = await financeRequest('/admin/businesses/assignment-candidates', { query: search ? { search } : {} })
  businessOwnerLoading.value = false
  if (!result.ok) {
    businessOwnerCandidates.value = []
    businessOwnerRoles.value = []
    // Not fatal: the business can still be created and staffed afterwards.
    businessOwnerNotice.value = 'Existing accounts could not be loaded, so an owner cannot be chosen here. Create the business and use “Assign platform account”.'
    return
  }
  businessOwnerCandidates.value = result.data?.candidates || []
  businessOwnerRoles.value = result.data?.roles || []
  if (!businessOwnerRoles.value.includes(adminForm.value.assign_owner_role)) {
    adminForm.value.assign_owner_role = businessOwnerRoles.value[0] || 'provider_admin'
  }
}
const newBusiness = computed(() => !editing.value && adminForm.value.role === 'provider_admin')
const businessErrors = computed(() => businessFormErrors(adminForm.value))
const showBusinessSetup = ref(false)
const inviteBusiness = ref(null)
const supportBusiness = ref(null)
const inviteRoles = computed(() => {
  const inBusiness = adminForm.value.owner_user_id || editing.value?.business_id || editing.value?.role === 'provider_admin'
  const roles = [...assignableRoles.value]
  if (editing.value && mayEditAccount(editing.value) && ['senior_employee','junior_employee','guard'].includes(editing.value.role)) roles.push(editing.value.role)
  return roles.filter(r => inBusiness ? PROVIDER_ROLES.includes(r) || r === editing.value?.role : PLATFORM_ROLES.includes(r) || (editing.value && r === editing.value.role))
})
function openBusinessNew() { showBusinessSetup.value = true }
function createdBusiness(b) { clearBusinessFilters(); search.value = b.username; load() }
function assignNewBusiness(b) { assignmentBusiness.value = { ...b, business_id: b.id, id: b.owner_user_id } }
async function reviewBusiness() {
  triedSave.value = true
  if (Object.keys(businessErrors.value).length) { formError.value = 'Complete the highlighted fields.'; return }
  // An owner is optional, but a chosen one must be a real candidate: the list is
  // what the server says this admin may move, so a stale id is refused here
  // rather than after the business has already been created.
  if (adminForm.value.assign_owner_user_id && !businessOwner.value) {
    formError.value = 'That account is no longer available to assign. Choose another, or leave the owner empty.'
    return
  }
  if (adminForm.value.assign_owner_user_id && !businessOwnerRoles.value.includes(adminForm.value.assign_owner_role)) {
    formError.value = 'Choose a business role for the owner.'
    return
  }
  businessOwnerAck.value = false
  formError.value = ''
  businessReview.value = true
  businessCapabilityLoading.value=true
  const result=await financeRequest('/admin/businesses/capabilities')
  businessCapabilityLoading.value=false
  businessApiReady.value=!!(result.ok && result.data?.create_without_owner)
  if(!businessApiReady.value) formError.value='Business creation is temporarily unavailable. Your draft has been kept. Please try again later.'
}

const showModal = ref(false)
const editing   = ref(null)
const saving    = ref(false)
const search    = ref('')
const filterCountry = ref([])
const filterCity    = ref([])
const filterBizTypes = ref([])
const bizTypeOptions = BUSINESS_TYPES.map(t => ({ value: t.key, label: t.label }))
const filterPlan = ref('')
const filterState = ref('')
const showGuide = ref(false)
const triedSave = ref(false)
// Team members (admin_users) carry country_id / city_id directly.
function memberGeoMatch(u) {
  if (!idIn(u?.city_id, filterCity.value)) return false
  if (!idIn(u?.country_id, filterCountry.value)) return false
  return true
}
async function requestCloseTeamModal() { if (saving.value || businessCapabilityLoading.value) return; if (await confirmDiscardIfDirty()) showModal.value = false }

// ── Admin Users (super admin view) ────────────────────────────────────────────
const allUsers   = ref([])
const formError  = ref('')
const adminForm  = ref(defaultAdminForm())

function defaultAdminForm() {
  return {
    business_name: '', business_types: [], full_name: '', email: '', role: 'staff', country_id: '', location_id: '',
    owner_user_id: '', status: 'active', username: '', phone: '', city_id: '',
    // Add business only: an EXISTING platform account to make this business's
    // owner. Empty = create the business unclaimed, as before.
    assign_owner_user_id: '', assign_owner_role: 'provider_admin',
    commission_rate_facility: null, commission_rate_program: null,
    business_status: 'approved', description: '', license_number: '',
    platform_scope_all:false, assigned_city_ids:[], assigned_business_ids:[], assigned_country_ids: [], custom_permissions: {}, assigned_location_ids: [], assigned_listing_ids: [], assigned_program_ids: [],
  }
}

const isProviderScopedRole = (r) => ['facility_admin', 'provider_supervisor', 'staff', 'provider_viewer', 'senior_employee', 'junior_employee', 'guard'].includes(r)
const businessOwners = computed(() => allUsers.value.filter(u => u.role === 'provider_admin' && businessInJurisdiction(u.id)))

const filteredUsers = computed(() => {
  const q = search.value.toLowerCase()
  if (!q) return allUsers.value
  return allUsers.value.filter(u =>
    (u.full_name || '').toLowerCase().includes(q) ||
    (u.email || '').toLowerCase().includes(q) ||
    (u.username || '').toLowerCase().includes(q) ||
    roleLabel(u.role).toLowerCase().includes(q)
  )
})
const { page: auPage, perPage: auPerPage, totalPages: auTotalPages, paginated: paginatedUsers, visiblePages: auVisiblePages, goTo: auGoTo } = usePagination(filteredUsers)

function openAdminNew() {
  businessRequestKey=newRequestKey()
  businessApiReady.value=false
  businessReview.value = false
  editing.value = null
  adminForm.value = { ...defaultAdminForm(), role: assignableRoles.value.includes('platform_staff') ? 'platform_staff' : assignableRoles.value.find(r => PLATFORM_ROLES.includes(r)) || 'staff' }
  formError.value = ''
  triedSave.value = false
  clearDirty()
  showModal.value = true
}
function mayEditAccount(u) {
  if (u.business_id || u.owner_user_id) return u.role !== 'provider_admin' || isSuperAdmin.value
  return globalTeamAdmin.value && (!['super_admin','admin','country_admin'].includes(u.role) || isSuperAdmin.value)
}
function openAdminEdit(u) {
  if (!mayEditAccount(u)) return
  businessReview.value = false
  editing.value = u
  formError.value = ''
  adminForm.value = {
    business_name: u.business_name || '', business_types: normalizeBusinessTypes(u.business_types),
    full_name: u.full_name || '', email: u.email || '', role: u.role || 'staff',
    country_id: u.country_id || '', assigned_country_ids: [...(u.assigned_country_ids || (u.country_id && u.role === 'country_admin' ? [u.country_id] : []))], location_id: u.location_id || '',
    owner_user_id: u.owner_user_id || '', status: u.status || 'active',
    username: u.username || '', phone: u.phone || '', city_id: u.city_id || '',
    commission_rate_facility: u.commission_rate_facility ?? null,
    commission_rate_program:  u.commission_rate_program  ?? null,
    business_status: u.business_status || 'pending',
    description: u.description || '', license_number: u.license_number || '',
    platform_scope_all:!!u.platform_scope_all, assigned_city_ids:[...(u.assigned_city_ids||[])], assigned_business_ids:[...(u.assigned_business_ids||[])],
    custom_permissions: u.custom_permissions || {},
    assigned_location_ids: [...(u.assigned_location_ids || [])],
    assigned_listing_ids:  [...(u.assigned_listing_ids  || [])],
    assigned_program_ids:  [...(u.assigned_program_ids  || [])],
  }
  // Represent legacy unrestricted access with empty fields. New selections must
  // narrow access instead of being overridden by a hidden global flag.
  if (PLATFORM_ROLES.includes(u.role) && u.platform_scope_all && !adminAccessWarning.value) {
    adminForm.value.platform_scope_all = false
    for (const key of ['assigned_country_ids','assigned_city_ids','assigned_business_ids','assigned_location_ids']) adminForm.value[key] = []
  }
  triedSave.value = false
  clearDirty()
  showModal.value = true
  if (PROVIDER_ROLES.includes(u.role)||u.business_id) loadProviderOptions(u)
}
// Persist via Laravel /admin/users (Sanctum).
async function persistAdminUser(payload) {
  const body = {
    name: payload.full_name || payload.name,
    email: payload.email,
    role: payload.role,
    status: payload.status || 'active',
    phone: payload.phone || null,
    country_id: payload.country_id || null,
    ...(payload.assigned_country_ids !== undefined ? { assigned_country_ids: payload.assigned_country_ids } : {}),
    ...(!editing.value?.business_id ? {owner_user_id: payload.owner_user_id || null} : {}),
    ...(PLATFORM_ROLES.includes(payload.role) ? {platform_scope_all:!!payload.platform_scope_all,assigned_city_ids:payload.assigned_city_ids||[],assigned_business_ids:payload.assigned_business_ids||[]} : {}),
    custom_permissions: payload.custom_permissions || { grant:[], revoke:[] },
    // Which venues this person may manage. Scoped roles only: for an owner or a
    // platform role the picker is hidden, and sending [] would strip their access.
    ...(isScopedRole(payload.role)
      ? { assigned_location_ids: payload.assigned_location_ids || [], assigned_listing_ids: payload.assigned_listing_ids || [], assigned_program_ids: payload.assigned_program_ids || [] }
      : {}),
    ...(payload.business_name ? { business_name: payload.business_name } : {}),
    username: payload.username || null,
    business_types: payload.business_types || null,
  }
  if (payload.password) body.password = payload.password

  const selfEdit = editing.value && String(editing.value.id) === String(currentUser.value?.id)
  const changes = selfEdit ? { name: body.name, email: body.email, phone: body.phone } : body
  const res = editing.value
    ? await apiFetch(`/admin/users/${editing.value.id}`, { method: 'PUT', body: changes })
    : await apiFetch('/admin/users', { method: 'POST', body })

  if (!res.success) return { message: apiErr(res, 'Could not save user.') }
  return null
}

async function saveAdmin() {
  formError.value = ''
  triedSave.value = true
  if (newBusiness.value ? !isSuperAdmin.value : !inviteRoles.value.includes(adminForm.value.role)) {
    formError.value = "You don't have permission to assign that role."
    return
  }
  if (saving.value) return
  if (editing.value && (
    String(adminForm.value.owner_user_id || '') !== String(editing.value.owner_user_id || '') ||
    ((editing.value.business_id || editing.value.owner_user_id) && PLATFORM_ROLES.includes(adminForm.value.role))
  )) {
    formError.value='Business ownership and account moves require a reviewed assignment. Open the destination business and choose Assign platform account.'
    return
  }
  if (newBusiness.value && Object.keys(businessErrors.value).length) {
    formError.value = 'Complete the required business details.'
    businessReview.value = false
    return
  }
  if (newBusiness.value) {
    if(!businessReview.value || !businessApiReady.value) { formError.value='Review the business details before creating the account. If creation is unavailable, please try again later.'; return }
    saving.value=true
    const result=await financeRequest('/admin/businesses', {method:'POST',body:{business_name:adminForm.value.business_name.trim(),phone:normalizeBusinessPhone(adminForm.value.phone),username:adminForm.value.username.trim(),business_types:normalizeBusinessTypes(adminForm.value.business_types),country_id:adminForm.value.country_id || null,status:adminForm.value.status,owner_user_id:null,idempotency_key:businessRequestKey}})
    saving.value=false
    if(!result.ok || !result.data?.business?.id) {formError.value=result.message || 'The server did not confirm the business. Your draft is still here.';return}
    const createdId = result.data.business.id
    // No owner chosen: unchanged behaviour.
    if (!adminForm.value.assign_owner_user_id) {
      clearDirty();showModal.value=false;pushToast('Business created. Assign an owner whenever you’re ready.','success');await load();return
    }
    /*
     * Owner chosen: attach through the reviewed path. The business now EXISTS,
     * so every failure below says so — the admin must never be told the whole
     * thing failed and create a duplicate.
     */
    const owner = businessOwner.value
    saving.value = true
    const assigned = await assignOwnerToBusiness(createdId, adminForm.value.assign_owner_user_id, adminForm.value.assign_owner_role)
    saving.value = false
    clearDirty();showModal.value=false
    if (assigned.ok) {
      pushToast(`Business created and ${owner?.name || 'the account'} assigned as ${roleLabel(adminForm.value.assign_owner_role)}.`,'success')
    } else {
      // Deliberately a long-lived error toast: the business is real and the
      // admin has to know the owner step still needs doing.
      pushToast(`Business created, but the owner was not assigned — ${assigned.message} Open the business and use “Assign platform account”.`,'error')
    }
    await load(); await loadUserContext(); return
  }
  if (!adminForm.value.full_name.trim() || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(adminForm.value.email.trim())) {
    formError.value = 'Enter a name and a valid email address.'
    return
  }
  const isOwner    = adminForm.value.role === 'provider_admin'
  const isInternal = PLATFORM_ROLES.includes(adminForm.value.role)
  if (isOwner && !editing.value && !adminForm.value.username.trim()) {
    formError.value = 'Company Login Username is required.'
    return
  }
  const resolvedOwnerId = isOwner ? null : isInternal ? null : (adminForm.value.owner_user_id || currentOwnerUserId.value || null)
  let resolvedUsername = null
  if (isOwner) {
    resolvedUsername = editing.value ? undefined : adminForm.value.username.trim().toLowerCase().replace(/\s+/g, '')
  } else {
    resolvedUsername = editing.value ? undefined : null
  }
  let resolvedCountryId = adminForm.value.country_id || null
  if (isProviderScopedRole(adminForm.value.role) && resolvedOwnerId) {
    const owner = allUsers.value.find(u => String(u.id) === String(resolvedOwnerId))
    if (owner?.country_id) resolvedCountryId = owner.country_id
  }
  if (isOwner && !editing.value && !resolvedCountryId) {
    const j = jurisdictionCountryIds.value
    if (j && j.size) resolvedCountryId = [...j][0]
  }

  const payload = {
    full_name: adminForm.value.full_name.trim(),
    email: adminForm.value.email.trim().toLowerCase(),
    role: adminForm.value.role,
    country_id: resolvedCountryId,
    owner_user_id: resolvedOwnerId,
    status: adminForm.value.status,
    phone: isOwner ? adminForm.value.phone : (adminForm.value.phone || null),
    business_name: isOwner ? (adminForm.value.business_name || adminForm.value.full_name).trim() : null,
    business_types: isOwner ? normalizeBusinessTypes(adminForm.value.business_types) : null,
    // The venues ticked in the Access Scope picker. saveAdmin() builds this object
    // field by field, so anything not named here never reaches the request — which
    // is why a selection of two venues still submitted an empty list.
    assigned_location_ids: [...(adminForm.value.assigned_location_ids || [])],
    custom_permissions: adminForm.value.custom_permissions || { grant:[], revoke:[] },
  }
  if (resolvedUsername !== undefined) payload.username = resolvedUsername
  if (PLATFORM_ROLES.includes(adminForm.value.role)) {
    payload.platform_scope_all=adminForm.value.platform_scope_all
    payload.assigned_city_ids=[...(adminForm.value.assigned_city_ids||[])]
    payload.assigned_business_ids=[...(adminForm.value.assigned_business_ids||[])]
    payload.assigned_country_ids = [...(adminForm.value.assigned_country_ids || [])]
    payload.country_id = payload.assigned_country_ids.length ? Number(payload.assigned_country_ids[0]) : null
    if (adminForm.value.role === 'country_admin' && !payload.assigned_country_ids.length) { formError.value = 'Choose at least one country for a country admin.'; return }
  }
  saving.value = true
  const error = await persistAdminUser(payload)
  saving.value = false
  if (error) { formError.value = error.message; pushToast('Could not save user.', 'error'); return }
  clearDirty()
  logAudit({ action: editing.value ? AUDIT.UPDATED : AUDIT.CREATED, entity_type: 'admin_user', entity_id: editing.value?.id || payload.email, details: `${editing.value ? 'Updated' : 'Created'} ${roleLabelFn(adminForm.value.role)} ${payload.full_name || payload.email || ''}`.trim() })
  pushToast(editing.value ? 'Account updated; previous sign-ins have been revoked.' : isOwner ? 'Business created' : 'User created', 'success')
  showModal.value = false
  await load()
  await loadUserContext()
}
async function removeAdmin(user) {
  if (!user || !assignableRoles.value.includes(user.role)) {
    pushToast("You don't have the authority to delete this user.", 'error')
    return
  }
  const isBusinessMember = !!user.business_id || !!user.owner_user_id
  if (!(await askConfirm({
    title: isBusinessMember ? 'Remove team access?' : 'Delete user?',
    message: isBusinessMember ? 'They will lose business access and be signed out. Their customer account and booking history will stay.' : 'This account will be permanently deleted. This cannot be undone.',
    confirmText: isBusinessMember ? 'Remove access' : 'Delete',
  }))) return
  const res = await apiFetch(`/admin/users/${user.id}`, { method: 'DELETE' })
  if (!res.success) { pushToast(apiErr(res, 'Could not delete user.'), 'error'); return }
  pushToast(isBusinessMember ? 'Team access removed' : 'User deleted', 'success')
  load()
}

// ── My Team (provider view) ───────────────────────────────────────────────────
const team        = ref([])
const filterRole  = ref('')
const filterLoc   = ref('')
const teamForm    = ref(defaultTeamForm())
const teamStatus = ref('')
const providerOptionsLoading = ref(false)
const providerOptionsReady = ref(false)
const providerRoleIcons = {provider_admin:Crown,facility_admin:ShieldCheck,provider_supervisor:UsersRound,staff:User,provider_viewer:Eye}
const providerEditorRoles = computed(()=>[...new Set([...assignableRoles.value.filter(r=>PROVIDER_ROLES.includes(r)),...(editing.value&&['senior_employee','junior_employee','guard'].includes(editing.value.role)?[editing.value.role]:[])])])
async function loadProviderOptions(user) {
  const business=businesses.value.find(b=>String(b.id)===String(user.business_id)||String(b.owner_user_id)===String(user.owner_user_id||user.id))
  const id=user.business_id||business?.id
  providerOptionsReady.value=false;listings.value=[];programs.value=[]
  if(!id){formError.value='Business access settings could not be found.';return}
  providerOptionsLoading.value=true;formError.value=''
  try {
    const res=await apiFetch(`/admin/businesses/${id}/invitation-options`)
    if(!res.success)throw new Error(apiErr(res,'Could not load access choices.'))
    listings.value=res.data.listings||[];programs.value=res.data.programs||[];providerOptionsReady.value=true
  }catch(e){formError.value=e.message}finally{providerOptionsLoading.value=false}
}
watch(() => teamForm.value.role, role => { if (role === 'provider_admin') { teamForm.value.assigned_location_ids=[]; teamForm.value.custom_permissions={grant:[],revoke:[]}; if (!editing.value) teamForm.value.status='active' } })
watch(() => adminForm.value.role, role => { if (role === 'provider_admin' && editing.value) { adminForm.value.assigned_location_ids=[]; adminForm.value.custom_permissions={grant:[],revoke:[]} } })

// Provider staff tiers (everything below Owner) — drives the overview count cards.
const TEAM_ROLES = PROVIDER_ROLES.map(v => ({
  value: v, label: ROLE_INFO[v].label, desc: ROLE_INFO[v].tagline, color: ROLE_INFO[v].color, bg: ROLE_INFO[v].bg,
}))

function defaultTeamForm() {
  return {
    full_name: '', email: '', role: 'staff', location_id: '', phone: '', status: 'active',
    assigned_country_ids: [], custom_permissions: {}, assigned_location_ids: [], assigned_listing_ids: [], assigned_program_ids: [],
  }
}

// Scope options for the permission editor, limited to the relevant business.
// Super admin: the owner picked in the form. Provider: their own business.
const editorOwnerId = computed(() =>
  isPlatformSide.value ? (adminForm.value.owner_user_id || null) : currentOwnerUserId.value)
// Venues on offer in the scope picker, for the company currently selected.
//
// Two things this has to get right, both of which produced an empty list:
//   • "@bookboll" is the PLATFORM, and its option value is '' — Bookboll's own
//     venues are the ones no business owns (owner_user_id NULL). Returning []
//     for the empty owner hid all 15 of them.
//   • The <select> yields a STRING while the API sends a number, so a strict
//     === between them never matched even for a real business.
const editorLocations = computed(() => {
  if (!globalTeamAdmin.value) return locations.value

  const owner = editorOwnerId.value
  const businessId = editing.value?.business_id
  if (businessId) {
    const business = businesses.value.find(b => String(b.id) === String(businessId))
    const businessOwner = business?.scope_owner_user_id || business?.owner_user_id
    return locations.value.filter(l => String(l.business_id || '') === String(businessId) || (!l.business_id && businessOwner && String(l.owner_user_id) === String(businessOwner)))
  }
  if (!owner) return locations.value

  return locations.value.filter(l => String(l.owner_user_id ?? '') === String(owner))
})
const editorLocIdSet = computed(() => new Set(editorLocations.value.map(l => l.id)))
const editorListings = computed(() => listings.value.filter(l => editorLocIdSet.value.has(l.location_id)))
const editorPrograms = computed(() => programs.value.filter(p => !p.location_id || editorLocIdSet.value.has(p.location_id)))

const filteredTeam = computed(() => {
  let list = team.value
  if (teamStatus.value) list = list.filter(u=>u.status===teamStatus.value)
  if (filterRole.value) list = list.filter(u => u.role === filterRole.value)
  // "Location" = who has access to this venue: scoped members via their
  // assigned_location_ids (the Access Scope picker), legacy members via the old
  // single location_id, and members with NO scope at all (= whole business).
  if (filterLoc.value)  list = list.filter(u => {
    if (u.role === 'provider_admin') return true
    const ids = u.assigned_location_ids || []
    if (ids.length) return ids.some(id => String(id) === String(filterLoc.value))
    if (u.location_id) return String(u.location_id) === String(filterLoc.value)
    return true   // unscoped = access to every location, this one included
  })
  if (filterCountry.value.length || filterCity.value.length) list = list.filter(memberGeoMatch)
  const q = search.value.trim().toLowerCase()
  if (q) list = list.filter(u =>
    (u.full_name || '').toLowerCase().includes(q) ||
    (u.email || '').toLowerCase().includes(q)
  )
  return orderBusinessTeam(list)
})
const { page: teamPage, perPage: teamPerPage, totalPages: teamTotalPages, paginated: paginatedTeam, visiblePages: teamVisiblePages, goTo: teamGoTo } = usePagination(filteredTeam)

const countByRole = computed(() => {
  const counts = {}
  for (const r of TEAM_ROLES) counts[r.value] = team.value.filter(u => u.role === r.value).length
  return counts
})

function openTeamNew() {
  formError.value = ''
  editing.value = null
  teamForm.value = defaultTeamForm()
  if (!assignableRoles.value.includes(teamForm.value.role)) teamForm.value.role = assignableRoles.value[0] || ''
  if (providerVenueLimited.value) teamForm.value.assigned_location_ids = [...assignedLocationIds.value]
  teamForm.value.assigned_listing_ids=[...(currentUser.value?.assigned_listing_ids||[])]
  teamForm.value.assigned_program_ids=[...(currentUser.value?.assigned_program_ids||[])]
  triedSave.value = false
  clearDirty()
  showModal.value = true
}
function openTeamEdit(u) {
  formError.value = ''
  editing.value = u
  teamForm.value = {
    full_name: u.full_name || '', email: u.email || '', role: u.role || 'staff',
    location_id: u.location_id || '', phone: u.phone || '', status: u.status || 'active',
    custom_permissions: u.custom_permissions || {},
    assigned_location_ids: [...(u.assigned_location_ids || [])],
    assigned_listing_ids:  [...(u.assigned_listing_ids  || [])],
    assigned_program_ids:  [...(u.assigned_program_ids  || [])],
  }
  triedSave.value = false
  clearDirty()
  showModal.value = true
}
async function saveTeam() {
  triedSave.value = true
  formError.value = ''
  if (!teamForm.value.full_name?.trim() || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(teamForm.value.email?.trim() || '') || !teamForm.value.role) {
    formError.value = 'Enter a name and a valid email address, then choose a role.'; return
  }
  const selfEdit = editing.value && String(editing.value.id) === String(currentUser.value?.id)
  if (!selfEdit && providerVenueLimited.value && !teamForm.value.assigned_location_ids.length) {
    formError.value = 'Choose at least one venue within your access.'; return
  }
  saving.value = true
  const body = {
    name: teamForm.value.full_name.trim(),
    email: teamForm.value.email.trim().toLowerCase(),
    role: teamForm.value.role,
    phone: teamForm.value.phone || null,
    custom_permissions: teamForm.value.custom_permissions || { grant:[], revoke:[] },
    status: teamForm.value.status,
    // Venue pins, for the roles that are meant to be scoped. Omitted for the rest
    // so an unscoped role is never silently narrowed to nothing.
    ...(isScopedRole(teamForm.value.role)
      ? { assigned_location_ids: teamForm.value.assigned_location_ids || [], assigned_listing_ids: teamForm.value.assigned_listing_ids || [], assigned_program_ids: teamForm.value.assigned_program_ids || [] }
      : {}),
  }
  const changes = selfEdit ? { name: body.name, email: body.email, phone: body.phone } : body
  const res = editing.value
    ? await apiFetch(`/business/team/${editing.value.id}`, { method: 'PUT', body: changes })
    : await apiFetch('/business/team', { method: 'POST', body })
  saving.value = false
  if (!res.success) { formError.value = apiErr(res, 'Could not save team member. Your changes are still here.'); return }
  clearDirty()
  logAudit({ action: editing.value ? AUDIT.UPDATED : AUDIT.CREATED, entity_type: 'team_member', entity_id: editing.value?.id || body.email, details: `${editing.value ? 'Updated' : 'Added'} ${roleLabelFn(teamForm.value.role)} ${body.name || body.email || ''}`.trim() })
  pushToast(editing.value ? 'Team member updated' : 'Team member added', 'success')
  showModal.value = false
  load()
}
async function removeTeam(u) {
  const warning = ownerAccessWarning(u, team.value, currentUser.value?.id)
  if (warning) { pushToast(warning, 'info'); return }
  if (!(await askConfirm({
    title: 'Remove team member?',
    message: `${u.full_name || u.email} will be removed from your team and will lose access.`,
    confirmText: 'Remove',
  }))) return
  const res = await apiFetch(`/business/team/${u.id}`, { method: 'DELETE' })
  if (!res.success) { pushToast(apiErr(res, 'Could not remove team member.'), 'error'); return }
  pushToast('Team member removed', 'success')
  load()
}

// ── Load (Laravel Sanctum) ────────────────────────────────────────────────────
async function load() {
  loadingDirectory.value = true; loadError.value = ''
  try {
  if (!currentUser.value) return
  if (isPlatformSide.value) {
    const platformPage = teamView.value === 'platform'
    const empty = { data: {} }
    const [platformRes, staffRes, bizRes, countriesRes, referenceRes] = await Promise.all([
      platformPage ? allPages('/admin/users', 'users', { scope: 'platform' }) : empty,
      platformPage ? empty : allPages('/admin/users', 'users', { scope: 'provider_staff' }),
      allPages('/admin/businesses', 'businesses'),
      apiFetch('/admin/locations/countries'),
      apiFetch('/admin/reference-data'),
    ])
    const platformUsers = unwrapPage(platformRes.data?.users)
    const staffUsers = unwrapPage(staffRes.data?.users)
    // Include provider owners from businesses so groups/edit still resolve.
    const ownersFromBiz = unwrapPage(bizRes.data?.businesses).map(b => ({
      id: b.owner_user_id,
      full_name: b.owner?.full_name || b.owner?.name || b.full_name || b.business_name || b.name,
      email: b.owner?.email || b.email,
      role: 'provider_admin',
      is_primary_owner: true,
      status: b.owner?.status || b.owner_status || 'active',
      country_id: b.country_id,
      username: b.username,
      business_name: b.business_name || b.name,
      business_types: b.business_types || [],
      business_status: b.business_status || b.status,
      business_id: b.id,
      plan: b.plan || 'free',
      owner_user_id: null,
      last_login: b.owner?.last_login || b.owner?.last_login_at || b.last_login || null,
    })).filter(o => o.id)

    const byId = new Map()
    for (const u of [...platformUsers, ...staffUsers, ...ownersFromBiz]) {
      const existing = byId.get(String(u.id))
      byId.set(String(u.id), existing ? { ...u, ...existing } : u)
    }
    allUsers.value = [...byId.values()]
    businesses.value = unwrapPage(bizRes.data?.businesses)
    countries.value = countriesRes.data?.countries || []
    cities.value = referenceRes.data?.cities || []
    // The venue catalogue rides along with /admin/users. Without it the scope
    // picker rendered an empty list, so every assignment looked like "no venues"
    // and none could be made.
    locations.value = (platformRes.data?.venues || staffRes.data?.venues || [])
      .map(v => ({ ...v, owner_user_id: v.owner_user_id ?? null }))
    listings.value = []
    programs.value = []
    commissionRates.value = {}
  } else {
    const ownerId = currentOwnerUserId.value
    if (!ownerId && !currentUser.value?.business_id) return
    const teamRes = await apiFetch('/business/team')
    if (!teamRes.success) throw new Error(apiErr(teamRes, 'Could not load this business team.'))
    team.value = teamRes.data?.users || []
    // The owner's venues, for the scope picker.
    locations.value = (teamRes.data?.venues || [])
      .map(v => ({ ...v, owner_user_id: v.owner_user_id ?? ownerId }))
    listings.value = teamRes.data?.listings || []
    programs.value = teamRes.data?.programs || []
  }
  } catch (e) { loadError.value = e.message || 'The directory could not be loaded.' } finally { loadingDirectory.value = false }
}
onMounted(load)
watch(() => currentUser.value?.id, () => load())

// ── Grouped view helpers (super admin) ────────────────────────────────────────

const platformTeam = computed(() =>
  allUsers.value.filter(u => {
    const isPlatformMember = PLATFORM_ROLES.includes(u.role) || u.role === 'country_admin' ||
      (isProviderScopedRole(u.role) && !u.owner_user_id)
    return isPlatformMember && !u.business_id && !u.owner_user_id
  })
)

const providerGroups = computed(() => {
  return businesses.value
    .filter(b => b.owner_user_id ? businessInJurisdiction(b.owner_user_id) : isSuperAdmin.value || (
      !(actorRole.value === 'platform_staff' && jurisdictionLocationSet.value.size) &&
      (!jurisdictionCountryIds.value || [...jurisdictionCountryIds.value].some(id => String(id) === String(b.country_id)))
    ))
    .map(b => {
      const ownerRow = allUsers.value.find(u => String(u.id) === String(b.owner_user_id))
      const provider = {
        id: b.owner_user_id,
        is_primary_owner: true,
        owner_count: b.owner_count || 0, active_owner_count: b.active_owner_count || 0,
        scope_owner_user_id: b.scope_owner_user_id,
        role: 'provider_admin',
        full_name: ownerRow?.full_name || b.full_name || b.business_name || b.name,
        email: ownerRow?.email || b.email,
        username: b.username,
        business_name: b.business_name || b.name,
        phone: b.phone || '',
        contact: businessContactLinks(b.phone),
        business_types: b.business_types || [],
        business_status: b.business_status || b.status,
        business_id: b.id,
        created_at: b.created_at,
        brand_logo_url: b.brand_logo_url,
        listing_count: b.listing_count,
        venue_count: b.venue_count,
        venue_listing_count: b.venue_listing_count,
        membership_listing_count: b.membership_listing_count,
        cities: b.cities || [],
        plan_override_expires_on: b.plan_override_expires_on,
        country_id: b.country_id ?? ownerRow?.country_id,
        plan: b.plan || 'free',
        premium_since: b.premium_since || null,
        plan_override: b.plan_override, brand_subdomain: b.brand_subdomain, brand_enabled: b.brand_enabled, brand_custom_domain: b.brand_custom_domain,
        status: ownerRow?.status || b.owner_status || 'active',
        last_login: ownerRow?.last_login || ownerRow?.last_login_at || b.last_login,
      }
      return {
        provider,
        staff: businessTeam(provider, allUsers.value),
      }
    })
})

// Expand state for business groups — all collapsed by default
const expandedBusinesses = ref(new Set())

function toggleBusiness(id) {
  const s = new Set(expandedBusinesses.value)
  s.has(id) ? s.delete(id) : s.add(id)
  expandedBusinesses.value = s
}

// Matching people are shown on demand. Typing never opens every team panel.
const filteredPlatformTeam = computed(() => {
  const q = search.value.trim().toLowerCase()
  return platformTeam.value.filter(u =>
    accountMatch(u) && memberGeoMatch(u) && (!q ||
      (u.full_name || '').toLowerCase().includes(q) ||
      (u.email || '').toLowerCase().includes(q) ||
      roleLabel(u.role).toLowerCase().includes(q))
  )
})

const { page: platformPage, perPage: platformPerPage, totalPages: platformTotalPages, paginated: paginatedPlatform, visiblePages: platformVisiblePages, goTo: platformGoTo } = usePagination(filteredPlatformTeam)

function matchesBusinessLocation(provider) {
  const inSelection = (ids, id) => !ids.length || ids.some(item => String(item) === String(id))
  if (!filterCity.value.length && inSelection(filterCountry.value, provider.country_id)) return true
  return provider.cities.some(city =>
    inSelection(filterCity.value, city.id) && inSelection(filterCountry.value, city.country_id ?? provider.country_id))
}

const businessMatches = computed(() => {
  const q = search.value.trim().toLowerCase()
  const phone = /^[+\d\s().-]+$/.test(q) ? q.replace(/\D/g, '') : ''
  const memberFilters = directoryStatus.value || directoryRole.value || directoryLogin.value
  const contains = value => String(value ?? '').toLowerCase().includes(q)
  return providerGroups.value.filter(({provider: p, staff}) => {
    if (memberFilters && !staff.some(accountMatch)) return false
    if (!matchesBusinessLocation(p)) return false
    if (filterBizTypes.value.length) {
      const types = normalizeBusinessTypes(p.business_types)
      if (!filterBizTypes.value.some(t => types.includes(t))) return false
    }
    if (filterPlan.value && (filterPlan.value === 'premium') !== isPremiumPlan(p)) return false
    if (filterState.value && filterState.value !== (p.business_status === 'approved' ? 'active' : p.business_status)) return false
    if (!q) return true
    if ([p.business_name, p.username, '@'+p.username, countryName(p.country_id), ...p.cities.map(c => c.name)].some(contains)) return true
    if (phone && p.phone.replace(/\D/g, '').includes(phone)) return true
    return staff.some(u => accountMatch(u) && [u.full_name, u.email, roleLabel(u.role)].some(contains))
  })
})
const businessTabs = computed(() => [
  {key:'all', label:'All businesses', icon:Building2, matches:() => true},
  {key:'pending', label:'Pending review', icon:Clock3, matches:p => p.business_status === 'pending'},
  {key:'no_owner', label:'Needs owner', icon:UserRoundX, matches:p => !p.active_owner_count},
  {key:'no_phone', label:'Missing phone', icon:PhoneOff, matches:p => !p.contact},
].map(tab => ({...tab, count:businessMatches.value.filter(g => tab.matches(g.provider)).length})))
const filteredProviderGroups = computed(() => {
  const tab = businessTabs.value.find(t => t.key === businessQuickFilter.value)
  return businessMatches.value.filter(g => tab.matches(g.provider)).sort(({provider:a},{provider:b}) => {
    if (businessSort.value === 'newest') {
      return (Date.parse(b.created_at) || 0) - (Date.parse(a.created_at) || 0) || b.business_id - a.business_id
    }
    if (businessSort.value === 'listings' && a.listing_count !== b.listing_count) return (b.listing_count ?? -1) - (a.listing_count ?? -1)
    return (a.business_name || '').localeCompare(b.business_name || '', undefined, {numeric:true}) || a.business_id - b.business_id
  })
})
const { page: businessPage, perPage: businessPerPage, totalPages: businessTotalPages, paginated: paginatedBusinesses, visiblePages: businessVisiblePages, goTo: businessGoTo } = usePagination(filteredProviderGroups, [search, businessQuickFilter, businessSort, filterState, filterCountry, filterCity, filterPlan, filterBizTypes, directoryRole, directoryStatus, directoryLogin], 10)
const adminAccessWarning = computed(() => {
  const u = editing.value
  if (!u) return ''
  const members = providerGroups.value.find(g => String(g.provider.business_id) === String(u.business_id))?.staff || []
  return ownerAccessWarning(u, members, currentUser.value?.id)
})
const teamAccessWarning = computed(() => ownerAccessWarning(editing.value, team.value, currentUser.value?.id))
function clearBusinessFilters() {
  search.value = ''; filterState.value = ''; filterCountry.value = []; filterCity.value = []; filterBizTypes.value = []; filterPlan.value = ''; directoryStatus.value = ''; directoryRole.value = ''; directoryLogin.value = ''; businessQuickFilter.value = 'all'
}

// Open invite modal pre-filled with a company assignment
function openAddStaffFor(providerId) {
  editing.value = null
  adminForm.value = { ...defaultAdminForm(), role: 'facility_admin', owner_user_id: providerId }
  formError.value = ''
  triedSave.value = false
  clearDirty()
  showModal.value = true
}

// When a super admin picks a country for a NEW provider account,
// auto-fill both commission rates from that country's defaults.
// (Does nothing when editing an existing record — stored values take precedence.)
watch(
  () => adminForm.value.country_id,
  (countryId) => {
    if (adminForm.value.role !== 'provider_admin' || editing.value || !countryId) return
    const defaults = commissionRates.value[countryId]
    if (defaults) {
      adminForm.value.commission_rate_facility = defaults.facility
      adminForm.value.commission_rate_program  = defaults.program
    }
  }
)

// ── Helpers ───────────────────────────────────────────────────────────────────
const roleLabel  = (r) => roleLabelFn(r)
const roleBadge  = (r) => ({ super_admin: 'badge-error', country_admin: 'badge-warning', provider_admin: 'badge-info', facility_admin: 'badge-info', senior_employee: 'badge-warning', junior_employee: 'badge-neutral', guard: 'badge-neutral' }[r] || 'badge-neutral')
const roleInfo   = (r) => TEAM_ROLES.find(x => x.value === r) || { label: r, color: '#64748b', bg: '#f8fafc' }
const locName    = (id) => locations.value.find(l => l.id === id)?.name || '—'
// Human summary of a user's location scope (assigned_location_ids; empty = all).
function scopeSummary(u) {
  if (u?.role === 'provider_admin') return 'Whole business'
  const venues=u?.assigned_location_ids||[],listings=u?.assigned_listing_ids||[],programs=u?.assigned_program_ids||[]
  return [venues.length===1?locName(venues[0]):venues.length?venues.length+' venues':u?.location_id?locName(u.location_id):'All venues',listings.length?listings.length+' booking listings':null,programs.length?programs.length+' membership programs':null].filter(Boolean).join(' · ')
}

const countryName = (id) => countries.value.find(c => String(c.id) === String(id))?.name
const ownerTag   = (id) => { const o = allUsers.value.find(u => u.id === id); return o?.username ? `@${o.username}` : o?.full_name || '—' }

// What this person can actually reach, in the order the server resolves it
// (App\Support\AccessScope). Venue pins come FIRST: they are the narrowest and
// most specific answer, and reading past them reported "Global" for someone
// restricted to a single venue.
const GLOBAL_ROLES = ['super_admin', 'admin']
function refundAccessText(role, business) {
  if (business) return 'For refunds, contact the customer and arrange repayment offline. Only Bookboll can issue wallet credit or a card refund.'
  return GLOBAL_ROLES.includes(role)
    ? 'Stripe refunds require permission and are available only from Customer Wallets, within the assigned scope.'
    : role === 'platform_staff' ? 'Can issue Bookboll credit refunds. Stripe refunds are never available to Platform Staff.' : 'Read-only access. Refunds are not available.'
}
function scopeText(u) {
  if (u.role === 'super_admin' || u.platform_scope_all) return 'Entire platform'
  if (u.role === 'provider_admin') return u.username ? `@${u.username}` : '—'

  const pins = u.assigned_location_ids || []
  if (pins.length === 1) return locName(pins[0])
  if (pins.length > 1) return `${pins.length} venues`

  if (u.location_id) return locName(u.location_id)
  if (u.owner_user_id) return ownerTag(u.owner_user_id)
  if (u.assigned_country_ids?.length) return u.assigned_country_ids.map(countryName).filter(Boolean).join(', ') || `${u.assigned_country_ids.length} countries`
  if (u.assigned_city_ids?.length) return `${u.assigned_city_ids.length} cities`
  if (u.assigned_business_ids?.length) return `${u.assigned_business_ids.length} businesses`
  if (!PLATFORM_ROLES.includes(u.role) && u.country_id) return countryName(u.country_id)

  return PLATFORM_ROLES.includes(u.role) ? 'All locations' : 'No access'
}

const statusBadge = (s) => ({ approved: 'badge-success', active: 'badge-success', pending: 'badge-warning', rejected: 'badge-error', suspended: 'badge-error' }[s] || 'badge-neutral')

const isPremiumPlan = (p) => p?.plan === 'premium'
const timeAgo = (ts) => {
  if (!ts) return 'Never'
  const diff = Date.now() - new Date(ts).getTime()
  const mins = Math.floor(diff / 60000)
  if (mins < 60) return `${mins}m ago`
  const hrs = Math.floor(mins / 60)
  if (hrs < 24) return `${hrs}h ago`
  return `${Math.floor(hrs / 24)}d ago`
}

function avatarInitials(name) { return (name || '?').split(' ').map(s => s[0]).slice(0, 2).join('').toUpperCase() }
const avatarColors = ['#0891b2', '#059669', '#d97706', '#dc2626', '#7c3aed', '#db2777']
function avatarColor(id) {
  if (id == null || id === '') return avatarColors[0]
  // Laravel numeric ids + legacy UUID strings both work.
  const n = typeof id === 'number'
    ? id
    : parseInt(String(id).replace(/-/g, '').slice(0, 8), 16) || Number(id) || 0
  return avatarColors[Math.abs(n) % avatarColors.length]
}
</script>

<template>
  <div class="page admin-workspace team-workspace" :class="{'provider-directory': isPlatformSide && teamView === 'businesses'}">

    <!-- ── PLATFORM VIEW (Super / Country Admin / Platform Staff) ──────── -->
    <template v-if="isPlatformSide">
      <header class="directory-header" :class="{'page-header': teamView==='platform'}">
        <div>
          <h1 class="page-title">{{ teamView === 'platform' ? 'Platform team' : 'Provider businesses' }}</h1>
          <p v-if="teamView === 'platform'" class="page-subtitle">Manage Bookboll staff accounts, roles and access.</p>
        </div>
        <div class="workspace-actions">
          <button v-if="teamView==='businesses'" class="role-help" :aria-expanded="showGuide" aria-controls="role-guide" @click="showGuide=!showGuide"><ShieldCheck :size="16"/>Roles &amp; access</button>
          <button class="btn btn-secondary refresh-directory" aria-label="Refresh" title="Refresh" :disabled="loadingDirectory" @click="load"><RefreshCw :size="16" /><span v-if="teamView==='platform'">Refresh</span></button>
          <button v-if="teamView === 'platform' && globalTeamAdmin" class="btn btn-primary" @click="openAdminNew"><Plus :size="16" />Add platform account</button>
          <button v-if="teamView === 'businesses' && isSuperAdmin" class="btn btn-primary" @click="openBusinessNew"><Plus :size="16" />Add business</button>
        </div>
      </header>
      <p v-if="loadError" class="form-error" role="alert">{{ loadError }} <button class="btn btn-sm btn-secondary" @click="load">Retry</button></p>
      <div v-if="teamView==='platform'" class="platform-role-filters" aria-label="Filter by platform role"><button :aria-pressed="!directoryRole" @click="directoryRole=''" class="platform-role-filter"><UsersRound :size="19"/><span>All accounts</span><b>{{platformTeam.length}}</b></button><button v-for="r in PLATFORM_ROLES" :key="r" class="platform-role-filter" :aria-pressed="directoryRole===r" @click="directoryRole=directoryRole===r?'':r"><component :is="platformRoleIcons[r]||Shield" :size="19"/><span>{{roleLabel(r)}}</span><b>{{platformTeam.filter(u=>u.role===r).length}}</b></button></div>
      <details v-show="teamView==='platform' || showGuide" id="role-guide" class="team-role-guide" :open="showGuide"><summary v-if="teamView==='platform'"><Shield :size="16"/>Understand roles &amp; access</summary>
        <p>{{ teamView === 'platform' ? 'Platform accounts work for Bookboll. Country and venue assignments limit where they work.' : 'Business roles only work within their assigned business and venues. They never gain platform access.' }}</p>
        <dl v-if="teamView === 'platform'"><dt>Superadmin</dt><dd>Full platform control, account security and complimentary plans.</dd><dt>Platform Admin</dt><dd>Manages operations and lower roles within assigned scope. Cannot manage Admins or Superadmins. Stripe refunds are restricted to Customer wallets.</dd><dt>Viewer</dt><dd>Read-only operational records within assigned scope. No exports.</dd><dt>Data Room</dt><dd>Aggregate analytics only. No customer records or exports.</dd><dt>Platform staff</dt><dd>Day-to-day operations with assigned venues and permissions.</dd></dl>
        <dl v-else><dt>Owner</dt><dd>Runs the business and its team. A business can have several owners. At least one owner must stay active.</dd><dt>Manager / Supervisor</dt><dd>Manage operations within assigned venues; use Edit access to inspect exact permissions.</dd><dt>Staff / Viewer</dt><dd>Staff handle bookings and collections. Viewers can view permitted records.</dd></dl>
        <p>Use Edit access for venue assignments and advanced permissions. Deactivate an account to stop sign-in without deleting its history.</p>
        <p v-if="teamView === 'businesses'">Businesses arrange refunds directly with customers offline.</p>
      </details>
      <div v-if="teamView==='businesses'" class="business-tabs" role="group" aria-label="Business attention filters">
        <button v-for="tab in businessTabs" :key="tab.key" :class="tab.key" :aria-pressed="businessQuickFilter===tab.key"
          @click="businessQuickFilter=tab.key">
          <component :is="tab.icon" :size="16" aria-hidden="true" />{{ tab.label }} <b>{{ loadingDirectory ? '…' : tab.count }}</b>
        </button>
      </div>
      <!-- Search -->
      <FilterBar
        v-model:search="search"
        v-model:country="filterCountry"
        v-model:city="filterCity"
        :countries="countries"
        :cities="cities"
        :extra-count="(filterState ? 1 : 0) + (filterBizTypes.length ? 1 : 0) + (filterPlan ? 1 : 0) + (directoryStatus ? 1 : 0) + (directoryRole ? 1 : 0) + (directoryLogin ? 1 : 0)"
        :search-placeholder="teamView === 'platform' ? 'Search name, email or role…' : 'Business, city or contact…'"
        @clear="filterState=''; businessQuickFilter = 'all'; filterBizTypes = []; filterPlan = ''; directoryStatus = ''; directoryRole = ''; directoryLogin = ''"
      >
        <template v-if="teamView==='businesses'" #actions>
          <label class="directory-sort"><ArrowDownWideNarrow :size="16" aria-hidden="true" />
            <select v-model="businessSort" aria-label="Sort businesses">
              <option value="name">Name A–Z</option><option value="newest">Newest first</option><option value="listings">Most listings</option>
            </select>
          </label>
        </template>
        <div class="lf-selects">
          <div v-if="teamView==='businesses'" class="lf-field">
            <label for="business-state">Business status</label>
            <select id="business-state" v-model="filterState" class="lf-select">
              <option value="">All businesses</option><option value="active">Active</option><option value="pending">Pending review</option>
              <option value="suspended">Suspended</option><option value="rejected">Not approved</option>
            </select>
          </div>
          <div class="lf-field"><label for="account-state">Account status</label><select id="account-state" v-model="directoryStatus" class="lf-select"><option value="">All statuses</option><option value="active">Active</option><option value="inactive">Inactive</option><option value="blocked">Blocked</option></select></div>
          <div class="lf-field"><label for="directory-role">Role</label><select id="directory-role" v-model="directoryRole" class="lf-select"><option value="">All roles</option><option v-for="r in directoryRoles" :key="r" :value="r">{{ roleLabel(r) }}</option></select></div>
          <div class="lf-field"><label for="sign-in-filter">Sign-in activity</label><select id="sign-in-filter" v-model="directoryLogin" class="lf-select"><option value="">Everyone</option><option value="never">Never signed in</option><option value="used">Has signed in</option></select></div>
          <div v-if="teamView==='businesses'" class="lf-field"><label>Business type</label>
            <MultiSelect v-model="filterBizTypes" :options="bizTypeOptions" placeholder="All types" />
          </div>
          <div v-if="teamView==='businesses'" class="lf-field"><label for="business-plan">Plan</label>
            <select id="business-plan" v-model="filterPlan" class="lf-select">
              <option value="">All plans</option>
              <option value="premium">Premium</option>
              <option value="free">Free</option>
            </select>
          </div>
        </div>
      </FilterBar>


      <!-- ── Platform Team ───────────────────────────────────────────── -->
      <div v-if="teamView === 'platform'" class="section-block">
        <p class="directory-results" role="status">{{ loadingDirectory ? 'Loading platform accounts…' : filteredPlatformTeam.length + ' of ' + platformTeam.length + ' accounts' }}</p>
        <div class="card" style="padding:0;overflow:hidden;">
          <div class="table-wrap">
            <table class="platform-directory">
              <thead>
                <tr><th>Account</th><th>Role</th><th>Scope</th><th>Status</th><th>Last Login</th><th></th></tr>
              </thead>
              <tbody>
                <tr v-for="u in paginatedPlatform" :key="u.id">
                  <td>
                    <div class="cell-main">
                      <div class="avatar-sm" :style="`background:${avatarColor(u.id)}`">{{ avatarInitials(u.full_name) }}</div>
                      <div class="account-identity"><strong>{{ u.full_name }}</strong><small>{{ u.email }}</small></div>
                    </div>
                  </td>
                  <td data-label="Role"><span class="badge platform-role-badge" :class="roleBadge(u.role)"><component :is="platformRoleIcons[u.role]||Shield" :size="14" />{{ roleLabel(u.role) }}</span></td>
                  <td data-label="Scope" style="color:var(--text-muted);">{{ scopeText(u) }}</td>
                  <td data-label="Status"><span class="badge" :class="u.status==='active'?'badge-success':'badge-neutral'">{{ u.status }}</span></td>
                  <td data-label="Last login" style="color:var(--text-muted);">{{ timeAgo(u.last_login) }}</td>
                  <td><div v-if="mayEditAccount(u)" class="row-actions"><button class="btn btn-sm btn-secondary" @click="openAdminEdit(u)"><Edit2 :size="14" />Edit access</button><button v-if="isSuperAdmin && String(u.id)!==String(currentUser?.id)" class="btn btn-sm btn-secondary" @click="securityAccount=u"><KeyRound :size="14" />Account security</button><button v-if="String(u.id)!==String(currentUser?.id)" class="btn-icon danger" :aria-label="'Delete account for ' + u.full_name" @click="removeAdmin(u)"><Trash2 :size="15" /></button></div></td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>
      </div>

      <PaginationBar v-if="teamView === 'platform' && filteredPlatformTeam.length" :page="platformPage" :per-page="platformPerPage" :total="filteredPlatformTeam.length" :total-pages="platformTotalPages" :visible-pages="platformVisiblePages" @goTo="platformGoTo" @update:perPage="platformPerPage = $event" />
      <div v-if="teamView === 'platform' && !filteredPlatformTeam.length && !loadingDirectory && !loadError" class="workspace-empty">No team members match your search.</div>
      <!-- Provider business directory -->
      <section v-if="teamView === 'businesses'" class="section-block" :aria-busy="loadingDirectory">
        <p class="directory-results" role="status" :class="{'count-only': filteredProviderGroups.length === providerGroups.length}">
          {{ loadingDirectory ? 'Loading businesses…' : filteredProviderGroups.length + ' of ' + providerGroups.length + ' businesses' }}
        </p>
        <div v-if="loadingDirectory && !providerGroups.length" class="directory-loading"><RefreshCw :size="22" /><span>Loading your directory…</span></div>
        <div v-else-if="!filteredProviderGroups.length && !loadError" class="workspace-empty"><strong>No businesses match these filters.</strong><p>Try another name or clear your filters.</p><button class="btn btn-secondary" @click="clearBusinessFilters">Clear filters</button></div>
        <div v-if="paginatedBusinesses.length" class="business-list">
          <div class="business-columns" aria-hidden="true">
            <span>Business</span><span>Location</span><span>Listings</span><span>Team</span><span>Joined</span><span>Status &amp; plan</span><span>Actions</span>
          </div>
          <BusinessTeamCard v-for="g in paginatedBusinesses" :key="g.provider.business_id" :group="g" :expanded="expandedBusinesses.has(g.provider.business_id)" :superadmin="isSuperAdmin" :current-user-id="currentUser?.id" :website="g.provider.brand_subdomain || g.provider.username ? websiteLink(g.provider) : ''" :country="countryName(g.provider.country_id)" :premium="isPremiumPlan(g.provider)" :scope-label="scopeSummary" :last-seen="timeAgo"
          @toggle="toggleBusiness(g.provider.business_id)" @support="supportBusiness=g.provider" @invite="inviteBusiness=g.provider" @assign="assignmentBusiness=g.provider" @edit="openAdminEdit" @security="securityAccount=$event" @remove="removeAdmin" @plan="planBusiness=g.provider" @fees="feeBusiness=g.provider" @contact="contactBusiness=g.provider" @copy-website="copyWebsite(g.provider)" @copy-phone="copyBusinessPhone(g.provider.phone)" />
        </div>
        <PaginationBar v-if="filteredProviderGroups.length" :page="businessPage" :per-page="businessPerPage" :total="filteredProviderGroups.length" :total-pages="businessTotalPages" :visible-pages="businessVisiblePages" @goTo="businessGoTo" @update:perPage="businessPerPage=$event" />
      </section>

      <AccountSecurity v-if="securityAccount && isSuperAdmin" :account="securityAccount" @close="securityAccount=null" @saved="load" />
      <BusinessFeeManagement v-if="feeBusiness && isSuperAdmin" :business="feeBusiness" @close="feeBusiness=null" @saved="load" />
      <BusinessPlanManagement v-if="planBusiness && isSuperAdmin" :business="planBusiness" @close="planBusiness=null" @saved="load" />
      <BusinessContact v-if="contactBusiness && isSuperAdmin" :business="contactBusiness" :default-iso="contactCountryIso(contactBusiness)" @close="contactBusiness=null" @saved="load" />
      <BusinessSetup v-if="showBusinessSetup" :countries="countries.filter(c => !jurisdictionCountryIds || jurisdictionCountryIds.has(c.id) || jurisdictionCountryIds.has(String(c.id)))" @close="showBusinessSetup=false" @created="createdBusiness" @invite="inviteBusiness=$event" @assign="assignNewBusiness" />
      <BusinessInvite v-if="inviteBusiness" :business="inviteBusiness" @close="inviteBusiness=null" @saved="load" />
      <BusinessSupportDialog v-if="supportBusiness && isSuperAdmin" :business="supportBusiness" @close="supportBusiness=null" />
      <BusinessAssignment v-if="assignmentBusiness" :business="assignmentBusiness" @close="assignmentBusiness=null" @assigned="assignmentSaved"/>
      <!-- Admin modal -->
      <PlatformAccessEditor v-if="showModal && PLATFORM_ROLES.includes(adminForm.role) && !adminForm.owner_user_id && !editing?.business_id" :model-value="adminForm" @update:model-value="adminForm=$event;markDirty()" :editing="editing" :roles="inviteRoles" :countries="countries" :cities="cities" :businesses="businesses" :locations="editorLocations" :actor-caps="effectiveCaps(actorRole,currentUser?.custom_permissions)" :warning="adminAccessWarning" :error="formError" :saving="saving" @close="requestCloseTeamModal" @save="saveAdmin"/>
      <ProviderAccessEditor v-else-if="showModal && editing && (PROVIDER_ROLES.includes(adminForm.role)||editing.business_id)" :model-value="adminForm" @update:model-value="adminForm=$event;markDirty()" :editing="editing" :roles="inviteRoles" :locations="editorLocations" :listings="editorListings" :programs="editorPrograms" :actor-caps="effectiveCaps(actorRole,currentUser?.custom_permissions)" :business-name="editing.business_name||businesses.find(b=>String(b.id)===String(editing.business_id))?.name||'Business team'" :warning="adminAccessWarning" :error="formError" :saving="saving" :loading="providerOptionsLoading||!providerOptionsReady" @retry="loadProviderOptions(editing)" @close="requestCloseTeamModal" @save="saveAdmin"/>
      <div v-else-if="showModal" class="modal-backdrop" @click.self="requestCloseTeamModal">
        <div class="modal team-dialog" v-dialog="requestCloseTeamModal" @input="markDirty" @change="markDirty">
          <div class="modal-header">
            <div class="modal-title">{{ newBusiness ? (businessReview ? 'Review new business' : 'Add business') : editing ? 'Edit account access' : 'Add platform account' }}</div>
            <button class="btn-icon" @click="requestCloseTeamModal" aria-label="Close"><X :size="18" /></button>
          </div>
          <div class="modal-body">
            <div v-if="newBusiness && businessReview" class="business-review">
              <Building2 :size="28" /><h3>{{ adminForm.business_name }}</h3><p>@{{ adminForm.username }}</p>
              <dl>
                <dt>Owner</dt>
                <dd v-if="businessOwner">{{ businessOwner.name }}<br /><span class="biz-review-sub">{{ businessOwner.email }} · {{ roleLabel(adminForm.assign_owner_role) }}</span></dd>
                <dd v-else>Assign later</dd>
                <dt>Business type</dt><dd>{{ adminForm.business_types.map(businessTypeLabel).join(', ') }}</dd>
                <dt>Country</dt><dd>{{ countryName(adminForm.country_id) || 'Not specified' }}</dd>
              </dl>
              <p v-if="!businessOwner" class="workspace-note">This creates the business without a login or owner account. Assign an existing platform account as owner or staff afterwards.</p>
              <template v-else>
                <p class="workspace-note">The business is created first, then this account is moved into it. The move is reviewed by the server and can be refused — if it is, the business still exists and you can assign someone from its card.</p>
                <label class="biz-owner-ack">
                  <input type="checkbox" v-model="businessOwnerAck" />
                  <span>I confirm {{ businessOwner.name }} should leave the platform team and become {{ roleLabel(adminForm.assign_owner_role) }} of this business.</span>
                </label>
              </template>
            </div>
            <template v-else>
            <p v-if="newBusiness" class="workspace-note">Create the business now. You can assign an owner and other roles from the platform team later.</p>
            <div v-if="!newBusiness" class="tm-section-title">Profile</div>
            <div v-if="!newBusiness" class="grid grid-2">
              <div class="form-group"><label class="form-label" for="team-name">{{ adminForm.role === 'provider_admin' ? 'Owner’s full name' : 'Full name' }} *</label><input id="team-name" v-model="adminForm.full_name" :aria-invalid="triedSave && !adminForm.full_name.trim()" autocomplete="name" /><small v-if="triedSave && !adminForm.full_name.trim()" class="form-error">Enter a full name.</small></div>
              <div class="form-group"><label class="form-label" for="team-email">Email *</label><input id="team-email" v-model="adminForm.email" type="email" :aria-invalid="triedSave && !!businessErrors.email" autocomplete="email" /><small v-if="triedSave && businessErrors.email" class="form-error">{{ businessErrors.email }}</small></div>
            </div>
            <p v-if="!editing && !newBusiness" class="workspace-note">New team members set their password through an invitation email. Existing accounts keep their password.</p><div v-if="!newBusiness" class="tm-section-title">Role &amp; access</div>
            <div v-if="!newBusiness" class="form-group"><label class="form-label">Role</label>
              <RoleSelect v-model="adminForm.role" :roles="inviteRoles" :disabled="!!adminAccessWarning" inline />
              <p v-if="adminAccessWarning" class="access-guidance">{{ adminAccessWarning }}</p>
            </div>
            <div v-if="adminForm.role === 'provider_admin'" class="inline-business">
              <div class="inline-business-header"><Building2 :size="14" />Business details</div>
              <div class="form-group"><label for="team-business" class="form-label">Business name *</label><input id="team-business" v-model="adminForm.business_name" :aria-invalid="triedSave && !!businessErrors.business_name" /><small v-if="triedSave && businessErrors.business_name" class="form-error">{{ businessErrors.business_name }}</small></div>
              <div class="form-group"><label class="form-label" for="legacy-business-phone">Business phone number *</label><BusinessPhoneInput v-model="adminForm.phone" input-id="legacy-business-phone" :invalid="triedSave && !!businessErrors.phone" /></div>
              <fieldset class="business-type-picker"><legend>Business type *</legend><label v-for="t in BUSINESS_TYPES" :key="t.key"><input type="checkbox" v-model="adminForm.business_types" :value="t.key" />{{ t.label }}</label><small v-if="triedSave && businessErrors.business_types" class="form-error">{{ businessErrors.business_types }}</small></fieldset>
              <div class="form-group">
                <label class="form-label">Company Login Username <span class="required">*</span></label>
                <div class="username-input-wrap">
                  <span class="username-prefix"><AtSign :size="14" /></span>
                  <input aria-label="Company login username" v-model="adminForm.username" @input="adminForm.username = adminForm.username.toLowerCase().replace(/\s/g, '')" :readonly="!!editing" :class="{ 'input-locked': !!editing, 'input-invalid': triedSave && !editing && !adminForm.username.trim() }" placeholder="e.g. dsc" style="padding-left:34px;" />
                </div>
                <div v-if="editing" class="field-hint">Username is locked after creation.</div>
              </div>
              <small v-if="triedSave && newBusiness && businessErrors.username" class="form-error">{{ businessErrors.username }}</small>
              <div class="form-group"><label for="business-country" class="form-label">Country (optional)</label><select id="business-country" v-model="adminForm.country_id"><option value="">Select country</option><option v-for="c in countries.filter(c => !jurisdictionCountryIds || jurisdictionCountryIds.has(c.id) || jurisdictionCountryIds.has(String(c.id)))" :key="c.id" :value="c.id">{{ c.name }}</option></select></div>
              <div class="biz-country-note">
                <Info :size="13" />
                <span>This business can operate in any country. Its countries &amp; currencies are set automatically from the locations it adds — a wallet is created per country.</span>
              </div>
              <!-- Optional owner: an EXISTING platform account. Left empty, the
                   business is created unclaimed exactly as before. -->
              <div v-if="newBusiness" class="biz-owner">
                <div class="inline-business-header"><UsersRound :size="14" />Owner (optional)</div>
                <p v-if="businessOwnerNotice" class="field-hint biz-owner-notice">{{ businessOwnerNotice }}</p>
                <template v-else>
                  <p class="field-hint biz-owner-lead">Pick a colleague from the platform team, or leave this empty and assign someone later.</p>
                  <AccountPicker
                    v-model="adminForm.assign_owner_user_id"
                    :candidates="businessOwnerCandidates"
                    :loading="businessOwnerLoading"
                    empty-text="No eligible accounts — everyone on the platform team is already in a business."
                    @search="loadBusinessOwnerCandidates"
                  />
                  <div v-if="adminForm.assign_owner_user_id" class="form-group biz-owner-role">
                    <label class="form-label" for="biz-owner-role">Business role *</label>
                    <select id="biz-owner-role" v-model="adminForm.assign_owner_role">
                      <option v-for="r in businessOwnerRoles" :key="r" :value="r">{{ roleLabel(r) }}</option>
                    </select>
                  </div>
                  <p v-if="adminForm.assign_owner_user_id" class="field-hint biz-owner-warn">
                    <Info :size="13" />
                    <span>This moves the account into the business: it leaves the platform team and its existing sessions are refreshed. You’ll confirm on the next step.</span>
                  </p>
                </template>
              </div>
              <p class="field-hint">Commission is configured in Countries &amp; Cities. This account starts on the Free plan.</p>
            </div>
            <div v-else-if="isProviderScopedRole(adminForm.role)" class="grid grid-2 tm-company-row">
              <div class="form-group">
                <label class="form-label" for="team-company">Company</label>
                <p v-if="editing?.business_id" class="workspace-note">{{ editing.business_name || businesses.find(b => String(b.id)===String(editing.business_id))?.name }}</p><select v-else id="team-company" v-model="adminForm.owner_user_id" :disabled="!!editing">
                  <option value="">@bookboll</option>
                  <option v-for="b in businessOwners" :key="b.id" :value="b.id">@{{ b.username || b.full_name }}</option>
                </select>
                <div class="field-hint">The business this person works for. Existing accounts change business through a reviewed assignment.</div>
              </div>
              <div class="form-group">
                <label class="form-label" for="team-status">Status</label>
                <select id="team-status" v-model="adminForm.status" :disabled="!!adminAccessWarning"><option value="active">Active</option><option value="inactive">Inactive</option></select>
                <div class="field-hint">Inactive users can’t sign in.</div>
              </div>
            </div>
            <!--
              Country field — only super_admin and country_admin need to select a country explicitly.
              Provider-scoped roles (facility_admin, senior_employee, junior_employee, guard, staff)
              inherit country_id from their assigned provider at save time — no manual selection needed.
              Provider admins set their country in the Company details section above.
            -->
            <section v-if="PLATFORM_ROLES.includes(adminForm.role) && adminForm.role!=='super_admin' && !adminAccessWarning">
              <div>
                <div class="form-group"><label class="form-label">Countries</label><MultiSelect v-model="adminForm.assigned_country_ids" :options="countries.map(c=>({value:c.id,label:c.name}))" placeholder="Choose countries" /></div>
                <div class="form-group"><label class="form-label">Cities</label><MultiSelect v-model="adminForm.assigned_city_ids" :options="cities.filter(c=>!adminForm.assigned_country_ids.length || adminForm.assigned_country_ids.includes(Number(c.country_id))).map(c=>({value:c.id,label:c.name}))" placeholder="Narrow to cities" /></div>
                <div class="form-group"><label class="form-label">Businesses</label><MultiSelect v-model="adminForm.assigned_business_ids" :options="businesses.map(b=>({value:Number(b.id),label:b.name || b.business_name}))" placeholder="Narrow to businesses" /></div>
                <p class="field-hint">Selected countries, cities, businesses and venues narrow access together. With no assignment, all locations are accessible within the role’s permissions.</p>
              </div>
            </section>
            <div class="grid grid-2" v-if="['super_admin'].includes(adminForm.role)">
              <div class="form-group"><label class="form-label">Country</label>
                <select v-model="adminForm.country_id"><option value="">—</option><option v-for="c in countries" :key="c.id" :value="c.id">{{ c.name }}</option></select>
              </div>
              <div class="form-group"><label class="form-label">Status</label>
                <select v-model="adminForm.status" :disabled="!!adminAccessWarning"><option>active</option><option>inactive</option></select>
              </div>
            </div>
            <!-- Status for provider_admin (provider-scoped roles show it next to Company) -->
            <div class="form-group" v-else-if="!isProviderScopedRole(adminForm.role)">
              <label class="form-label">Status</label>
              <select v-model="adminForm.status" :disabled="!!adminAccessWarning"><option>active</option><option>inactive</option></select>
            </div>
            <p v-if="!newBusiness" class="refund-access"><strong>Online refunds</strong>{{ refundAccessText(adminForm.role, !!editing?.business_id || !!adminForm.owner_user_id) }}</p>
            <!-- Per-user permissions + location/listing/program scope -->
            <div v-if="isScopedRole(adminForm.role) && !adminAccessWarning" class="perm-editor-wrap">
              <PermissionScopeEditor
                :role="adminForm.role"
                :editable-capabilities="effectiveCaps(actorRole, currentUser?.custom_permissions)"
                :platform-scope="!adminForm.owner_user_id && !editing?.business_id"
                v-model:permissions="adminForm.custom_permissions"
                v-model:locationIds="adminForm.assigned_location_ids"
                v-model:listingIds="adminForm.assigned_listing_ids"
                v-model:programIds="adminForm.assigned_program_ids"
                :available-locations="editorLocations"
                :available-listings="editorListings"
                :available-programs="editorPrograms"
              />
            </div>
            </template>
            <div v-if="formError" class="form-error" role="alert">{{ formError }}</div>
          </div>
          <div class="modal-footer">
            <button class="btn btn-secondary" @click="requestCloseTeamModal">Cancel</button>
            <button v-if="newBusiness && businessReview" class="btn btn-secondary" :disabled="saving" @click="businessReview = false">Back to details</button>
            <button v-if="newBusiness && !businessReview" class="btn btn-primary" @click="reviewBusiness">Review business</button>
            <button v-else class="btn btn-primary" :disabled="saving || (newBusiness && (!businessApiReady || businessCapabilityLoading || (!!adminForm.assign_owner_user_id && !businessOwnerAck)))" @click="saveAdmin">{{ saving ? 'Saving…' : newBusiness ? (businessOwner ? 'Create business & assign owner' : 'Create business') : 'Save changes' }}</button>
          </div>
        </div>
      </div>
    </template>

    <!-- ── PROVIDER VIEW ─────────────────────────────────────────────── -->
    <template v-else>
      <div class="page-header">
        <div>
          <h1 class="page-title">My team</h1>
          <div class="page-subtitle">Manage who works in your business and what they can access.</div>
        </div>
        <button class="btn btn-primary" :disabled="loadingDirectory||!!loadError" @click="openTeamNew"><Plus :size="15" />{{ actorRole === 'provider_admin' ? 'Add owner or staff' : 'Add team member' }}</button>
      </div>

      <p v-if="loadError" class="form-error" role="alert">{{ loadError }} <button class="btn btn-sm btn-secondary" @click="load">Retry</button></p>
      <p v-if="loadingDirectory" class="directory-results" role="status">Loading your team…</p>
      <div class="directory-quick-filters provider-role-filters" aria-label="Filter team by role">
        <button :aria-pressed="!filterRole" @click="filterRole=''"><UsersRound :size="17"/>All members <b>{{ team.length }}</b></button>
        <button v-for="r in TEAM_ROLES" :key="r.value" :aria-pressed="filterRole===r.value" @click="filterRole=r.value"><component :is="providerRoleIcons[r.value]" :size="17"/>{{ r.label }} <b>{{ countByRole[r.value] }}</b></button>
      </div>

      <details class="team-role-guide provider-guide"><summary><ShieldCheck :size="17"/>Understand roles & access<ChevronDown :size="16"/></summary><div class="provider-guide-grid"><div v-for="r in TEAM_ROLES" :key="r.value"><component :is="providerRoleIcons[r.value]" :size="20"/><strong>{{r.label}}</strong><p>{{r.desc}}</p></div></div><p>Empty scope means the whole business. Only Bookboll can issue dashboard refunds. Owners manage bank settings.</p></details>
      <!-- Toolbar -->
      <FilterBar
        v-model:search="search"
        v-model:country="filterCountry"
        v-model:city="filterCity"
        :countries="countries"
        :cities="cities"
        :extra-count="(filterRole ? 1 : 0) + (filterLoc ? 1 : 0) + (teamStatus ? 1 : 0)"
        search-placeholder="Search by name or email..."
        @clear="filterRole = ''; filterLoc = ''; teamStatus = ''"
      >
        <div class="lf-selects"><div class="lf-field"><label>Status</label><select class="filter-select" v-model="teamStatus"><option value="">All statuses</option><option value="active">Active</option><option value="inactive">Inactive</option></select></div>
          <div class="lf-field"><label>Role</label>
            <select class="filter-select" v-model="filterRole">
              <option value="">All roles</option>
              <option v-for="r in TEAM_ROLES" :key="r.value" :value="r.value">{{ r.label }}</option>
            </select>
          </div>
          <div class="lf-field"><label>Location</label>
            <select class="filter-select" v-model="filterLoc">
              <option value="">All locations</option>
              <option v-for="l in locations" :key="l.id" :value="l.id">{{ l.name }}</option>
            </select>
          </div>
        </div>
      </FilterBar>

      <!-- Empty state -->
      <div v-if="!team.length && !loadingDirectory && !loadError" class="team-empty">
        <Users :size="36" style="opacity:0.25" />
        <div class="team-empty-title">No team members yet</div>
        <div class="team-empty-sub">Invite co-owners, managers or staff and choose what each person can access.</div>
        <button class="btn btn-primary" @click="openTeamNew"><Plus :size="14" />Invite your first member</button>
      </div>

      <template v-else-if="team.length">
        <div v-if="filteredTeam.length" class="team-grid">
          <div v-for="u in paginatedTeam" :key="u.id" class="team-card">
            <div class="team-card-header">
              <div class="team-avatar" :style="`background:${avatarColor(u.id)}`">{{ avatarInitials(u.full_name) }}</div>
              <div class="team-card-info">
                <div class="team-name">{{ u.full_name || '—' }}</div>
                <div class="team-email">{{ u.email }}</div>
              </div>
              <div class="team-card-menu">
                <button v-if="assignableRoles.includes(u.role) || (['senior_employee','junior_employee','guard'].includes(u.role) && ['provider_admin','facility_admin'].includes(actorRole))" class="btn-icon" @click="openTeamEdit(u)" :aria-label="'Edit access for ' + u.full_name" title="Edit access"><Edit2 :size="15" /><span>Edit access</span></button>
                <button v-if="String(u.id)!==String(currentUser?.id) && (assignableRoles.includes(u.role) || (['senior_employee','junior_employee','guard'].includes(u.role) && ['provider_admin','facility_admin'].includes(actorRole)))" class="btn-icon danger" :disabled="!!ownerAccessWarning(u, team, currentUser?.id)" @click="removeTeam(u)" :aria-label="'Remove access for ' + u.full_name"  :title="ownerAccessWarning(u, team, currentUser?.id) || 'Remove team access'"><Trash2 :size="15" /></button>
              </div>
            </div>
            <div class="team-card-body">
              <span class="role-pill" :data-role="u.role">
                <component :is="providerRoleIcons[u.role]||User" :size="14"/>
                {{ roleInfo(u.role).label }}
              </span>
              <span v-if="(u.custom_permissions?.grant?.length||0)+(u.custom_permissions?.revoke?.length||0)" class="provider-custom">Custom permissions</span><span v-if="String(u.id)===String(currentUser?.id)" class="primary-owner-label">You</span><span v-if="u.is_primary_owner" class="primary-owner-label">Primary contact</span><span v-if="u.status !== 'active'" class="status-pill status-inactive">Inactive</span>
            </div>
            <div class="team-card-footer">
              <div class="team-meta"><MapPin :size="12" /><span>{{ scopeSummary(u) }}</span></div>
              <div v-if="u.phone" class="team-meta"><span>{{ u.phone }}</span></div>
            </div>
          </div>
        </div>
        <div v-else class="card empty" style="text-align:center;padding:32px;">No team members match your filters.</div>
        <PaginationBar v-if="filteredTeam.length > 0" :page="teamPage" :perPage="teamPerPage" :totalPages="teamTotalPages" :total="filteredTeam.length" :visiblePages="teamVisiblePages" @update:perPage="teamPerPage=$event" @goTo="teamGoTo" />
      </template>

      <ProviderAccessEditor v-if="showModal" :model-value="teamForm" @update:model-value="teamForm=$event;markDirty()" :editing="editing" :roles="providerEditorRoles" :locations="editorLocations" :listings="editorListings" :programs="editorPrograms" :actor-caps="effectiveCaps(actorRole,currentUser?.custom_permissions)" :allow-whole-business="!providerVenueLimited" :required-listing-ids="currentUser?.assigned_listing_ids||[]" :required-program-ids="currentUser?.assigned_program_ids||[]" :business-name="currentUser?.business_name||'Your business team'" :warning="teamAccessWarning" :error="formError" :saving="saving" @close="requestCloseTeamModal" @save="saveTeam"/>
    </template>

  </div>
</template>

<style scoped>
.provider-directory {
  container: directory / inline-size;
  --dir-grid: minmax(180px,2.4fr) minmax(112px,1.25fr) minmax(70px,.8fr) minmax(72px,.8fr) minmax(96px,1fr) 111px 205px;
}
.provider-directory .directory-header { border:0; margin:0 0 14px; padding:0; gap:12px; }
.provider-directory .directory-header h1 { margin:0; }
.provider-directory .role-help {
  display:flex; align-items:center; gap:7px; padding:8px; border:0; border-radius:8px;
  font-size:13px; font-weight:550; color:var(--text-secondary); background:transparent; cursor:pointer;
}
.provider-directory .role-help:hover,.provider-directory .role-help[aria-expanded=true] { color:var(--primary-ink); background:var(--primary-soft); }
.provider-directory .refresh-directory { padding:0; width:42px; min-height:42px; flex:none; }
.provider-directory .team-role-guide { background:var(--surface); border:1px solid var(--border); border-radius:12px; padding:16px; }
.business-tabs { display:flex; gap:24px; border-bottom:1px solid var(--border); margin-bottom:18px; }
.business-tabs button {
  display:flex; align-items:center; gap:8px; cursor:pointer; white-space:nowrap;
  font-size:13px; font-weight:550; padding:14px 2px; color:var(--text-secondary);
  background:transparent; border:0; border-bottom:2px solid transparent; margin-bottom:-1px;
}
.business-tabs .pending svg { color:var(--warning-ink); }
.business-tabs .no_owner svg { color:var(--purple-ink); }
.business-tabs .no_phone svg { color:var(--info-ink); }
.business-tabs b { font-size:11px; background:var(--surface-hover); border-radius:6px; padding:2px 6px; }
.business-tabs button[aria-pressed=true],.business-tabs button:hover { color:var(--primary-ink); border-color:currentColor; }
.business-tabs button[aria-pressed=true] b { background:var(--primary-soft); }
.provider-directory :deep(.lf-search),.provider-directory :deep(.lf-search input) { width:100%; max-width:none; }
.admin-workspace.provider-directory :deep(.lf-search-wrap) { flex:1; min-width:0; max-width:none; }
.provider-directory :deep(.lf-spacer) { display:none; }
.provider-directory :deep(.lf-search input),.provider-directory :deep(.lf-toggle),.provider-directory .directory-sort select { height:42px; border-radius:9px; }
.provider-directory .directory-sort { position:relative; }
.provider-directory .directory-sort svg { position:absolute; inset-inline-start:12px; pointer-events:none; }
.provider-directory .directory-sort select { padding-inline-start:36px; font-size:13px; }
.count-only { position:absolute; width:1px; height:1px; clip-path:inset(50%); overflow:hidden; }
.business-list { background:var(--surface); border:1px solid var(--border); border-radius:14px; }
.business-columns,.business-list :deep(.business-summary) {
  display:grid; align-items:center; grid-template-columns:var(--dir-grid); gap:12px; padding:16px 18px;
}
.business-columns {
  font-size:12px; color:var(--text-secondary); font-weight:600; padding-block:13px;
  border-radius:14px 14px 0 0; background:color-mix(in srgb,var(--bg-subtle) 68%,var(--surface));
}
.business-columns span:last-child { text-align:end; }
@container directory (max-width:965px) {
  .business-columns { display:none; }
  .business-list { display:grid; gap:12px; border:0; background:transparent; }
  .business-list :deep(.business-summary) {
    grid-template-columns:minmax(0,1fr) 72px 60px 105px 102px;
    grid-template-areas:"name listings team joined status" "location actions actions actions actions";
    gap:8px 18px;
  }
}
@container directory (max-width:705px) {
  .provider-directory .directory-header { flex-direction:column; align-items:stretch; }
  .provider-directory .workspace-actions { width:100%; gap:8px; }
  .provider-directory .role-help { font-size:12px; }
  .provider-directory .workspace-actions .btn-primary { padding-inline:12px; }
  .provider-directory .workspace-actions .role-help { margin-inline-end:auto; padding-inline:0; }
  .provider-directory .workspace-actions .btn-primary { flex:none; }
  .business-tabs { display:grid; grid-template-columns:1fr 1fr; gap:6px; border:0; margin:0 0 14px; }
  .business-tabs button { font-size:12px; gap:6px; padding:10px; background:var(--surface); border:1px solid var(--border); border-radius:8px; margin:0; }
  .business-tabs button[aria-pressed=true] { background:var(--primary-soft); border-color:var(--primary-border); }
  .business-tabs b { margin-inline-start:auto; }
  .provider-directory :deep(.lf-bar) { display:grid; grid-template-columns:auto 1fr; gap:8px; }
  .provider-directory :deep(.lf-search-wrap) { grid-column:1/-1; }
  .provider-directory .directory-sort select { width:100%; }
  .business-list :deep(.business-summary) {
    padding:15px; grid-template-columns:1fr 1fr auto; gap:12px 6px;
    grid-template-areas:"name name status" "location location location" "listings team joined" "actions actions actions";
  }
}
@container directory (max-width:360px) {
  .business-tabs button { padding:9px 5px; gap:4px; font-size:11px; }
  .business-tabs button svg { width:14px; }
}
@container directory (max-width:320px) {
  .business-tabs button svg,.provider-directory .role-help svg { display:none; }
  .provider-directory .workspace-actions .btn-primary { font-size:13px; padding-inline:9px; }
  .business-list :deep(.business-summary) { padding:12px; }
}
.provider-role-filters button{display:flex;align-items:center;gap:8px;min-height:46px}.provider-guide{margin:0 0 20px;border:1px solid var(--border);border-radius:12px;padding:12px 16px;background:var(--surface)}.provider-guide summary{cursor:pointer}.provider-guide summary svg:last-child{margin-left:auto}.provider-guide>p{font-size:12px;color:var(--text-muted);line-height:1.6}.provider-guide-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:18px;padding:18px 0 6px}.provider-guide-grid>div{display:grid;grid-template-columns:24px 1fr;gap:8px;align-items:center;font-size:13px}.provider-guide-grid svg{color:var(--primary-ink)}.provider-guide-grid p{grid-column:1/-1;font-size:12px;line-height:1.5;margin:0;color:var(--text-muted)}.provider-custom{font-size:11px;color:#6952aa;background:#f0ebfc;border-radius:5px;padding:4px 6px}.team-card .team-card-menu .btn-icon:first-child{width:auto;display:inline-flex;gap:6px;padding:8px;color:var(--primary-ink);font-size:12px;min-height:44px}.team-card .team-card-menu .btn-icon.danger{min-width:44px;min-height:44px}.team-card .team-card-header{flex-wrap:wrap}.team-card .team-card-info{min-width:0}.team-card .team-email{overflow-wrap:anywhere}.team-card .team-card-menu{margin-left:auto}.team-card .team-meta{align-items:flex-start;line-height:1.6}.team-card .team-meta svg{flex-shrink:0;margin-top:3px}@media(max-width:600px){.team-grid{grid-template-columns:minmax(0,1fr)!important}.team-card .team-card-menu{width:100%;justify-content:flex-end}.provider-guide-grid{grid-template-columns:1fr}.team-card .team-card-body{flex-wrap:wrap}}

.platform-role-filters{display:flex;gap:8px;overflow-x:auto;padding:4px 2px 14px;margin-bottom:4px;scrollbar-width:thin}.platform-role-filter{display:flex;align-items:center;gap:9px;flex-shrink:0;min-height:48px;padding:10px 14px;border:1px solid var(--border);border-radius:10px;background:var(--surface);color:var(--text-muted);cursor:pointer;font:inherit;font-size:13px}.platform-role-filter b{font-size:12px;background:var(--bg);border-radius:5px;padding:2px 6px;color:var(--text)}.platform-role-filter[aria-pressed=true]{border-color:#245fe5;color:var(--primary-ink,#245fe5);background:color-mix(in srgb,var(--surface) 94%,#245fe5);font-weight:700}.platform-role-filter:focus-visible{outline:2px solid #245fe5;outline-offset:2px}.platform-role-badge{gap:6px;padding:6px 9px;font-size:12px}.team-role-guide summary{display:flex;align-items:center;gap:8px;min-height:42px}.team-role-guide dl{line-height:1.6}.platform-directory .row-actions{flex-wrap:wrap}.platform-directory .account-identity small{overflow-wrap:anywhere}.platform-directory .btn{min-height:38px}@media(max-width:650px){.platform-directory .row-actions .btn{min-height:44px}.platform-role-filter{padding:10px 12px}.platform-directory td[data-label=Scope]{line-height:1.6}}
.directory-header { display:flex; flex-wrap:wrap; gap:16px; align-items:center; justify-content:space-between; }
.directory-header p { margin-bottom:0; }
.account-identity { display:grid; gap:3px; min-width:0; overflow-wrap:anywhere; }
.account-identity small { font-size:12px; color:var(--text-muted); }
.refund-access { display:grid; gap:4px; padding:12px 14px; background:var(--surface-hover); border-left:3px solid var(--primary); font-size:13px; line-height:1.5; }
@media(max-width:760px) {
  .platform-directory, .platform-directory tbody, .platform-directory tr { display:block; width:100%; }
  .platform-directory thead { position:absolute; width:1px; height:1px; overflow:hidden; clip-path:inset(50%); }
  .platform-directory tr { padding:14px 16px; border-bottom:1px solid var(--border); box-sizing:border-box; }
  .platform-directory td { display:flex; align-items:baseline; gap:12px; justify-content:space-between; border:0; padding:4px 0; white-space:normal; }
  .platform-directory td[data-label]::before { content:attr(data-label); font-size:12px; color:var(--text-muted); }
  .platform-directory td:last-child { margin-top:8px; }
}
.team-workspace .workspace-switcher{display:flex;gap:8px;padding-bottom:12px;border-bottom:1px solid var(--border);margin-bottom:0}.team-workspace .workspace-switcher button{flex:0 1 auto;padding:12px 16px;gap:9px;border-radius:8px;border:1px solid transparent;background:transparent;box-shadow:none}.team-workspace .workspace-switcher button[aria-pressed="true"]{border-color:var(--primary-border);background:var(--primary-soft)}.team-workspace .workspace-switcher small{display:none}.team-workspace .workspace-switcher svg{width:17px;height:17px}.directory-toolbar{display:flex;align-items:center;justify-content:space-between;gap:16px;flex-wrap:wrap;margin:16px 0}.directory-quick-filters{display:flex;gap:8px;flex-wrap:wrap}.directory-quick-filters button{display:inline-flex;align-items:center;gap:8px;border:1px solid var(--border);border-radius:7px;background:var(--surface);color:var(--text-muted);padding:8px 11px;font-size:12px;cursor:pointer}.directory-quick-filters button[aria-pressed="true"]{color:var(--primary-ink);background:var(--primary-soft);border-color:var(--primary-border)}.directory-quick-filters b{font-size:11px;font-weight:600}.directory-sort{display:flex;align-items:center;gap:8px;color:var(--text-muted);font-size:12px}.directory-sort select{width:auto;padding:8px;min-height:34px}.directory-results{font-size:12px;color:var(--text-muted);margin:12px 0}.directory-loading{display:flex;align-items:center;justify-content:center;gap:12px;min-height:180px;color:var(--text-muted);font-size:14px}.provider-role-filters{margin:20px 0}.team-role-field{margin:18px 0 12px}.access-guidance{border-left:3px solid var(--primary);padding:8px 12px;background:var(--primary-soft)}.team-card-menu button:disabled{opacity:.35;cursor:not-allowed}.team-workspace button:focus-visible{outline:2px solid var(--primary);outline-offset:3px}
@media(max-width:650px){.team-workspace .workspace-switcher{gap:4px}.team-workspace .workspace-switcher button{padding:10px 8px;font-size:12px;min-width:0}.team-workspace .workspace-switcher strong{font-size:12px}.team-role-guide dl{grid-template-columns:1fr!important;gap:6px!important}.team-role-guide dd{margin-bottom:8px!important}.form-row{grid-template-columns:1fr!important}}
.primary-owner-label{display:block;font-size:11px;color:var(--text-muted);margin-top:5px}
.team-role-guide{margin:16px 0;border-bottom:1px solid var(--border);padding-bottom:16px;font-size:13px;color:var(--text-muted)}.team-role-guide summary{color:var(--text);cursor:pointer;font-weight:600}.team-role-guide dl{display:grid;grid-template-columns:160px 1fr;gap:12px;max-width:850px}.team-role-guide dt{font-weight:600;color:var(--text)}.team-role-guide dd{margin:0}.team-role-guide p{line-height:1.6;max-width:850px}.biz-actions{flex-wrap:wrap}.row-actions{flex-wrap:wrap}

.biz-assign-btn { white-space: nowrap; margin-right: 4px; }
@media (max-width: 760px) { .biz-assign-btn { font-size: 12px; padding: 6px 10px; } }
.biz-owner { margin-top: 14px; padding-top: 14px; border-top: 1px dashed var(--border); }
.biz-owner-notice { color: var(--warning-ink, #92400e); }
.biz-owner-lead { margin: 0 0 10px; }
.biz-owner-role { margin-top: 12px; }
.biz-owner-warn { display: flex; align-items: flex-start; gap: 6px; margin-top: 6px; line-height: 1.5; }
.biz-owner-ack { display: flex; align-items: flex-start; gap: 8px; margin-top: 14px; font-size: 13px; line-height: 1.5; text-align: left; }
.biz-owner-ack input { margin-top: 2px; flex-shrink: 0; }
.biz-review-sub { color: var(--text-muted); font-size: 12.5px; }
/* Role explanation panel in the create/edit account form */
.role-explain { margin-top: 10px; padding: 10px 12px; border-left: 3px solid var(--border); background: var(--surface-hover, #f8fafc); border-radius: 0 8px 8px 0; }
.role-explain-head { font-size: 13px; font-weight: 700; margin-bottom: 6px; }
.role-explain-list { list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column; gap: 3px; }
.role-explain-list li { font-size: 12.5px; line-height: 1.4; }
.re-can { color: var(--positive-ink, #15803d); }
.re-cant { color: var(--danger-ink, #b91c1c); }

.cell-main { display: flex; align-items: center; gap: 10px; }
.avatar-sm { width: 34px; height: 34px; border-radius: 50%; background: linear-gradient(135deg, #0f766e, #14b8a6); color: #fff; display: flex; align-items: center; justify-content: center; font-weight: 600; font-size: 12px; }
.mini-avatar { width: 34px; height: 34px; border-radius: 8px; background: var(--primary-soft, #ccfbf1); color: var(--primary-ink); display: flex; align-items: center; justify-content: center; }
.row-actions { display: flex; gap: 4px; }
.btn-icon { padding: 7px; border-radius: 6px; color: var(--text-muted); display: inline-flex; }
.btn-icon:hover { background: var(--bg); color: var(--text); }
.btn-icon.danger:hover { background: var(--danger-bg, #fee2e2); color: var(--error); }
.inline-business { margin: 12px 0; padding: 14px; border: 1px dashed var(--border); border-radius: 10px; background: var(--surface-hover, #f8fafc); }
.biz-country-note { display: flex; align-items: flex-start; gap: 8px; font-size: 12.5px; color: var(--text-muted); background: var(--info-bg, #f0f9ff); border: 1px solid var(--info-border, #bae6fd); border-radius: 8px; padding: 9px 11px; margin-bottom: 10px; }
.biz-country-note svg { flex-shrink: 0; margin-top: 1px; color: var(--info-ink, #0284c7); }
.inline-business-header { font-weight: 600; font-size: 13px; display: flex; align-items: center; gap: 6px; margin-bottom: 10px; }
.username-input-wrap { position: relative; }
.username-prefix { position: absolute; left: 10px; top: 50%; transform: translateY(-50%); color: var(--text-muted); display: flex; align-items: center; pointer-events: none; }
.input-locked { background: var(--bg, #f1f5f9); color: var(--text-muted); cursor: not-allowed; }
.field-hint { font-size: 12px; color: var(--text-muted); margin-top: 4px; }
.tm-section-title { display: flex; align-items: center; gap: 10px; margin: 4px 0 12px; font-size: 11.5px; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; color: var(--text-muted); }
.tm-section-title::after { content: ""; flex: 1; height: 1px; background: var(--border); }
.form-group + .tm-section-title, .grid + .tm-section-title { margin-top: 8px; }
.tm-company-row { align-items: start; }
.perm-editor-wrap { margin-top: 4px; }
.required { color: var(--danger-ink, #dc2626); }
.form-error { margin-top: 12px; padding: 10px 14px; background: var(--danger-bg, #fef2f2); border: 1px solid var(--danger-border, #fecaca); border-radius: 8px; color: var(--danger-ink, #991b1b); font-size: 13px; }
.form-row { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
.filter-select { padding: 8px 10px; border: 1px solid var(--border); border-radius: 8px; background: var(--surface, #ffffff); font-size: 13px; color: var(--text); cursor: pointer; }
.role-cards { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 14px; margin-bottom: 24px; }
.role-card { background: var(--surface, #ffffff); border: 1px solid var(--border); border-radius: 12px; padding: 18px; }
.role-card-top { display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 10px; }
.role-card-icon { width: 38px; height: 38px; border-radius: 10px; display: flex; align-items: center; justify-content: center; }
.role-card-count { font-size: 28px; font-weight: 800; line-height: 1; }
.role-card-title { font-size: 14px; font-weight: 700; color: var(--text); margin-bottom: 4px; }
.role-card-desc { font-size: 12px; color: var(--text-muted); line-height: 1.5; }
.team-empty { display: flex; flex-direction: column; align-items: center; gap: 10px; padding: 64px 24px; text-align: center; background: var(--surface, #ffffff); border: 1px solid var(--border); border-radius: 12px; }
.team-empty-title { font-size: 16px; font-weight: 700; color: var(--text); }
.team-empty-sub { font-size: 13px; color: var(--text-muted); max-width: 380px; }
.team-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(280px, 1fr)); gap: 14px; }
.team-card { background: var(--surface, #ffffff); border: 1px solid var(--border); border-radius: 12px; padding: 16px; display: flex; flex-direction: column; gap: 12px; transition: box-shadow 0.15s; }
.team-card:hover { box-shadow: 0 4px 16px rgba(0,0,0,0.08); }
.team-card-header { display: flex; align-items: center; gap: 12px; }
.team-avatar { width: 40px; height: 40px; border-radius: 50%; color: #fff; font-size: 14px; font-weight: 700; display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
.team-card-info { flex: 1; min-width: 0; }
.team-name { font-size: 14px; font-weight: 700; color: var(--text); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.team-email { font-size: 12px; color: var(--text-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.team-card-menu { display: flex; gap: 4px; flex-shrink: 0; }
.team-card-body { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
.role-pill[data-role=provider_admin] { background:var(--warning-bg); color:var(--warning-ink); border-color:var(--warning-border); }
.role-pill[data-role=facility_admin] { background:var(--info-bg); color:var(--info-ink); border-color:var(--info-border); }
.role-pill[data-role=provider_supervisor] { background:var(--purple-bg); color:var(--purple-ink); border-color:var(--purple-border); }
.role-pill[data-role=staff] { background:var(--positive-bg); color:var(--positive-ink); border-color:var(--positive-border); }
.role-pill[data-role=provider_viewer] { background:var(--bg-subtle); color:var(--text-secondary); border-color:var(--border); }
.role-pill { display: inline-flex; align-items: center; gap: 5px; padding: 4px 10px; border-radius: 999px; font-size: 12px; font-weight: 600; border: 1px solid; }
.status-pill { display: inline-flex; align-items: center; padding: 3px 9px; border-radius: 999px; font-size: 11.5px; font-weight: 600; }
.status-inactive { background: var(--danger-bg, #fef2f2); color: var(--danger-ink, #991b1b); border: 1px solid var(--danger-border, #fecaca); }
.team-card-footer { display: flex; flex-direction: column; gap: 4px; padding-top: 8px; border-top: 1px solid var(--border); }
.team-meta { display: flex; align-items: center; gap: 5px; font-size: 12px; color: var(--text-muted); }
.role-selector { display: flex; flex-direction: column; gap: 8px; }
.role-option { display: flex; align-items: flex-start; gap: 12px; padding: 12px 14px; border: 1.5px solid var(--border); border-radius: 10px; cursor: pointer; transition: all 0.15s; }
.role-option:hover { border-color: var(--primary); }
.role-option.selected { border-color: var(--primary); background: var(--info-bg, #f0f9ff); }
.role-option-icon { width: 34px; height: 34px; border-radius: 8px; background: var(--bg, #f1f5f9); color: var(--text-muted); display: flex; align-items: center; justify-content: center; flex-shrink: 0; transition: all 0.15s; }
.role-option-label { font-size: 13.5px; font-weight: 700; color: var(--text); }
.role-option-desc { font-size: 12px; color: var(--text-muted); margin-top: 2px; }
.perm-summary { background: var(--surface-hover, #f8fafc); border: 1px solid var(--border); border-radius: 10px; padding: 14px; }
.perm-summary-title { font-size: 12px; font-weight: 600; color: var(--text-muted); text-transform: uppercase; letter-spacing: 0.05em; margin-bottom: 10px; }
.perm-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 6px; }
.perm-item { font-size: 12.5px; padding-left: 18px; position: relative; }
.perm-item::before { content: ''; position: absolute; left: 0; top: 3px; width: 10px; height: 10px; border-radius: 50%; }
.perm-item.yes { color: var(--positive-ink, #065f46); }
.perm-item.yes::before { background: #059669; }
.perm-item.no { color: var(--text-light, #94a3b8); }
.perm-item.no::before { background: #cbd5e1; }
.modal-footer { display: flex; justify-content: flex-end; gap: 10px; padding: 16px 24px; border-top: 1px solid var(--border); }

/* ── Grouped super-admin layout ─────────────────────────────── */
.section-block { margin-bottom: 28px; }
.section-label {
  display: flex; align-items: center; gap: 7px;
  font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: .06em;
  color: var(--text-muted); margin-bottom: 10px;
}
.section-count {
  background: var(--border); color: var(--text-muted); border-radius: 999px;
  padding: 1px 7px; font-size: 11px; font-weight: 600;
}

/* Business group card */
.biz-group {
  background: var(--surface, #ffffff); border: 1px solid var(--border); border-radius: 12px;
  margin-bottom: 10px; overflow: hidden; transition: box-shadow 0.15s;
}
.biz-group:hover { box-shadow: 0 2px 10px rgba(0,0,0,.06); }
.biz-contact{display:flex;align-items:center;flex-wrap:wrap;gap:9px;padding:12px 18px;border-top:1px solid var(--border);font-size:13px}.biz-contact-label,.biz-contact-missing{color:var(--text-muted)}.biz-contact-number{font-variant-numeric:tabular-nums;user-select:text;margin-right:8px}.biz-contact-edit{margin-left:auto}@media(max-width:600px){.biz-contact{padding:12px}.biz-contact-edit{margin-left:0}.biz-contact-label{flex-basis:100%}}

.biz-header {
  display: flex; align-items: center; gap: 12px;
  padding: 14px 18px; cursor: pointer; user-select: none;
}
.biz-header:hover { background: var(--surface-hover, #fafafa); }

.biz-icon {
  width: 38px; height: 38px; border-radius: 10px;
  background: var(--primary-soft, #ccfbf1); color: var(--primary-ink);
  display: flex; align-items: center; justify-content: center; flex-shrink: 0;
}
.biz-name-block { min-width: 160px; }
.biz-name { font-weight: 700; font-size: 14px; color: var(--text); }
.biz-username { font-size: 12px; color: var(--text-muted); margin-top: 1px; }
.biz-owner-email { font-size: 13px; color: var(--text-muted); flex: 1; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }

.biz-badges { display: flex; align-items: center; gap: 6px; flex-shrink: 0; flex-wrap: wrap; }
.biz-type-chip { display: inline-flex; align-items: center; font-size: 10.5px; font-weight: 700; color: var(--primary-ink, #0f766e); background: var(--primary-soft, #f0fdfa); border: 1px solid var(--primary-border, #99f6e4); border-radius: 999px; padding: 2px 8px; white-space: nowrap; }
.biz-plan-chip { display: inline-flex; align-items: center; gap: 3px; font-size: 10.5px; font-weight: 800; letter-spacing: .02em; color: var(--text-muted, #64748b); background: var(--bg, #f1f5f9); border: 1px solid var(--border, #e2e8f0); border-radius: 999px; padding: 2px 9px; white-space: nowrap; }
.biz-plan-chip.premium { color: var(--warning-ink, #b45309); background: var(--warning-bg, #fef3c7); border-color: var(--warning-border, #fde68a); }
.btn-icon.plan-up { color: var(--warning-ink, #d97706); }
.btn-icon.plan-up:hover { background: var(--warning-bg, #fef3c7); }
.btn-icon.plan-down { color: var(--text-light, #94a3b8); }
.btn-icon.plan-down:hover { background: var(--bg, #f1f5f9); color: var(--text-secondary, #475569); }
.biz-staff-count {
  display: inline-flex; align-items: center; gap: 4px;
  font-size: 12px; color: var(--text-muted); background: var(--bg);
  border: 1px solid var(--border); border-radius: 999px; padding: 2px 9px;
}
.biz-country-pill {
  font-size: 11px; color: var(--info-ink, #0369a1); background: var(--info-bg, #e0f2fe);
  border: 1px solid var(--info-border, #bae6fd); border-radius: 999px; padding: 2px 8px; font-weight: 600;
}

.biz-actions { display: flex; gap: 4px; flex-shrink: 0; }
.biz-chevron { color: var(--text-muted); transition: transform 0.2s; flex-shrink: 0; display: flex; }
.biz-chevron.open { transform: rotate(180deg); }

/* Staff sub-table */
.staff-section { border-top: 1px solid var(--border); background: var(--surface-hover, #fafafa); }
.staff-section-heading { display:flex; align-items:center; flex-wrap:wrap; gap:12px; padding:16px 20px; border-bottom:1px solid var(--border); }
.staff-section-heading strong { font-size:14px; }
.staff-section-heading span { font-size:12px; color:var(--text-muted); }
.staff-table { width: 100%; border-collapse: collapse; }
.staff-table th {
  padding: 9px 16px 9px 20px; font-size: 11px; font-weight: 600;
  text-transform: uppercase; letter-spacing: .05em; color: var(--text-muted);
  background: var(--bg, #f1f5f9); border-bottom: 1px solid var(--border); text-align: left;
}
.staff-table td { padding: 16px 16px 16px 20px; border-bottom: 1px solid var(--border); font-size: 13px; }
.staff-table tbody tr:last-child td { border-bottom: none; }
.staff-table tbody tr:hover td { background: var(--surface-hover, #f8fafc); }
.avatar-sm.sm { width: 28px; height: 28px; font-size: 10px; }
.empty-staff { text-align: center; color: var(--text-muted); font-size: 13px; padding: 20px; }

.staff-add-row {
  display:flex; gap:12px; flex-wrap:wrap; justify-content:flex-end; padding:16px 20px;
  border-top: 1px solid var(--border);
  background: var(--surface-hover, #f8fafc);
}
.btn-sm { padding: 6px 12px; font-size: 13px; border-radius: 7px; display: inline-flex; align-items: center; gap: 5px; }

/* ── Phone (≤600px) ─────────────────────────────────────────── */
@media (max-width: 600px) {
  /* Business header row: wrap instead of clipping actions/chevron off-screen */
  .biz-header { flex-wrap: wrap; padding: 12px 14px; row-gap: 8px; }
  .biz-name-block { min-width: 0; flex: 1; order: 1; }
  .biz-actions { order: 2; margin-left: auto; }
  .biz-chevron { order: 3; }
  .biz-name { white-space: normal; overflow-wrap: anywhere; }
  .biz-owner-email { flex-basis: 100%; order: 5; }
  .biz-badges { flex-basis: 100%; order: 6; }

  /* Expanded staff table: scroll inside its own container (table-wrap convention) */
  .staff-section { overflow-x: auto; -webkit-overflow-scrolling: touch; }
  .staff-table { min-width: 620px; }

  /* Match global mobile input convention (16px prevents iOS zoom) */
  .filter-select { font-size: 16px; padding: 10px; }

  /* Align bottom-sheet footer spacing with global sheet rules */
  .modal-footer { padding: 14px 18px; gap: 8px; }
}
@media (max-width: 1200px) { .role-cards { grid-template-columns: repeat(2,minmax(0,1fr)); } }
.role-card-icon { background: var(--primary-soft); color: var(--primary-ink); }
.role-card-count { color: var(--text); }
@media (max-width: 380px) { .role-cards { grid-template-columns: minmax(0,1fr); } }
</style>
