<script setup>
/**
 * Brand.vue — "My Website": a provider configures their white-label customer site,
 * or (platform mode) Bookboll marketplace + admin chrome branding.
 *
 * Platform mode persists via Laravel /api/admin/settings; provider mode via
 * /api/admin/site-settings, scoped to the caller's own business.
 */
import { ref, reactive, computed, inject, onMounted, onUnmounted, nextTick, watch } from 'vue'
import { useRoute, onBeforeRouteLeave } from 'vue-router'
import { SITE_THEMES, SITE_PALETTES, siteDesign, normalizeColor, sectionOrder, contrastText } from '../lib/siteDesign.js'
import { loadSiteSettings, saveSiteSettings, loadPublicSitePages } from '../lib/siteSettings.js'
import { WEBSITE_SECTIONS, readWebsiteSections, withWebsiteSections, websiteSectionMismatches } from '../lib/websiteSections.js'
import { websiteMetadata } from '../lib/websiteMetadata.js'
import { appBaseUrl } from '../lib/appBase.js'
import { useCurrentUser } from '../lib/currentUser.js'
import { useToast } from '../lib/toast.js'
import { uploadImage, imageUploadConfigured } from '../lib/imageUpload.js'
import { brandHost, brandPreviewById, brandSiteUrl, wildcardDnsAvailable, loadPlatformBrand, applyBrandTheme, platformBrand, DEFAULT_PRIMARY, DEFAULT_ACCENT } from '../lib/brand.js'
import { usePremium } from '../lib/premium.js'
import { SUPPORTED_LOCALES } from '../lib/i18n.js'
import { fetchSettings, updateSettings } from '../lib/settings.js'
import MultiSelect from '../components/MultiSelect.vue'
import BrandMark from '../components/BrandMark.vue'
import SetupThemeToggle from '../components/SetupThemeToggle.vue'
import { adminBrand, DEFAULT_ADMIN_PRIMARY, saveAdminBrand } from '../lib/adminBrand.js'
import {
  Menu, Globe2, Upload, Image as ImageIcon, Copy, ExternalLink, Check, X,
  Loader, Store, Dumbbell, GraduationCap, Newspaper, ArrowLeft, ArrowRight,
  Search, Monitor, Smartphone, RefreshCw, Link2, Languages, LayoutDashboard, Settings, Images, MapPin, Mail, Palette, Eye, EyeOff, Pencil, GripVertical, ChevronUp, ChevronDown,
} from 'lucide-vue-next'

const props = defineProps({ guided: Boolean })
const emit = defineEmits(['setup-back', 'setup-finished'])
const { currentOwnerUserId, currentUsername, isSuperAdmin, role: actorRole, allUsers } = useCurrentUser()
const { isPremium, requirePremium } = usePremium()
const toast = useToast()
const DOMAIN_FEE = 119

const loading = ref(true)
const loadError = ref('')
const saving = ref(false)
const uploading = ref(false)
const ownerId = computed(() => currentOwnerUserId.value)
// Editing the MAIN Bookboll marketplace brand is a platform-wide action —
// Bookboll HQ only (Super Admin + Platform Staff). Country Admins run their
// countries, not the one global marketplace brand, so they're excluded.
const isPlatformMode = computed(() => (isSuperAdmin.value || actorRole.value === 'platform_staff') && !ownerId.value)
const siteOrigin = computed(() => appBaseUrl())

function settingsError(res, fallback = 'Could not save.') {
  if (!res) return fallback
  if (res.errors && typeof res.errors === 'object') {
    const first = Object.values(res.errors).flat()[0]
    if (first) return String(first)
  }
  return res.message || fallback
}

const f = reactive({
  brand_enabled: false,
  brand_subdomain: '',
  brand_name: '',
  brand_tagline: '',
  brand_logo_url: '',
  brand_primary: DEFAULT_PRIMARY,
  brand_accent: DEFAULT_ACCENT,
  brand_show_venues: true,
  brand_show_events: true,
  brand_show_programs: true,
  brand_meta_title: '',
  brand_meta_description: '',
  brand_custom_domain: '',
  brand_domain_status: '',     // '' | 'pending' | 'active'
  brand_domain_paid_at: null,
  brand_languages: [],         // offered storefront languages ([] = all 17)
  brand_whitelabel: false,     // PREMIUM: hide the floating Bookboll badge
  // Admin-dashboard chrome branding (platform mode only) — separate from the
  // marketplace brand above. Stored as admin_logo_url / admin_primary keys.
  admin_logo_url: '',
  admin_primary: '',
})

// Accent-colour presets for the admin-dashboard branding section (platform mode).
const ADMIN_PRESETS = ['#0f766e', '#059669', DEFAULT_ADMIN_PRIMARY, '#4f46e5', '#7c3aed', '#e11d48', '#d97706', '#334155']
const adminActivePrimary = computed(() => f.admin_primary || DEFAULT_ADMIN_PRIMARY)

// ── Publish / unpublish — ONE button, saved instantly (no separate Save step) ──
const publishing = ref(false)
async function setPublished(on) {
  if (!ownerId.value || publishing.value) return
  if (on && !await save()) return
  publishing.value = true
  const res = await saveSiteSettings({ brand_enabled: on })
  publishing.value = false
  if (!res.success) { toast.error(res.message || 'Could not update.'); return }
  f.brand_enabled = on
  // Keep the in-memory user cache in sync so the dashboard-wide publish
  // banner reacts immediately (it reads allUsers, not this form).
  const cached = allUsers.value.find(u => u.id === ownerId.value)
  if (cached) cached.brand_enabled = on
  toast.success(on ? `🎉 Your site is LIVE at ${liveHost.value}` : 'Site unpublished — only you can see it via preview.')
}

// ── White-label branding — a REAL toggle: premium-gated, saved the moment
//    it's flipped (no Save button involved). ──
const wlbSaving = ref(false)
async function toggleWhitelabel() {
  if (wlbSaving.value || !ownerId.value) return
  if (!f.brand_whitelabel && !isPremium.value) { requirePremium('whitelabel'); return }
  const next = !f.brand_whitelabel
  wlbSaving.value = true
  const res = await saveSiteSettings({ brand_whitelabel: next })
  wlbSaving.value = false
  if (!res.success) { toast.error(res.message || 'Could not update.'); return }
  f.brand_whitelabel = next
  toast.success(next ? 'Bookboll badge hidden — only the small footer credit remains.' : 'Bookboll badge is showing again.')
}
const username = ref('')
const previewDevice = ref(typeof window !== 'undefined' && window.matchMedia('(max-width: 760px)').matches ? 'mobile' : 'desktop')
const iframeKey = ref(0)               // bump to reload the preview iframe
const dashboardNavigation = inject('dashboardNavigation', null)
const panelScroll = ref(null)
const websiteTab = ref('appearance')
function scrollToSection(key) {
  const panel = panelScroll.value
  const section = panel?.querySelector('[data-editor-section="' + key + '"]')
  if (!section) return
  websiteTab.value = key
  panel.scrollTo({ top: section.getBoundingClientRect().top - panel.getBoundingClientRect().top + panel.scrollTop - 16,
    behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth' })
}
function trackEditorSection() {
  const panel = panelScroll.value
  if (!panel) return
  const sections = [...panel.querySelectorAll('[data-editor-section]')]
  const top = panel.getBoundingClientRect().top + 64
  const atEnd = panel.scrollHeight > panel.clientHeight + 5 && panel.scrollTop >= panel.scrollHeight - panel.clientHeight - 2
  const current = atEnd ? sections.at(-1) : sections.filter(section => section.getBoundingClientRect().top <= top).at(-1) || sections[0]
  if (current) websiteTab.value = current.dataset.editorSection
}
const websiteTabs = computed(() => [
  { key: 'appearance', label: 'Appearance', icon: Palette },
  { key: 'images', label: props.guided ? 'Logo & banner' : 'Images', icon: Images },
  ...(!isPlatformMode.value ? [{ key: 'content', label: 'Content', icon: LayoutDashboard }] : []),
  { key: 'settings', label: 'Settings', icon: Settings },
])
const route = useRoute()
watch([() => route.query.tab, websiteTabs], ([tab, tabs]) => {
  const mapped = { branding: 'appearance', sections: 'content' }[tab] || tab
  if (tabs.some(item => item.key === mapped)) { websiteTab.value = mapped; nextTick(() => scrollToSection(mapped)) }
}, { immediate: true })

const sectionTools = {
  hero: { icon: Images, to: '/banners', action: 'Edit banners' },
  listings: { icon: Dumbbell, to: '/listings', action: 'Manage listings' },
  programs: { icon: GraduationCap, to: '/memberships', action: 'Manage programs' },
  about: { icon: Store, page: 'about', action: 'Edit introduction' },
  blog: { icon: Newspaper, to: '/website-blog', action: 'Manage posts' },
  locations: { icon: MapPin, to: '/listings', action: 'Manage locations' },
  contact: { icon: Mail, page: 'contact', action: 'Edit contact details' },
}
const sectionCount = computed(() => WEBSITE_SECTIONS.filter(({ key }) => sections.value[key]).length)
const sectionByKey = key => WEBSITE_SECTIONS.find(section => section.key === key)
function sectionContentHint(key) {
  if (key === 'listings' && venuesCount.value === 0) return 'Add a listing for this section to appear.'
  if (key === 'programs' && programsCount.value === 0) return 'Add a program for this section to appear.'
  if (key === 'blog' && postsCount.value === 0) return 'Publish a post for this section to appear.'
  return ''
}

// How much content the provider has on their site — drives the "What shows on your site"
// section (each module shows live + a count, or a CTA to add the first one).
const venuesCount = ref(0)
const programsCount = ref(0)
const postsCount = ref(0)
async function loadModuleCounts() {
  if (!ownerId.value) { venuesCount.value = programsCount.value = postsCount.value = 0; return }
  try {
    const { counts } = await loadSiteSettings()
    venuesCount.value = counts.venues
    programsCount.value = counts.programs
    postsCount.value = counts.posts
  } catch { /* leave at 0 */ }
}

// ── Simple site pages (About / Contact) — live once they have content ─────────
const pageModal = ref('')        // '' | 'about' | 'contact'
const pagesSaving = ref(false)
const pages = ref({
  home: { hero_image: '' },   // homepage default-hero background (edited next to the logo)
  about: { text: '', hero_title: '', hero_sub: '', hero_image: '' },
  contact: { phone: '', whatsapp: '', email: '', address: '', maps_url: '', hours: '', hero_title: '', hero_sub: '', hero_image: '' },
})
const sections = ref(readWebsiteSections())
const sectionsSaving = ref(false)
const sectionsVerification = ref('checking') // checking | applied | mismatch | unavailable
const sectionsMismatched = ref([])
const verificationIssue = computed(() => {
  if (sectionsVerification.value === 'mismatch') return 'Saved changes have not applied to the website yet.'
  if (sectionsVerification.value === 'unavailable') return 'Could not verify the public website.'
  return ''
})
async function checkWebsiteSections() {
  const checkingOwnerId = ownerId.value
  if (!checkingOwnerId || isPlatformMode.value) return false
  sectionsVerification.value = 'checking'
  const publicSite = await loadPublicSitePages(checkingOwnerId)
  if (ownerId.value !== checkingOwnerId) return false
  if (!publicSite.success) {
    sectionsVerification.value = 'unavailable'
    return false
  }
  sectionsMismatched.value = websiteSectionMismatches(pages.value, publicSite.pages)
  if (JSON.stringify(siteDesign(pages.value.home?.design)) !== JSON.stringify(siteDesign(publicSite.pages?.home?.design)) ||
      JSON.stringify(sectionOrder(pages.value.home?.order)) !== JSON.stringify(sectionOrder(publicSite.pages?.home?.order))) sectionsMismatched.value.push('design')
  sectionsVerification.value = sectionsMismatched.value.length ? 'mismatch' : 'applied'
  return sectionsVerification.value === 'applied'
}
// Read back the persisted flags before marking the draft saved. A backend that
// strips unknown page fields must not report a successful visibility change.
async function confirmSectionsSaved(nextPages) {
  const stored = await loadSiteSettings()
  const expected = readWebsiteSections(nextPages)
  const actual = readWebsiteSections(stored.settings?.site_pages)
  if (!stored.success || WEBSITE_SECTIONS.some(({ key }) => actual[key] !== expected[key])) {
    toast.error('Could not verify your section settings. Your changes are still here — please try saving again.')
    return false
  }
  if (JSON.stringify(siteDesign(stored.settings?.site_pages?.home?.design)) !== JSON.stringify(siteDesign(nextPages.home?.design)) ||
      JSON.stringify(sectionOrder(stored.settings?.site_pages?.home?.order)) !== JSON.stringify(sectionOrder(nextPages.home?.order))) {
    toast.error('Your website design could not be verified. Please try saving again.')
    return false
  }
  pages.value = nextPages
  markSaved()
  reloadPreview()
  if (!await checkWebsiteSections()) {
    toast.error(sectionsVerification.value === 'mismatch'
      ? 'Settings saved, but the website has not applied them. See Website sections for details.'
      : 'Settings saved. Could not verify the public website — please check again.')
    return false
  }
  return true
}
// Page-banner image upload (shared by both page modals)
const heroUploading = ref(false)
const heroInput = ref(null)
async function onHeroPick(e) {
  const file = e.target?.files?.[0]
  if (!file || !pageModal.value) return
  heroUploading.value = true
  const { url, error } = await uploadImage(file, 'brand')
  heroUploading.value = false
  if (error) { toast.error(error); return }
  pages.value[pageModal.value].hero_image = url
  if (heroInput.value) heroInput.value.value = ''
}
// Homepage hero background — lives with the logo/name because the DEFAULT hero
// is built entirely from these site settings (logo + background + name + tagline);
// the Home banners module only adds EXTRA slides after it. Saves instantly.
const heroBgInput = ref(null)
const heroBgUploading = ref(false)
async function onHeroBgPick(e) {
  if (pagesSaving.value || sectionsSaving.value || saving.value) return
  const file = e.target?.files?.[0]
  if (!file) return
  heroBgUploading.value = true
  const { url, error } = await uploadImage(file, 'brand')
  heroBgUploading.value = false
  if (error) { toast.error(error); return }
  pages.value.home.hero_image = url
  if (heroBgInput.value) heroBgInput.value.value = ''
}
async function removeHeroBg() {
  if (pagesSaving.value || sectionsSaving.value || saving.value || heroBgUploading.value) return
  pages.value.home.hero_image = ''
}
function savePages() { pageModal.value = '' }

// Home hero banners now live on their own page (Banners.vue, /banners).

// ── load ────────────────────────────────────────────────────────────────────────
async function load() {
  loading.value = true
  loadError.value = ''
  savedSnapshot.value = ''
  sectionsVerification.value = 'checking'
  sectionsMismatched.value = []
  // Marketplace (platform) mode → Laravel settings (brand_* / admin_*).
  if (isPlatformMode.value) {
    const res = await fetchSettings()
    if (!res?.success) {
      loadError.value = settingsError(res, 'Could not load your website.')
      toast.error(loadError.value)
      loading.value = false
      return
    }
    const m = res.data?.settings || {}
    f.brand_name     = m.brand_name    || 'Bookboll'
    f.brand_tagline  = m.brand_tagline || ''
    f.brand_logo_url = m.brand_logo_url || ''
    f.brand_primary  = m.brand_primary || DEFAULT_PRIMARY
    f.brand_accent   = m.brand_accent  || DEFAULT_ACCENT
    design.value = siteDesign({ background: m.brand_background })
    f.brand_meta_title       = m.brand_meta_title || ''
    f.brand_meta_description = m.brand_meta_description || ''
    f.admin_logo_url = m.admin_logo_url || ''
    f.admin_primary  = m.admin_primary || ''
    loading.value = false
    return
  }
  if (!ownerId.value) { loading.value = false; return }
  const { settings: data, username: uname, success } = await loadSiteSettings()
  if (!success) { loadError.value = 'Could not load your website. Try again.'; loading.value = false; return }
  if (data) {
    username.value = uname || ''
    f.brand_enabled   = !!data.brand_enabled
    f.brand_subdomain = (data.brand_subdomain || '').toLowerCase()
    // No web address chosen yet → auto-assign one derived from their username /
    // business name (and persist it), so every provider has a working address.
    // The API already falls back to the username, so an address always exists.
    if (!f.brand_subdomain) f.brand_subdomain = (uname || '').toLowerCase()
    f.brand_name      = data.brand_name || uname || ''
    f.brand_tagline   = data.brand_tagline || ''
    f.brand_logo_url  = data.brand_logo_url || ''
    f.brand_primary   = data.brand_primary || DEFAULT_PRIMARY
    f.brand_accent    = data.brand_accent || DEFAULT_ACCENT
    f.brand_show_venues   = data.brand_show_venues   !== false
    f.brand_show_events   = data.brand_show_events   !== false
    f.brand_show_programs = data.brand_show_programs !== false
    f.brand_meta_title       = data.brand_meta_title       || ''
    f.brand_meta_description = data.brand_meta_description || ''
    f.brand_custom_domain    = data.brand_custom_domain    || ''
    f.brand_domain_status    = data.brand_domain_status    || ''
    f.brand_domain_paid_at   = data.brand_domain_paid_at   || null
    f.brand_languages = (Array.isArray(data.brand_languages) ? data.brand_languages : [])
      .filter(c => SUPPORTED_LOCALES.some(l => l.code === c))
    f.brand_whitelabel = !!data.brand_whitelabel
    const sp = data.site_pages || {}
    const hero = (h) => ({ hero_title: String(h?.hero_title || ''), hero_sub: String(h?.hero_sub || ''), hero_image: String(h?.hero_image || '') })
    pages.value = {
      ...sp,
      home: { ...sp.home, hero_image: String(sp.home?.hero_image || '') },
      about: { ...sp.about, text: String(sp.about?.text || ''), ...hero(sp.about) },
      contact: {
        ...sp.contact,
        phone: String(sp.contact?.phone || ''), whatsapp: String(sp.contact?.whatsapp || ''),
        email: String(sp.contact?.email || ''), address: String(sp.contact?.address || ''),
        maps_url: String(sp.contact?.maps_url || ''), hours: String(sp.contact?.hours || ''),
        ...hero(sp.contact),
      },
    }
    sections.value = readWebsiteSections(pages.value)
    design.value = siteDesign(sp.home?.design)
    order.value = sectionOrder(sp.home?.order)
    await checkWebsiteSections()
  }
  await loadModuleCounts()
  loading.value = false
}
onMounted(load)
watch(ownerId, load)

// ── web address (LOCKED) ─────────────────────────────────────────────────────────
// The subdomain is permanently bound to the business username, chosen once at signup —
// it is NOT editable here (avoids link rot on shared links/QRs and marketplace confusion).
// The only alternative address is a paid custom domain (block below). ensureProviderSubdomain
// (on load) still auto-fills it for accounts created before usernames existed.
const canSave = computed(() => (isPlatformMode.value || !!ownerId.value) && validColours.value)
const liveHost = computed(() => brandHost(f.brand_subdomain || username.value))

// ── storefront languages ─────────────────────────────────────────────────────
// Which languages the site's language switcher offers. None selected = all 17.
// English can't be removed — it's the source language every page starts from.
const langAll = computed(() => f.brand_languages.length === 0)
const langOptions = SUPPORTED_LOCALES.filter(l => l.code !== 'en').map(l => ({ value: l.code, label: l.label }))
// Compact pill labels (the two Chinese variants need disambiguating; the rest read fine as codes).
const LANG_SHORT = { 'zh-Hans': '中文', 'zh-Hant': '繁中' }
const langShort = (c) => LANG_SHORT[c] || c.toUpperCase()

// ── logo upload ───────────────────────────────────────────────────────────────
const logoInput = ref(null)
async function onLogoPick(e) {
  const file = e.target?.files?.[0]
  if (!file) return
  uploading.value = true
  const { url, error } = await uploadImage(file, 'brand')
  uploading.value = false
  if (error) { toast.error(error); return }
  f.brand_logo_url = url
  if (logoInput.value) logoInput.value.value = ''
}

// Admin-dashboard logo upload (platform mode). The whole card saves INSTANTLY on
// every change — upload, colour pick, remove, reset — so the dashboard chrome
// updates the moment you act (no separate Save step to forget).
const adminLogoInput = ref(null)
const adminUploading = ref(false)
let adminSaveTimer = null
function persistAdminBrand({ quiet = false } = {}) {
  clearTimeout(adminSaveTimer)
  adminSaveTimer = setTimeout(async () => {
    const ok = await saveAdminBrand({ logo: f.admin_logo_url, primary: f.admin_primary })
    if (!ok) toast.error('Could not save the dashboard branding.')
    else if (!quiet) toast.success('Dashboard branding updated.')
  }, 350)   // debounced: the custom colour input fires while dragging
}
async function onAdminLogoPick(e) {
  const file = e.target?.files?.[0]
  if (!file) return
  adminUploading.value = true
  const { url, error } = await uploadImage(file, 'brand')
  adminUploading.value = false
  if (error) { toast.error(error); return }
  f.admin_logo_url = url
  if (adminLogoInput.value) adminLogoInput.value.value = ''
  persistAdminBrand()
}
function removeAdminLogo() { f.admin_logo_url = ''; persistAdminBrand() }
function pickAdminPrimary(c) { f.admin_primary = c; persistAdminBrand() }
function resetAdminPrimary() { f.admin_primary = ''; persistAdminBrand() }

// ── save ──────────────────────────────────────────────────────────────────────
async function save() {
  if (!canSave.value) { toast.error('Enter a valid hex colour, such as #2563eb.'); return false }
  if (saving.value || sectionsSaving.value || pagesSaving.value || heroBgUploading.value || uploading.value || heroUploading.value) return
  // Marketplace (platform) mode → Laravel settings + dual-write Supabase.
  if (isPlatformMode.value) {
    saving.value = true
    const rows = [
      { key: 'brand_name',     value: f.brand_name?.trim() || 'Bookboll' },
      { key: 'brand_tagline',  value: f.brand_tagline?.trim() || '' },
      { key: 'brand_logo_url', value: f.brand_logo_url || '' },
      { key: 'brand_primary',  value: f.brand_primary || DEFAULT_PRIMARY },
      { key: 'brand_accent',   value: f.brand_primary || DEFAULT_PRIMARY },
      { key: 'brand_background', value: normalizeColor(design.value.background) },
      { key: 'brand_meta_title',       value: f.brand_meta_title?.trim() || '' },
      { key: 'brand_meta_description', value: f.brand_meta_description?.trim() || '' },
      { key: 'admin_logo_url', value: f.admin_logo_url || '' },
      { key: 'admin_primary',  value: f.admin_primary || '' },
    ]
    const res = await updateSettings(rows)
    saving.value = false
    if (!res?.success) {
      toast.error(settingsError(res, 'Could not save.'))
      return
    }
    // Re-apply live so the change reflects immediately (logo/name/colors in the
    // header + the marketplace theme) without needing a full page reload.
    await loadPlatformBrand()
    applyBrandTheme(platformBrand.value.primary, platformBrand.value.accent)
    // Admin-dashboard chrome updates live via the shared ref (sidebar/rail recolour).
    adminBrand.value = { logo: f.admin_logo_url || '', primary: f.admin_primary || '' }
    markSaved()
    reloadPreview()
    toast.success('Site changes saved.')
    return true
  }
  if (!ownerId.value) return
  saving.value = true
  // NOTE: brand_subdomain is deliberately NOT in the patch — the web address is locked
  // to the business username (set at signup / by ensureProviderSubdomain).
  const patch = {
    brand_enabled: f.brand_enabled,
    brand_name: f.brand_name?.trim() || null,
    brand_tagline: f.brand_tagline?.trim() || null,
    brand_logo_url: f.brand_logo_url || null,
    brand_primary: f.brand_primary || null,
    brand_accent: normalizeColor(f.brand_primary, DEFAULT_PRIMARY),
    brand_show_venues: f.brand_show_venues,
    brand_show_events: f.brand_show_events,
    brand_show_programs: f.brand_show_programs,
    brand_meta_title: f.brand_meta_title?.trim() || null,
    brand_meta_description: f.brand_meta_description?.trim() || null,
    brand_whitelabel: !!f.brand_whitelabel,
  }
  // Languages go in the same save — there is no pre-migration column to dodge.
  patch.brand_languages = f.brand_languages?.length ? f.brand_languages : []
  const nextPages = draftPages.value
  if (nextPages) patch.site_pages = nextPages
  const res = await saveSiteSettings(patch)
  if (!res.success) { saving.value = false; toast.error(res.message || 'Could not save.'); return }
  if (nextPages && !await confirmSectionsSaved(nextPages)) { saving.value = false; return }
  saving.value = false
  toast.success('Site changes saved.')
  return true
}

// The address a customer would actually type: the custom domain once it's verified,
// otherwise the provider's own subdomain.
const liveUrl = computed(() => `https://${f.brand_domain_status === 'active' && f.brand_custom_domain ? f.brand_custom_domain : liveHost.value}`)

const previewById = computed(() => brandPreviewById(ownerId.value))
const canOpenLive = computed(() => !isPlatformMode.value && !!f.brand_enabled && wildcardDnsAvailable())
const openSiteLabel = computed(() => canOpenLive.value ? 'Open site' : 'Open preview')
const websiteUrl = computed(() => isPlatformMode.value ? siteOrigin.value + '/' : brandSiteUrl({
  slug: f.brand_subdomain || username.value,
  ownerId: ownerId.value,
  published: canOpenLive.value,
  customDomain: f.brand_domain_status === 'active' ? f.brand_custom_domain : '',
}))
const websiteAddress = computed(() => websiteUrl.value.replace(/^https?:\/\//, '').replace(/\/$/, ''))
async function copyLink() {
  try { await navigator.clipboard.writeText(websiteUrl.value); toast.success('Link copied.') }
  catch { toast.error('Could not copy — select and copy manually.') }
}
function openPreview() { window.open(websiteUrl.value, '_blank', 'noopener,noreferrer') }
function openMarketplace() { openPreview() }

// Custom domain setup moved to its own page (My Website → Custom domain, /website-domain).
// f.brand_custom_domain/status stay loaded here for the address CTA + SEO snippet.

// ── Preview iframe ──────────────────────────────────────────────────────────────
const iframeSrc = computed(() => (isPlatformMode.value ? (siteOrigin.value + '/?preview=1') : previewById.value) + '&editor=1')
function reloadPreview() { iframeKey.value++ }

// ── SEO snippet preview ─────────────────────────────────────────────────────────
const seoMetadata = computed(() => websiteMetadata({ name: f.brand_name, tagline: f.brand_tagline, metaTitle: f.brand_meta_title, metaDescription: f.brand_meta_description }))
const seoTitle = computed(() => seoMetadata.value.title)
const seoDesc = computed(() => seoMetadata.value.description)
const seoUrl = computed(() => isPlatformMode.value
  ? siteOrigin.value.replace(/^https?:\/\//, '')
  : (f.brand_domain_status === 'active' && f.brand_custom_domain ? f.brand_custom_domain : liveHost.value))

const design = ref(siteDesign())
const order = ref(sectionOrder())
const orderedSections = computed(() => order.value.map(sectionByKey).filter(Boolean))
const validColours = computed(() => !!normalizeColor(design.value.background, '') && !!normalizeColor(f.brand_primary, ''))
const draftPages = computed(() => {
  const next = withWebsiteSections(pages.value, { ...sections.value })
  return { ...next, home: { ...next.home, design: { ...design.value, background: normalizeColor(design.value.background) }, order: [...order.value] } }
})
const savedSnapshot = ref('')
const snapshot = computed(() => JSON.stringify({ f: { ...f, brand_enabled: undefined, brand_whitelabel: undefined }, pages: draftPages.value }))
const dirty = computed(() => !!savedSnapshot.value && snapshot.value !== savedSnapshot.value)
const setupBusy = computed(() => saving.value || publishing.value || wlbSaving.value ||
  uploading.value || heroUploading.value || heroBgUploading.value || sectionsSaving.value || pagesSaving.value)
const setupReady = computed(() => props.guided && !isPlatformMode.value && !!ownerId.value &&
  !loading.value && !loadError.value && !setupBusy.value && !pageModal.value && canSave.value)
function mayLeaveEditor() {
  return !dirty.value || window.confirm('Leave Site Editor? Your unsaved changes will be lost.')
}
onBeforeRouteLeave(mayLeaveEditor)
// The setup parent can change panels without leaving the current route.
function backToListings() {
  if (!setupBusy.value && mayLeaveEditor()) emit('setup-back')
}
async function finishSetup() {
  if (!setupReady.value) return
  const owner = ownerId.value
  if (dirty.value && !await save()) return
  if (ownerId.value === owner && setupReady.value && !dirty.value) emit('setup-finished')
}
function markSaved() { savedSnapshot.value = snapshot.value }
watch(loading, async value => { if (!value && !loadError.value) { markSaved(); await nextTick(); observePreview(); sendDraft(); scrollToSection(websiteTab.value) } })
function pickPalette(palette) { design.value.background = palette.background; f.brand_primary = palette.primary }
function paletteStyle(palette) { return { background: palette.background, color: contrastText(palette.background), '--swatch': palette.primary } }
const thumbnailStyle = computed(() => ({ background: normalizeColor(design.value.background), color: contrastText(design.value.background), '--theme-primary': normalizeColor(f.brand_primary), '--theme-on': contrastText(f.brand_primary) }))
const draggedSection = ref('')
function moveSection(key, delta) {
  const from = order.value.indexOf(key), to = from + delta
  if (to < 0 || to >= order.value.length) return
  const next = [...order.value]; next.splice(from, 1); next.splice(to, 0, key); order.value = next
}
function dropSection(key) {
  if (!draggedSection.value || key === draggedSection.value) return
  const next = order.value.filter(k => k !== draggedSection.value)
  next.splice(next.indexOf(key), 0, draggedSection.value); order.value = next; draggedSection.value = ''
}
const pageDraftBackup = ref(null)
watch(pageModal, key => { if (key) pageDraftBackup.value = JSON.parse(JSON.stringify(pages.value[key])) })
function cancelPageEdit() { if (pageModal.value && pageDraftBackup.value) pages.value[pageModal.value] = pageDraftBackup.value; pageModal.value = '' }
const previewFrame = ref(null), previewStage = ref(null)
const previewScale = ref(0), previewHeight = ref(800)
const viewportWidth = computed(() => previewDevice.value === 'mobile' ? 390 : 1120)
function sizePreview() {
  if (!previewStage.value) return
  const width = previewStage.value.clientWidth - 40
  const height = previewStage.value.clientHeight - 40
  if (width <= 0 || height <= 0) return
  previewScale.value = Math.min(1, width / viewportWidth.value)
  previewHeight.value = Math.floor(height / previewScale.value)
}
let previewObserver, draftTimer
function observePreview() {
  previewObserver?.disconnect()
  if (previewStage.value) { previewObserver = new ResizeObserver(sizePreview); previewObserver.observe(previewStage.value); sizePreview() }
}
watch(previewDevice, sizePreview)
function sendDraft() {
  if (loading.value || !validColours.value || !previewFrame.value?.contentWindow) return
  previewFrame.value.contentWindow.postMessage(JSON.parse(JSON.stringify({
    type: 'bookboll-site-draft', ownerId: isPlatformMode.value ? '' : ownerId.value,
    draft: { name: f.brand_name, tagline: f.brand_tagline, metaTitle: f.brand_meta_title, metaDescription: f.brand_meta_description, logo: f.brand_logo_url, primary: f.brand_primary, design: design.value, pages: draftPages.value },
  })), new URL(iframeSrc.value).origin)
}
watch(snapshot, () => { clearTimeout(draftTimer); draftTimer = setTimeout(sendDraft, 100) })
function onPreviewReady(event) {
  if (event.source === previewFrame.value?.contentWindow && event.origin === new URL(iframeSrc.value).origin && event.data?.type === 'bookboll-site-ready') sendDraft()
}
function beforeUnload(event) { if (dirty.value) { event.preventDefault(); event.returnValue = '' } }
onMounted(() => { window.addEventListener('message', onPreviewReady); window.addEventListener('beforeunload', beforeUnload) })
onUnmounted(() => { previewObserver?.disconnect(); clearTimeout(draftTimer); clearTimeout(adminSaveTimer); window.removeEventListener('message', onPreviewReady); window.removeEventListener('beforeunload', beforeUnload) })
</script>



<template>
  <div class="page website-page" :class="{ 'se-guided': guided }">
    <header v-if="guided" class="se-setup-header">
      <button type="button" class="se-back" aria-label="Back to listings" :disabled="setupBusy" @click="backToListings">
        <ArrowLeft :size="17" aria-hidden="true" /><span>Back<span class="se-back-detail"> to listings</span></span>
      </button>
      <h1>Your website</h1>
      <span role="status">{{ saving ? 'Saving…' : dirty ? 'Unsaved changes' : '' }}</span>
      <SetupThemeToggle />
      <button type="button" class="wl-btn wl-btn-primary" :disabled="!setupReady" @click="finishSetup">
        <Check :size="17" aria-hidden="true" /> Finish setup
      </button>
    </header>
    <header v-else class="se-header">
      <div class="se-heading"><button v-if="dashboardNavigation" class="wl-icon-btn se-nav-toggle" aria-label="Open dashboard navigation" @click="dashboardNavigation.toggle"><Menu :size="21" /></button><span class="se-icon"><Globe2 :size="23" /></span><div><h1>Site Editor</h1><p>{{ isPlatformMode ? 'Bookboll marketplace' : (f.brand_name || 'Your business website') }}</p></div></div>
      <div class="se-header-actions"><span class="se-save-status" role="status">{{ saving ? 'Saving…' : dirty ? 'Unsaved changes' : 'All changes saved' }}</span>
        <button class="wl-btn wl-btn-soft" @click="isPlatformMode ? openMarketplace() : openPreview()"><ExternalLink :size="15" /> Open</button>
        <button v-if="!isPlatformMode && !f.brand_enabled" class="wl-btn wl-btn-soft" :disabled="saving || !canSave || uploading || heroBgUploading || !dirty" @click="save">Save changes</button>
        <button v-if="!isPlatformMode && !f.brand_enabled" class="wl-btn wl-btn-primary" :disabled="saving || publishing || !canSave || uploading || heroBgUploading" @click="setPublished(true)">Publish site</button>
        <button v-else class="wl-btn wl-btn-primary" :disabled="saving || !canSave || uploading || heroBgUploading || !dirty" @click="save"><Check :size="16" /> Save changes</button>
      </div>
    </header>
    <div v-if="loading" class="se-loading" role="status"><Loader :size="24" class="spin" /> Loading your website…</div>
    <div v-else-if="loadError" class="wl-empty"><h3>{{ loadError }}</h3><button class="wl-btn wl-btn-primary" @click="load">Try again</button></div>
    <div v-else-if="!isPlatformMode && !ownerId" class="wl-empty"><Globe2 :size="30" /><h3>Select a business to edit its website.</h3></div>
    <div v-else class="se-workspace">
      <aside class="se-panel" aria-label="Website controls" :inert="saving || publishing" :aria-busy="saving || publishing">
        <nav class="se-tabs" aria-label="Site Editor sections">
          <button v-for="tab in websiteTabs" :key="tab.key" :class="{active: websiteTab === tab.key}" :aria-current="websiteTab === tab.key ? 'location' : undefined" @click="scrollToSection(tab.key)"><component :is="tab.icon" :size="17" /><span>{{ tab.label }}</span></button>
        </nav>
        <div ref="panelScroll" class="se-panel-scroll" @scroll.passive="trackEditorSection">
          <div v-if="!isPlatformMode && verificationIssue" class="wl-card" role="status">
            <p class="wl-warn">{{ verificationIssue }}</p>
            <button type="button" class="wl-btn wl-btn-soft" :disabled="saving" @click="checkWebsiteSections">Check again</button>
          </div>
          <section data-editor-section="appearance" class="wl-card se-site-card">
            <div class="se-row"><h2>{{ isPlatformMode ? 'Marketplace website' : 'Business website' }}</h2><span class="se-status" :class="{live: isPlatformMode || f.brand_enabled}"><i />{{ isPlatformMode || f.brand_enabled ? 'Live' : 'Unpublished' }}</span></div>
            <p v-if="!guided">Your colours, photos and content. Preview every change before saving.</p>
            <div class="se-address"><Globe2 :size="15" /><span>{{ websiteAddress }}</span><button class="wl-icon-btn" aria-label="Copy website address" title="Copy link" @click="copyLink"><Copy :size="16" /></button><a class="wl-icon-btn" :href="websiteUrl" target="_blank" rel="noopener noreferrer" aria-label="Open website in a new tab" title="Open site"><ExternalLink :size="16" /></a></div>
            <div v-if="guided" class="se-setup-actions">
              <button type="button" class="wl-btn wl-btn-soft" :disabled="!setupReady || !dirty" @click="save">{{ f.brand_enabled ? 'Save changes' : 'Save draft' }}</button>
              <button v-if="!f.brand_enabled" type="button" class="wl-btn wl-btn-blue" :disabled="!setupReady" @click="setPublished(true)"><Globe2 :size="15" aria-hidden="true" /> Publish site</button>
            </div>
            <router-link v-else to="/website-domain" class="wl-btn wl-btn-blue se-wide"><Link2 :size="15" /> {{ !isPlatformMode && f.brand_custom_domain ? 'Manage custom domain' : 'Connect custom domain' }} <ArrowRight :size="14" /></router-link>
          </section>

          <section class="wl-card se-appearance">
            <header class="se-card-heading"><span class="se-icon"><Palette :size="21" /></span><div><h2>Appearance</h2><p>Theme and colours</p></div></header>
            <div v-if="!isPlatformMode" class="se-card-part">
              <h3>Choose your style</h3><p>Change the look. Keep your content.</p>
              <div class="se-theme-grid">
                <button v-for="theme in SITE_THEMES" :key="theme.id" class="se-theme" :class="{selected: design.theme === theme.id}" :aria-pressed="design.theme === theme.id" @click="design.theme = theme.id">
                  <span class="se-theme-preview" :class="theme.id" :style="thumbnailStyle" aria-hidden="true"><span class="mini-nav"><i />•••</span><span class="mini-hero"><span class="mini-copy"><b>Your <br />next session.</b><i /><span class="mini-button"></span></span><span class="mini-art"><i /><i /></span></span><span class="mini-cards"><i /><i /><i /></span></span>
                  <span class="se-theme-name">{{ theme.name }}<Check v-if="design.theme === theme.id" :size="16" /></span><small>{{ theme.description }}</small>
                </button>
              </div>
            </div>
            <div class="se-card-part">
              <h3>Colours</h3><p>Start with a palette, or make it your own.</p>
              <div class="se-palettes">
                <button v-for="palette in SITE_PALETTES" :key="palette.name" :aria-label="'Use ' + palette.name + ' palette'" :aria-pressed="design.background === palette.background && f.brand_primary === palette.primary" @click="pickPalette(palette)">
                  <span :style="paletteStyle(palette)"><b>Aa</b><i /></span><small>{{ palette.name }}</small>
                </button>
              </div>
              <div class="se-colour-field"><label for="site-background">Background<small>The page behind your content</small></label><div class="se-colour-input"><input type="color" :value="normalizeColor(design.background)" @input="design.background = $event.target.value" aria-label="Choose background colour" /><input id="site-background" v-model="design.background" maxlength="7" aria-label="Background hex colour" spellcheck="false" /></div></div>
              <div class="se-colour-field"><label for="site-primary">Primary<small>Buttons and highlights</small></label><div class="se-colour-input"><input type="color" :value="normalizeColor(f.brand_primary)" @input="f.brand_primary = $event.target.value" aria-label="Choose primary colour" /><input id="site-primary" v-model="f.brand_primary" maxlength="7" aria-label="Primary hex colour" spellcheck="false" /></div></div>
              <p v-if="!validColours" class="se-error" role="alert">Enter a hex colour, such as #2563eb.</p>
              <div class="se-colour-note"><Check :size="16" /> Text, cards and button labels adjust automatically.</div>
            </div>
          </section>

          <section class="wl-card">
            <h2>Website identity</h2><label class="wl-field"><span class="wl-label">Website name</span><input class="wl-input" v-model="f.brand_name" maxlength="160" /></label><label class="wl-field"><span class="wl-label">Tagline</span><textarea class="wl-input" rows="2" v-model="f.brand_tagline" maxlength="500" /><small v-if="isPlatformMode">Used as your search description when the SEO description is blank.</small></label>
          </section>

          <section data-editor-section="images" class="wl-card">
            <header class="se-card-heading"><span class="se-icon rose"><Images :size="21" /></span><div><h2>Logo &amp; banner</h2><p>Your brand, front and centre</p></div></header>
            <div class="se-card-part">
              <div class="se-image-fields"><div><h3>Logo</h3><button class="se-image-upload logo" :disabled="uploading" @click="logoInput?.click()"><img v-if="f.brand_logo_url" :src="f.brand_logo_url" alt="Website logo" /><Upload v-else :size="25" /><span>{{ uploading ? 'Uploading…' : f.brand_logo_url ? 'Replace logo' : 'Add logo' }}</span></button><button v-if="f.brand_logo_url" class="se-text-btn" @click="f.brand_logo_url = ''">Remove</button></div>
                <div v-if="!isPlatformMode"><h3>Welcome banner</h3><button class="se-image-upload banner" :disabled="heroBgUploading" @click="heroBgInput?.click()"><img v-if="pages.home.hero_image" :src="pages.home.hero_image" alt="Welcome banner" /><ImageIcon v-else :size="25" /><span>{{ heroBgUploading ? 'Uploading…' : pages.home.hero_image ? 'Replace banner' : 'Add banner' }}</span></button><button v-if="pages.home.hero_image" class="se-text-btn" @click="removeHeroBg">Remove</button></div></div>
              <input ref="logoInput" type="file" accept="image/*" hidden @change="onLogoPick" /><input ref="heroBgInput" type="file" accept="image/*" hidden @change="onHeroBgPick" />
              <p v-if="!guided">Images go live when you save changes.</p>
              <router-link to="/banners" class="wl-btn wl-btn-blue se-wide"><Images :size="15" /> Manage additional banners <ArrowRight :size="14" /></router-link>
            </div>
          </section>

          <section v-if="!isPlatformMode" data-editor-section="content" class="wl-card">
            <header class="se-card-heading"><span class="se-icon violet"><LayoutDashboard :size="21" /></span><div><h2>Sections &amp; content</h2><p>Arrange what customers see</p></div></header>
            <div class="se-card-part"><div class="se-row"><h3>Your sections</h3><span class="se-count">{{ sectionCount }} / {{ WEBSITE_SECTIONS.length }}</span></div><p>Drag to reorder, or use the arrow buttons.</p>
              <div class="se-sections">
                <article v-for="(section,index) in orderedSections" :key="section.key" class="se-section" :class="{hidden: !sections[section.key]}" @dragover.prevent @drop.prevent="dropSection(section.key)">
                  <div class="se-section-main"><span class="se-grip" draggable="true" @dragstart="draggedSection = section.key" @dragend="draggedSection = ''" :aria-label="'Drag ' + section.name"><GripVertical :size="17" /></span><span class="se-section-icon"><component :is="sectionTools[section.key].icon" :size="21" /></span><div><h3>{{ section.name }}</h3><small>{{ sectionContentHint(section.key) || section.description }}</small></div></div>
                  <div class="se-section-actions"><button class="wl-icon-btn" :disabled="index === 0" :aria-label="'Move ' + section.name + ' up'" @click="moveSection(section.key,-1)"><ChevronUp :size="17" /></button><button class="wl-icon-btn" :disabled="index === orderedSections.length - 1" :aria-label="'Move ' + section.name + ' down'" @click="moveSection(section.key,1)"><ChevronDown :size="17" /></button><span />
                    <button class="wl-btn wl-btn-soft" :aria-pressed="sections[section.key]" :aria-label="'Toggle ' + section.name + ' visibility'" @click="sections[section.key] = !sections[section.key]"><Eye v-if="sections[section.key]" :size="16" /><EyeOff v-else :size="16" />{{ sections[section.key] ? 'Visible' : 'Hidden' }}</button>
                    <button v-if="section.key === 'hero'" class="wl-btn wl-btn-soft" @click="scrollToSection('images')"><Pencil :size="15" /> Edit</button>
                    <button v-else-if="sectionTools[section.key].page" class="wl-btn wl-btn-soft" @click="pageModal = sectionTools[section.key].page"><Pencil :size="15" /> Edit</button>
                    <router-link v-else class="wl-btn wl-btn-soft" :to="sectionTools[section.key].to"><Pencil :size="15" /> Edit</router-link>
                  </div>
                </article>
              </div>
            </div>
          </section>

          <section v-if="!isPlatformMode" data-editor-section="settings" class="wl-card">
            <h2>Publishing &amp; branding</h2>
            <p>{{ f.brand_enabled ? 'Your website is available to customers.' : 'Your website is only available in preview.' }}</p>
            <button v-if="!guided || f.brand_enabled" class="wl-btn wl-btn-soft se-wide" :disabled="publishing || saving" @click="setPublished(!f.brand_enabled)">{{ f.brand_enabled ? 'Unpublish site' : 'Publish site' }}</button>
            <div class="se-row se-branding-row"><div><h3>Bookboll branding</h3><p>Show the powered-by badge.</p></div><button class="se-switch" role="switch" :aria-checked="!f.brand_whitelabel" aria-label="Show Bookboll branding" :disabled="wlbSaving" @click="toggleWhitelabel"><i /></button></div>
          </section>
        <!-- Languages (provider storefront only) — one dropdown + compact code pills -->
        <div v-if="!isPlatformMode" class="wl-card">
          <div class="wl-card-title"><Languages :size="14" style="vertical-align:-2px" /> Site languages</div>
          <div class="wl-card-sub">Pick the languages your site offers — leave empty to offer all {{ SUPPORTED_LOCALES.length }}. Everything is translated automatically.</div>
          <div class="wl-lang-row" data-no-translate>
            <MultiSelect v-model="f.brand_languages" :options="langOptions" placeholder="All languages (default)" :max-display="2" />
          </div>
          <div class="wl-lang-minis" data-no-translate>
            <span class="wl-lang-mini locked" title="English is always available">EN</span>
            <span v-for="c in f.brand_languages" :key="c" class="wl-lang-mini">{{ langShort(c) }}</span>
            <span v-if="langAll" class="wl-lang-mini all">+ all {{ SUPPORTED_LOCALES.length - 1 }} more</span>
          </div>
        </div>

        <!-- SEO -->
        <div :data-editor-section="isPlatformMode ? 'settings' : undefined" class="wl-card">
          <div class="wl-card-title"><Search :size="14" style="vertical-align:-2px" /> Search engine listing (SEO)</div>
          <div class="wl-card-sub">{{ isPlatformMode ? 'Your homepage title and search preview.' : 'Your homepage title and shared link preview.' }} Leave blank to use your name &amp; tagline.</div>
          <label class="wl-field">
            <span class="wl-label">Meta title <em>{{ (f.brand_meta_title || '').length }}/60</em></span>
            <input class="wl-input" v-model="f.brand_meta_title" maxlength="60" placeholder="e.g. Cairo Elite Sports — Book courts &amp; classes" />
          </label>
          <label class="wl-field">
            <span class="wl-label">Meta description <em>{{ (f.brand_meta_description || '').length }}/160</em></span>
            <textarea class="wl-input wl-textarea" v-model="f.brand_meta_description" maxlength="160" rows="2" placeholder="A short sentence describing your site for search results."></textarea>
          </label>
          <div class="seo-snippet">
            <div class="seo-snip-url">{{ seoUrl }}</div>
            <div class="seo-snip-title">{{ seoTitle }}</div>
            <div class="seo-snip-desc">{{ seoDesc }}</div>
          </div>
        </div>


        <div v-if="isPlatformMode" class="wl-card wl-admincard">
          <div class="wl-card-title"><LayoutDashboard :size="14" style="vertical-align:-2px" /> Admin dashboard</div>
          <div class="wl-card-sub">The logo &amp; accent colour of the internal dashboard your team uses — separate from the customer marketplace above. Changes here apply instantly.</div>

          <!-- Dark preview of the dashboard chrome -->
          <div class="wl-admin-prev" :style="{ '--adm': adminActivePrimary }">
            <div class="wl-admin-mark" :class="{ img: f.admin_logo_url }"
                 :style="f.admin_logo_url ? { backgroundImage: `url(${f.admin_logo_url})` } : {}">
              <BrandMark v-if="!f.admin_logo_url" />
            </div>
            <div class="wl-admin-txt"><b>Bookboll</b><span>Admin Portal</span></div>
            <span class="wl-admin-btn">Button</span>
          </div>

          <!-- Logo -->
          <div class="wl-logo-row" style="margin-top:14px;">
            <div class="wl-logo-prev" :class="{ img: f.admin_logo_url }"
                 :style="f.admin_logo_url ? { backgroundImage: `url(${f.admin_logo_url})` } : { background: `linear-gradient(135deg, color-mix(in srgb, ${adminActivePrimary}, #fff 18%), ${adminActivePrimary})` }">
              <BrandMark v-if="!f.admin_logo_url" />
            </div>
            <div class="wl-logo-actions">
              <button class="wl-btn wl-btn-soft" :disabled="adminUploading" @click="adminLogoInput?.click()">
                <Loader v-if="adminUploading" :size="15" class="spin" /><Upload v-else :size="15" />
                {{ adminUploading ? 'Uploading…' : (f.admin_logo_url ? 'Replace logo' : 'Upload logo') }}
              </button>
              <button v-if="f.admin_logo_url" class="wl-btn wl-btn-ghost" @click="removeAdminLogo">Remove</button>
              <input ref="adminLogoInput" type="file" accept="image/*" hidden @change="onAdminLogoPick" />
              <div class="wl-admin-hint">Square image. Empty = the built-in Bookboll mark.</div>
            </div>
          </div>

          <!-- Accent colour: presets + custom -->
          <div class="wl-admin-colors">
            <span class="wl-label">Accent colour</span>
            <div class="wl-admin-swatches">
              <button v-for="c in ADMIN_PRESETS" :key="c" type="button" class="wl-admin-sw"
                      :aria-label="c === DEFAULT_ADMIN_PRIMARY ? 'Bookboll blue (default)' : 'Accent colour '+c"
                      :aria-pressed="adminActivePrimary.toLowerCase() === c.toLowerCase()"
                      :class="{ on: adminActivePrimary.toLowerCase() === c.toLowerCase() }"
                      :style="{ background: c }" @click="pickAdminPrimary(c)">
                <Check v-if="adminActivePrimary.toLowerCase() === c.toLowerCase()" :size="14" />
              </button>
              <label class="wl-admin-custom" title="Custom colour">
                <input type="color" :value="adminActivePrimary" @input="f.admin_primary = $event.target.value; persistAdminBrand({ quiet: true })" @change="persistAdminBrand()" />
                <span :style="{ background: adminActivePrimary }"></span>
              </label>
            </div>
          </div>
          <button class="wl-btn wl-btn-ghost wl-reset" @click="resetAdminPrimary">Reset dashboard colour</button>
        </div>


        </div>
      </aside>
      <section class="se-preview" aria-label="Website preview">
        <header class="se-preview-toolbar"><span class="se-preview-label"><i /> Live preview</span><div class="se-device-switch"><button aria-label="Desktop" :class="{active: previewDevice === 'desktop'}" :aria-pressed="previewDevice === 'desktop'" @click="previewDevice = 'desktop'"><Monitor :size="16" /><span>Desktop</span></button><button aria-label="Mobile" :class="{active: previewDevice === 'mobile'}" :aria-pressed="previewDevice === 'mobile'" @click="previewDevice = 'mobile'"><Smartphone :size="16" /><span>Mobile</span></button></div><button class="se-refresh" @click="reloadPreview" aria-label="Refresh preview"><RefreshCw :size="16" /></button></header>
        <div ref="previewStage" class="se-preview-stage"><div v-if="previewScale" class="se-frame-wrap" :class="previewDevice" :style="{width: viewportWidth * previewScale + 'px', height: previewHeight * previewScale + 'px'}"><iframe ref="previewFrame" :key="iframeKey" :src="iframeSrc" @load="sendDraft" title="Website live preview" :style="{width: viewportWidth + 'px', height: previewHeight + 'px', transform: 'scale(' + previewScale + ')'}"></iframe></div></div>
        <footer class="se-preview-footer">Preview of your {{ dirty ? 'unsaved changes' : 'saved website' }} <span>·</span> {{ !isPlatformMode && !f.brand_enabled ? 'Publish when you’re ready' : 'Save changes to update your website' }}</footer>
      </section>
    </div>
    <!-- About page editor — one box of text, that's the whole setup -->
    <div v-if="pageModal === 'about'" class="modal-backdrop" @click.self="cancelPageEdit">
      <div class="modal wl-page-modal" v-dialog="cancelPageEdit">
        <div class="modal-header"><div class="modal-title">About us</div>
          <button class="wl-icon-btn" @click="cancelPageEdit" aria-label="Close"><X :size="16" /></button></div>
        <div class="modal-body">
          <p class="wl-pm-hint">Tell customers who you are — 2 or 3 short paragraphs is perfect. Use Save changes when you’re ready to publish your edits.</p>
          <textarea v-model="pages.about.text" rows="8" aria-label="About your business" class="wl-input wl-textarea"
            placeholder="We're a family-run sports club in Doha, open since 2015…"></textarea>

          <!-- Page banner (optional) — shared shape for both page modals -->
          <div class="wl-pm-hero">
            <div class="wl-pm-hero-head">Page banner <em>optional — a colored banner shows by default</em></div>
            <div class="wl-pm-grid">
              <label class="wl-field"><span class="wl-label">Banner title</span><input class="wl-input" v-model="pages[pageModal].hero_title" :placeholder="pageModal === 'about' ? `About ${f.brand_name || 'us'}` : 'Get in Touch'" maxlength="60" /></label>
              <label class="wl-field"><span class="wl-label">Banner subtitle</span><input class="wl-input" v-model="pages[pageModal].hero_sub" placeholder="One friendly line under the title" maxlength="120" /></label>
            </div>
            <div class="wl-pm-hero-img">
              <span v-if="pages[pageModal].hero_image" class="wl-pm-hero-thumb" :style="{ backgroundImage: `url(${pages[pageModal].hero_image})` }"></span>
              <button type="button" class="wl-btn wl-btn-soft" :disabled="heroUploading" @click="heroInput?.click()">
                <Loader v-if="heroUploading" :size="14" class="spin" /><Upload v-else :size="14" />
                {{ heroUploading ? 'Uploading…' : (pages[pageModal].hero_image ? 'Replace image' : 'Add background image') }}
              </button>
              <button v-if="pages[pageModal].hero_image" type="button" class="wl-btn wl-btn-ghost" @click="pages[pageModal].hero_image = ''">Remove</button>
              <input ref="heroInput" type="file" accept="image/*" hidden @change="onHeroPick" />
            </div>
          </div>
        </div>
        <div class="modal-footer">
          <button class="btn btn-secondary" @click="cancelPageEdit">Cancel</button>
          <button class="btn btn-primary" :disabled="pagesSaving" @click="savePages"><Check :size="14" />Done</button>
        </div>
      </div>
    </div>

    <!-- Contact page editor — fill any field; empty ones simply don't show -->
    <div v-if="pageModal === 'contact'" class="modal-backdrop" @click.self="cancelPageEdit">
      <div class="modal wl-page-modal" v-dialog="cancelPageEdit">
        <div class="modal-header"><div class="modal-title">Contact us</div>
          <button class="wl-icon-btn" @click="cancelPageEdit" aria-label="Close"><X :size="16" /></button></div>
        <div class="modal-body">
          <p class="wl-pm-hint">Fill in what you have — empty fields just don't appear on the page.</p>
          <div class="wl-pm-grid">
            <label class="wl-field"><span class="wl-label">Phone</span><input class="wl-input" v-model="pages.contact.phone" placeholder="+974 5555 5555" /></label>
            <label class="wl-field"><span class="wl-label">WhatsApp</span><input class="wl-input" v-model="pages.contact.whatsapp" placeholder="+974 5555 5555" /></label>
            <label class="wl-field"><span class="wl-label">Email</span><input class="wl-input" v-model="pages.contact.email" placeholder="hello@yourclub.com" /></label>
            <label class="wl-field"><span class="wl-label">Opening hours</span><input class="wl-input" v-model="pages.contact.hours" placeholder="Daily 7 AM – 11 PM" /></label>
            <label class="wl-field wl-pm-wide"><span class="wl-label">Address</span><input class="wl-input" v-model="pages.contact.address" placeholder="Street, area, city" /></label>
            <label class="wl-field wl-pm-wide"><span class="wl-label">Google Maps link <em>(optional)</em></span><input class="wl-input" v-model="pages.contact.maps_url" placeholder="https://maps.app.goo.gl/…" /></label>
          </div>

          <!-- Page banner (optional) — shared shape for both page modals -->
          <div class="wl-pm-hero">
            <div class="wl-pm-hero-head">Page banner <em>optional — a colored banner shows by default</em></div>
            <div class="wl-pm-grid">
              <label class="wl-field"><span class="wl-label">Banner title</span><input class="wl-input" v-model="pages[pageModal].hero_title" :placeholder="pageModal === 'about' ? `About ${f.brand_name || 'us'}` : 'Get in Touch'" maxlength="60" /></label>
              <label class="wl-field"><span class="wl-label">Banner subtitle</span><input class="wl-input" v-model="pages[pageModal].hero_sub" placeholder="One friendly line under the title" maxlength="120" /></label>
            </div>
            <div class="wl-pm-hero-img">
              <span v-if="pages[pageModal].hero_image" class="wl-pm-hero-thumb" :style="{ backgroundImage: `url(${pages[pageModal].hero_image})` }"></span>
              <button type="button" class="wl-btn wl-btn-soft" :disabled="heroUploading" @click="heroInput?.click()">
                <Loader v-if="heroUploading" :size="14" class="spin" /><Upload v-else :size="14" />
                {{ heroUploading ? 'Uploading…' : (pages[pageModal].hero_image ? 'Replace image' : 'Add background image') }}
              </button>
              <button v-if="pages[pageModal].hero_image" type="button" class="wl-btn wl-btn-ghost" @click="pages[pageModal].hero_image = ''">Remove</button>
              <input ref="heroInput" type="file" accept="image/*" hidden @change="onHeroPick" />
            </div>
          </div>
        </div>
        <div class="modal-footer">
          <button class="btn btn-secondary" @click="cancelPageEdit">Cancel</button>
          <button class="btn btn-primary" :disabled="pagesSaving" @click="savePages"><Check :size="14" />Done</button>
        </div>
      </div>
    </div>
  </div>
</template>
<style scoped>
.wl-empty { display: flex; flex-direction: column; align-items: center; gap: 10px; text-align: center; padding: 60px 24px; color: var(--text-muted); background: var(--surface, #ffffff); border: 1px solid var(--border); border-radius: 16px; }
.wl-empty h3 { margin: 4px 0 0; color: var(--text); font-size: 17px; }
.wl-empty p { max-width: 420px; margin: 0; font-size: 13.5px; line-height: 1.5; }
.spin { animation: wlspin 1s linear infinite; }
@keyframes wlspin { to { transform: rotate(360deg); } }

.wl-layout { display: flex; flex-direction: column; gap: 18px; }
.wl-col { min-width: 0; }
/* Settings cards flow into balanced columns — fills the horizontal space and
   roughly halves the page height instead of one tall 760px stack. */
.wl-settings { width: 100%; columns: 360px 3; column-gap: 16px; }
.wl-settings > .wl-card { break-inside: avoid; margin: 0 0 16px; }
.wl-settings > .wl-save { break-inside: avoid; column-span: all; margin-top: 2px; }

/* SEO snippet preview */
.wl-input.wl-textarea { height: auto; min-height: 100px; padding: 10px 12px; resize: vertical; line-height: 1.45; font-family: inherit; }
.seo-snippet { margin-top: 14px; padding: 12px 14px; border: 1px solid var(--border); border-radius: 10px; background: var(--bg); }
.seo-snip-url { font-size: 12px; color: var(--text-muted); }
.seo-snip-title { font-size: 16px; color: var(--primary-ink); font-weight: 500; margin-top: 2px; line-height: 1.3; }
.seo-snip-desc { font-size: 12.5px; color: var(--text-secondary); margin-top: 3px; line-height: 1.45; }

/* Custom domain */
.dom-row { display: flex; align-items: center; gap: 8px; margin-top: 14px; padding: 10px 12px; background: var(--bg); border: 1px solid var(--border); border-radius: 10px; }
.dom-badge { display: inline-flex; align-items: center; gap: 4px; font-size: 11.5px; font-weight: 700; padding: 3px 9px; border-radius: 999px; }
.dom-badge.ok { background: var(--positive-bg, #dcfce7); color: var(--positive-ink, #15803d); }
.dom-badge.pending { background: var(--info-bg, #dbeafe); color: var(--info-ink, #1d4ed8); }
.dns-box { margin-top: 12px; padding: 12px 14px; border: 1px dashed var(--border); border-radius: 10px; background: var(--surface, #ffffff); }
.dns-title { font-size: 12.5px; font-weight: 600; color: var(--text); margin-bottom: 8px; }
.dns-rec { display: flex; gap: 10px; font-size: 13px; padding: 3px 0; }
.dns-rec span { width: 52px; color: var(--text-muted); font-size: 12px; }
.dns-rec b { font-family: 'SF Mono', Monaco, monospace; font-size: 12.5px; color: var(--text); }
.wl-save-inline { margin-top: 12px; }

/* Live preview (real iframe) */
.wl-preview-bottom { background: var(--surface, #ffffff); border: 1px solid var(--border); border-radius: 16px; padding: 16px; }
.wl-preview-head { display: flex; align-items: center; justify-content: space-between; margin-bottom: 12px; gap: 10px; flex-wrap: wrap; }
.wl-preview-tools { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
.wl-preview-description { margin: 6px 0 0; max-width: 65ch; font-size: 13px; line-height: 1.5; color: var(--text-muted); }
.wl-preview-head .wl-preview-label { margin: 0; }
.wl-preview-tools .wl-icon-btn { width: 40px; height: 40px; }
.wl-device-toggle { display: inline-flex; border: 1px solid var(--border); border-radius: 8px; overflow: hidden; }
.wl-device-toggle button { min-width: 40px; min-height: 40px; padding: 8px 12px; gap: 7px; display: flex; align-items: center; justify-content: center; background: var(--surface, #ffffff); color: var(--text-muted); border: none; cursor: pointer; font-size: 12px; font-weight: 600; }
.wl-device-toggle button.on { background: var(--primary); color: #fff; }
.wl-frame-wrap { background: var(--bg, #f1f5f9); border: 1px solid var(--border); border-radius: 12px; padding: 12px; display: flex; justify-content: center; }
.wl-frame-wrap.desktop .wl-frame { width: 100%; height: clamp(680px, 78vh, 960px); }
.wl-frame-wrap.mobile .wl-frame { width: 390px; max-width: 100%; height: 844px; border-radius: 22px; box-shadow: 0 6px 24px rgba(0,0,0,.12); }
.wl-frame { display: block; min-width: 0; box-sizing: border-box; border: 1px solid var(--border); border-radius: 10px; background: var(--surface, #ffffff); }
@media (max-width: 480px) { .wl-device-toggle button span { display: none; } }

.wl-card { background: var(--surface, #ffffff); border: 1px solid var(--border); border-radius: 14px; padding: 18px; }
.wl-card-title { font-size: 14.5px; font-weight: 800; color: var(--text); }
.wl-card-sub { font-size: 12.5px; color: var(--text-muted); margin-top: 2px; }
.wl-sections h2 { margin: 0; }
.wl-sections > p { line-height: 1.6; }
.wl-section-list { margin-top: 14px; }
.wl-section-row { display: flex; align-items: center; justify-content: space-between; gap: 16px; padding: 12px 0; border-bottom: 1px solid var(--border); cursor: pointer; }
.wl-section-copy { display: grid; gap: 4px; min-width: 0; }
.wl-section-name { font-size: 13.5px; font-weight: 700; color: var(--text); }
.wl-section-desc { font-size: 12px; line-height: 1.5; color: var(--text-muted); }
.wl-section-control { display: flex; align-items: center; gap: 8px; flex-shrink: 0; }
.wl-section-state { font-size: 11.5px; color: var(--text-muted); }
.wl-section-switch { position: relative; display: grid; place-items: center; width: 44px; height: 44px; }
.wl-section-switch input { position: absolute; inset: 0; width: 100%; height: 100%; margin: 0; opacity: 0; cursor: pointer; }
.wl-section-switch > span { pointer-events: none; width: 42px; height: 24px; border-radius: 20px; background: var(--text-muted); position: relative; }
.wl-section-switch > span::before { content: ''; position: absolute; top: 3px; left: 3px; width: 18px; height: 18px; border-radius: 50%; background: #fff; transition: transform .15s; }
.wl-section-switch input:checked + span { background: #0f766e; }
.wl-section-switch input:checked + span::before { transform: translateX(18px); }
.wl-section-switch input:focus-visible + span { outline: 2px solid var(--text); outline-offset: 4px; }
.wl-section-switch input:disabled + span { opacity: .5; }
.wl-section-actions { display: flex; justify-content: space-between; align-items: center; gap: 12px; margin-top: 16px; }
.wl-section-actions > span { font-size: 12px; color: var(--text-muted); }
.wl-section-notice { margin-top: 14px; padding: 14px; border: 1px solid var(--border); border-inline-start: 3px solid #d97706; border-radius: 8px; background: var(--bg); color: var(--text); font-size: 12.5px; line-height: 1.6; }
.wl-section-notice p { margin: 5px 0 10px; color: var(--text-muted); }
@media (max-width: 480px) { .wl-section-row { gap: 10px; } .wl-section-state { display: none; } }

.wl-status { display: flex; align-items: center; justify-content: space-between; gap: 12px; }
.wl-switch { position: relative; display: inline-block; width: 46px; height: 26px; flex-shrink: 0; }
.wl-switch input { opacity: 0; width: 0; height: 0; }
.wl-slider { position: absolute; inset: 0; background: #cbd5e1; border-radius: 999px; transition: .2s; }
.wl-slider::before { content: ''; position: absolute; height: 20px; width: 20px; left: 3px; top: 3px; background: #fff; border-radius: 50%; transition: .2s; }
.wl-switch input:checked + .wl-slider { background: #0f766e; }
.wl-switch input:checked + .wl-slider::before { transform: translateX(20px); }

.wl-linkrow { display: flex; align-items: center; gap: 8px; margin-top: 14px; padding: 10px 12px; background: var(--bg); border: 1px solid var(--border); border-radius: 10px; color: var(--text-muted); }
.wl-link { flex: 1; min-width: 0; font-weight: 700; color: var(--text); font-size: 13.5px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.wl-icon-btn { width: 32px; height: 32px; border: 1px solid var(--border); background: var(--surface, #ffffff); border-radius: 8px; color: var(--text-muted); cursor: pointer; display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
.wl-icon-btn:hover { border-color: #14b8a6; color: var(--primary-ink, #0f766e); }
.wl-hint { font-size: 12px; color: var(--text-muted); margin-top: 10px; line-height: 1.5; }
.wl-hint code { background: var(--bg); padding: 1px 5px; border-radius: 5px; font-size: 11.5px; }

.wl-sub-wrap { display: flex; align-items: stretch; margin-top: 12px; }
.wl-sub-locked { flex: 1; display: flex; align-items: center; gap: 8px; padding: 10px 14px; background: var(--bg, #f8fafc); border: 1.5px solid var(--border, #e2e8f0); border-right: none; border-radius: 10px 0 0 10px; font-size: 14px; font-weight: 700; color: var(--text, #0f172a); }
.wl-sub-locked svg { color: var(--text-light, #94a3b8); flex-shrink: 0; }
.wl-sub-input { border-top-right-radius: 0; border-bottom-right-radius: 0; text-align: right; }
.wl-sub-suffix { display: flex; align-items: center; padding: 0 12px; background: var(--bg); border: 1px solid var(--border); border-left: none; border-radius: 0 9px 9px 0; font-size: 13px; color: var(--text-muted); font-weight: 600; }
.wl-sub-status { display: flex; align-items: center; gap: 5px; font-size: 12.5px; margin-top: 8px; color: var(--text-muted); }
.wl-sub-status.ok { color: var(--primary-ink, #0f766e); }
.wl-sub-status.taken, .wl-sub-status.invalid { color: var(--danger-ink, #dc2626); }

.wl-field { display: block; margin-top: 14px; }
.wl-label { display: block; font-size: 12.5px; font-weight: 700; color: var(--text-muted); margin-bottom: 6px; }
.wl-label em { font-weight: 500; font-style: normal; color: var(--text-light, #94a3b8); }
.wl-input { width: 100%; height: 40px; padding: 0 12px; border: 1px solid var(--border); border-radius: 9px; font-size: 14px; color: var(--text); background: var(--surface, #ffffff); box-sizing: border-box; }
.wl-input:focus { outline: none; border-color: #14b8a6; box-shadow: 0 0 0 3px rgba(15,118,110,.12); }

.wl-logo-row { display: flex; gap: 14px; align-items: center; margin-top: 14px; }
.wl-logo-prev { width: 64px; height: 64px; border-radius: 14px; background: linear-gradient(135deg,#14b8a6,#0f766e); color: #fff; display: flex; align-items: center; justify-content: center; font-weight: 800; font-size: 18px; flex-shrink: 0; }
.wl-logo-prev.img { background-size: cover; background-position: center; }
.wl-logo-actions { display: flex; flex-direction: column; gap: 8px; align-items: flex-start; }

/* Homepage hero background picker (sits under the logo row) */
.wl-herobg { display: flex; gap: 14px; align-items: flex-start; margin-top: 16px; padding-top: 16px; border-top: 1px dashed var(--border); }
.wl-herobg-prev { width: 108px; height: 64px; border-radius: 10px; flex-shrink: 0; background: linear-gradient(130deg, var(--primary, #0f766e), #14b8a6); color: rgba(255,255,255,.85); display: flex; align-items: center; justify-content: center; font-size: 10.5px; font-weight: 700; text-transform: uppercase; letter-spacing: .04em; }
.wl-herobg-prev.img { background-size: cover; background-position: center; }
.wl-herobg-label { font-size: 13px; font-weight: 700; color: var(--text); }
.wl-herobg-label em { font-weight: 500; color: var(--text-muted); font-style: normal; }
.wl-herobg-hint { font-size: 12px; color: var(--text-muted); line-height: 1.45; }
.wl-herobg-btns { display: flex; gap: 8px; flex-wrap: wrap; }
.wl-warn { font-size: 11.5px; color: var(--warning-ink, #b45309); }

/* Collapse-proof: minmax(0,1fr) tracks + min-width:0 so the hex input can
   never blow the grid past the (narrow, multi-column) card width; the swatch
   is hard-locked to 44px with the native color-well chrome stripped. */
.wl-colors { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14px; margin-top: 14px; }
.wl-color { min-width: 0; }
.wl-color-row { display: flex; gap: 8px; align-items: center; min-width: 0; }
.wl-swatch { width: 44px; min-width: 44px; max-width: 44px; height: 40px; flex: 0 0 44px; padding: 0; border: 1px solid var(--border); border-radius: 9px; background: none; cursor: pointer; appearance: none; -webkit-appearance: none; }
.wl-swatch::-webkit-color-swatch-wrapper { padding: 3px; }
.wl-swatch::-webkit-color-swatch { border: none; border-radius: 6px; }
.wl-swatch::-moz-color-swatch { border: none; border-radius: 6px; }
.wl-hex { flex: 1 1 0; width: auto; min-width: 0; text-transform: lowercase; font-variant-numeric: tabular-nums; }
.wl-reset { margin-top: 14px; }

/* ── Admin-dashboard branding card (platform mode) ── */
.wl-logo-prev :deep(.bb-mark), .wl-admin-mark :deep(.bb-mark) { width: 66%; height: 66%; }
.wl-admin-prev { display: flex; align-items: center; gap: 11px; margin-top: 12px; padding: 12px 14px; border-radius: 12px; background: #0f172a; }
.wl-admin-mark { width: 38px; height: 38px; border-radius: 10px; display: flex; align-items: center; justify-content: center; color: #fff; overflow: hidden; flex-shrink: 0; background: linear-gradient(135deg, color-mix(in srgb, var(--adm), #fff 18%), var(--adm)); }
.wl-admin-mark.img { background-size: cover; background-position: center; }
.wl-admin-txt { flex: 1; min-width: 0; display: flex; flex-direction: column; line-height: 1.25; }
.wl-admin-txt b { color: #fff; font-size: 14px; font-weight: 800; }
.wl-admin-txt span { color: var(--text-light, #94a3b8); font-size: 10.5px; }
.wl-admin-btn { background: var(--adm); color: #fff; font-size: 12px; font-weight: 700; padding: 7px 13px; border-radius: 8px; }
.wl-admin-hint { font-size: 11.5px; color: var(--text-muted); }
.wl-admin-colors { margin-top: 16px; }
.wl-admin-swatches { display: flex; flex-wrap: wrap; gap: 9px; align-items: center; margin-top: 8px; }
.wl-admin-sw { width: 32px; height: 32px; border-radius: 9px; border: 2px solid transparent; cursor: pointer; display: flex; align-items: center; justify-content: center; color: #fff; box-shadow: inset 0 0 0 1px rgba(0,0,0,.08); }
.wl-admin-sw.on { border-color: var(--text, #0f172a); }
.wl-admin-custom { position: relative; width: 32px; height: 32px; border-radius: 9px; border: 1px dashed var(--border, #cbd5e1); cursor: pointer; display: flex; align-items: center; justify-content: center; overflow: hidden; }
.wl-admin-custom input[type=color] { position: absolute; inset: 0; opacity: 0; cursor: pointer; }
.wl-admin-custom span { width: 20px; height: 20px; border-radius: 6px; box-shadow: inset 0 0 0 1px rgba(0,0,0,.12); }

.wl-auto { display: flex; flex-direction: column; gap: 4px; margin-top: 10px; }
.wl-auto-row { display: flex; align-items: center; gap: 11px; padding: 10px 0; border-top: 1px solid var(--border, #f1f5f9); }
.wl-mod { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 12px 0; border-top: 1px solid var(--border, #f1f5f9); }
.wl-mod:first-of-type { margin-top: 6px; }
.wl-mod-info { display: flex; align-items: center; gap: 11px; min-width: 0; }
.wl-mod-ico { width: 34px; height: 34px; border-radius: 9px; background: var(--primary-soft, #f0fdfa); color: var(--primary-ink, #0f766e); display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
.wl-mod-name { font-size: 13.5px; font-weight: 700; color: var(--text); }
.wl-mod-desc { font-size: 12px; color: var(--text-muted); }

/* Publish state badge */
.wl-live { display: inline-flex; align-items: center; margin-left: 8px; font-size: 10.5px; font-weight: 800; text-transform: uppercase; letter-spacing: .04em; padding: 2px 8px; border-radius: 999px; background: var(--bg, #f1f5f9); color: var(--text-muted, #64748b); vertical-align: 2px; }
.wl-live.on { background: var(--positive-bg, #dcfce7); color: var(--positive-ink, #15803d); }

/* "What shows on your site" — actionable module rows */
/* Site languages — dropdown + compact code pills */
.wl-lang-row { margin-top: 12px; max-width: 320px; }
.wl-lang-minis { display: flex; flex-wrap: wrap; gap: 5px; margin-top: 10px; }
.wl-lang-mini { font-size: 10.5px; font-weight: 800; letter-spacing: .03em; color: var(--primary-ink); background: var(--primary-soft, #f0fdfa); border: 1px solid var(--primary-border, #99f6e4); border-radius: 6px; padding: 2px 7px; }
.wl-lang-mini.locked { color: var(--text-muted, #64748b); background: var(--bg, #f1f5f9); border-color: var(--border, #e2e8f0); }
.wl-lang-mini.all { color: var(--text-muted, #64748b); background: transparent; border-style: dashed; }

/* Own-domain recruitment CTA */
.wl-domain-cta { display: flex; align-items: center; gap: 11px; margin-top: 14px; padding: 11px 13px; border: 1.5px dashed var(--border-strong, #cbd5e1); border-radius: 12px; text-decoration: none; color: var(--text); transition: border-color .12s, background .12s; }
.wl-domain-cta:hover { border-color: var(--primary); background: var(--primary-soft, #f0fdfa); }
.wl-domain-cta-ico { width: 32px; height: 32px; border-radius: 9px; background: var(--primary-soft, #f0fdfa); color: var(--primary-ink); display: inline-flex; align-items: center; justify-content: center; flex-shrink: 0; }
.wl-domain-cta-txt { flex: 1; display: flex; flex-direction: column; gap: 1px; min-width: 0; }
.wl-domain-cta-txt b { font-size: 13.5px; font-weight: 800; }
.wl-domain-cta-txt small { font-size: 12px; color: var(--text-muted); }
.wl-domain-cta > svg:last-child { color: var(--text-light, #94a3b8); flex-shrink: 0; }

.wl-mods { display: flex; flex-direction: column; gap: 8px; margin-top: 12px; }
.wl-mod2 { display: flex; align-items: center; gap: 12px; padding: 12px; border: 1px solid var(--border); border-radius: 12px; background: var(--bg); }
.wl-mod2.on { background: var(--primary-soft, #f0fdfa); border-color: var(--primary-border, #99f6e4); }
.wl-mod-body { flex: 1; min-width: 0; }
.wl-mod-on { display: inline-flex; align-items: center; gap: 3px; margin-left: 8px; font-size: 11px; font-weight: 800; color: var(--positive-ink, #15803d); }
.wl-mod-off { margin-left: 8px; font-size: 11px; font-weight: 700; color: var(--text-light, #94a3b8); }
.wl-mod-add { flex-shrink: 0; display: inline-flex; align-items: center; gap: 4px; padding: 8px 13px; border-radius: 9px; background: var(--primary, #0f766e); color: #fff; font-size: 12.5px; font-weight: 800; text-decoration: none; white-space: nowrap; }
.wl-mod-add:hover { filter: brightness(.94); }
.wl-mod-add.ghost { background: var(--surface, #ffffff); color: var(--text-muted); border: 1px solid var(--border); }
.wl-mod-add.ghost:hover { border-color: var(--primary, #0f766e); color: var(--primary-ink, #0f766e); filter: none; }

.wl-btn { display: inline-flex; align-items: center; gap: 8px; height: 40px; padding: 0 16px; border-radius: 9px; font-size: 13.5px; font-weight: 700; cursor: pointer; border: 1px solid transparent; }
.wl-btn:disabled { opacity: .55; cursor: not-allowed; }
.wl-btn-primary { background: #0f766e; color: #fff; }
.wl-btn-primary:hover:not(:disabled) { background: #0d5e58; }
.wl-btn-soft { background: var(--primary-soft, #f0fdfa); color: var(--primary-ink, #0f766e); border-color: var(--primary-border, #99f6e4); }
.wl-btn-ghost { background: var(--surface, #ffffff); color: var(--text-muted); border-color: var(--border); }
.wl-save { display: flex; justify-content: flex-end; gap: 10px; }
.wl-head-actions { display: flex; align-items: center; gap: 10px; flex-shrink: 0; }
/* Publish is green (go-live) so it never blurs with the teal Save beside it */
.wl-btn-publish { display: inline-flex; align-items: center; gap: 7px; background: #16a34a; border: 1px solid #16a34a; color: #fff; }
.wl-btn-publish:hover { background: #15803d; }

/* ── Live preview ── */
.wl-preview-wrap { position: sticky; top: 18px; background: var(--surface, #ffffff); border: 1px solid var(--border); border-radius: 16px; padding: 16px; }
.wl-preview-label { font-size: 12px; font-weight: 800; color: var(--text-muted); text-transform: uppercase; letter-spacing: .04em; margin-bottom: 10px; }
.wl-mock { border: 1px solid var(--border); border-radius: 14px; overflow: hidden; }
.wl-mock-header { display: flex; align-items: center; justify-content: space-between; padding: 12px 14px; border-bottom: 1px solid #eef2f6; }
.wl-mock-logo { display: flex; align-items: center; gap: 8px; }
.wl-mock-logo-mark { width: 30px; height: 30px; border-radius: 8px; background: linear-gradient(135deg, var(--ba), var(--bp)); color: #fff; display: flex; align-items: center; justify-content: center; font-weight: 800; font-size: 12px; }
.wl-mock-logo-img { width: 30px; height: 30px; border-radius: 8px; background-size: cover; background-position: center; box-shadow: 0 0 0 1px var(--border); }
.wl-mock-name { font-weight: 800; font-size: 15px; color: var(--text, #0f172a); }
.wl-mock-pill { font-size: 11.5px; font-weight: 700; color: var(--text-secondary, #475569); border: 1.5px solid var(--border, #e2e8f0); border-radius: 999px; padding: 4px 10px; }
.wl-mock-nav { display: flex; gap: 4px; padding: 0 10px; border-bottom: 1px solid #eef2f6; }
.wl-mock-navlink { display: flex; align-items: center; gap: 5px; padding: 9px 10px; font-size: 12px; font-weight: 700; color: var(--text-light, #94a3b8); border-bottom: 3px solid transparent; }
.wl-mock-navlink.active { color: var(--bp); border-bottom-color: var(--ba); }
.wl-mock-body { padding: 14px; background: var(--surface-hover, #f8fafc); }
.wl-mock-hero { border-radius: 12px; padding: 18px; background: linear-gradient(135deg, var(--bp), var(--ba)); color: #fff; }
.wl-mock-hero-title { font-size: 18px; font-weight: 900; }
.wl-mock-hero-sub { font-size: 12.5px; opacity: .92; margin-top: 3px; }
.wl-mock-cta { margin-top: 12px; background: var(--surface, #ffffff); color: var(--bp); border: none; border-radius: 9px; padding: 9px 16px; font-weight: 800; font-size: 13px; cursor: default; }
.wl-mock-cards { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; margin-top: 12px; }
.wl-mock-card { background: var(--surface, #ffffff); border: 1px solid var(--border, #e2e8f0); border-radius: 12px; padding: 12px; }
.wl-mock-card-img { height: 52px; border-radius: 8px; background: color-mix(in srgb, var(--bp) 12%, white); color: var(--bp); display: flex; align-items: center; justify-content: center; }
.wl-mock-card-tag { display: inline-block; font-size: 10.5px; font-weight: 800; color: var(--bp); background: color-mix(in srgb, var(--bp) 14%, white); padding: 3px 8px; border-radius: 999px; }
.wl-mock-card-name { font-size: 13px; font-weight: 800; color: var(--text, #0f172a); margin-top: 8px; }
.wl-mock-card-price { font-size: 12px; font-weight: 700; color: var(--bp); margin-top: 2px; }
.wl-mock-card-link { font-size: 12px; font-weight: 800; color: var(--bp); margin-top: 6px; }
.wl-preview-note { text-align: center; font-size: 12px; color: var(--text-muted); margin-top: 10px; }

@media (max-width: 900px) {
  .wl-grid { grid-template-columns: 1fr; }
  .wl-preview-wrap { position: static; }
}

/* ── Phone (≤600px) — mobile-only adjustments, desktop untouched ── */
@media (max-width: 600px) {
  /* iOS zoom guard: inputs must be ≥16px on phones (.wl-hex inherits) */
  .wl-input, .wl-textarea { font-size: 16px; }

  /* Regain width on narrow cards */
  .wl-card { padding: 14px; }
  .wl-preview-bottom { padding: 12px; }

  /* Colors: 2-up grid too cramped for swatch + hex at 344–375px */
  .wl-colors { grid-template-columns: 1fr; }

  /* Module rows: let the nowrap Add button drop to its own full-width line */
  .wl-mod2 { flex-wrap: wrap; }
  .wl-mod-add { width: 100%; justify-content: center; min-height: 44px; }

  /* Tap targets ≥44px; primary Save full-width and easy to reach */
  .wl-btn { height: 44px; }
  .wl-save .wl-btn-primary { width: 100%; justify-content: center; }
  .wl-icon-btn { width: 40px; height: 40px; }

  /* Preview frame: cap height relative to the phone viewport */
  .wl-frame-wrap.desktop .wl-frame, .wl-frame-wrap.mobile .wl-frame { height: 70vh; }
}

/* Simple-page editors */
.wl-page-modal { max-width: 560px; width: 100%; }
.wl-pm-hint { font-size: 13px; color: var(--text-muted); margin: 0 0 12px; line-height: 1.5; }
.wl-pm-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 0 12px; }
.wl-pm-grid .wl-field { margin-top: 10px; min-width: 0; }
.wl-pm-wide { grid-column: 1 / -1; }
@media (max-width: 600px) { .wl-pm-grid { grid-template-columns: 1fr; } }
.wl-pm-hero { margin-top: 16px; padding-top: 14px; border-top: 1px dashed var(--border); }
.wl-pm-hero-head { font-size: 12.5px; font-weight: 700; color: var(--text-muted); }
.wl-pm-hero-head em { font-weight: 500; font-style: normal; color: var(--text-light, #94a3b8); margin-left: 5px; }
.wl-pm-hero-img { display: flex; align-items: center; gap: 10px; margin-top: 12px; flex-wrap: wrap; }
.wl-pm-hero-thumb { width: 76px; height: 44px; border-radius: 8px; background-size: cover; background-position: center; box-shadow: 0 0 0 1px var(--border); flex-shrink: 0; }

/* White-label branding row */
.wl-wlb { display: flex; align-items: center; gap: 12px; margin-top: 14px; padding: 12px 14px; background: var(--bg); border: 1px solid var(--border); border-radius: 10px; }
.wl-wlb-txt { flex: 1; min-width: 0; }
.wl-wlb-name { font-size: 13.5px; font-weight: 800; color: var(--text); display: flex; align-items: center; gap: 8px; }
.wl-wlb-desc { font-size: 12px; color: var(--text-muted); margin-top: 3px; line-height: 1.5; }
.wl-switch.busy { opacity: .5; pointer-events: none; }
.wl-wlb .prem-lock { font-size: 10px; font-weight: 800; text-transform: uppercase; letter-spacing: .05em; color: var(--warning-ink, #92400e); background: var(--warning-bg, #fef3c7); border-radius: 999px; padding: 2px 8px; }

/* ── "Your website" card: clean single column ── */
.wl-site-head { display: flex; align-items: center; justify-content: space-between; gap: 10px; }
.wl-state { display: inline-flex; align-items: center; gap: 6px; font-size: 11px; font-weight: 800; text-transform: uppercase; letter-spacing: .05em; padding: 4px 11px; border-radius: 999px; background: var(--bg, #f1f5f9); color: var(--text-muted, #64748b); }
.wl-state.on { background: var(--positive-bg, #dcfce7); color: var(--positive-ink, #15803d); }
.wl-state-dot { width: 7px; height: 7px; border-radius: 50%; background: #94a3b8; }
.wl-state.on .wl-state-dot { background: #22c55e; }
.wl-addr { display: flex; align-items: center; gap: 9px; margin-top: 14px; padding: 11px 13px; background: var(--bg); border: 1px solid var(--border); border-radius: 11px; }
.wl-addr-ico { color: var(--primary-ink); flex-shrink: 0; }
.wl-addr-host { flex: 1; min-width: 0; font-weight: 800; font-size: 14px; color: var(--text); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.wl-publish { width: 100%; justify-content: center; margin-top: 12px; height: 44px; font-size: 14.5px; }
.wl-pub-hint { font-size: 12px; color: var(--text-muted); margin-top: 8px; text-align: center; line-height: 1.5; }
.wl-live-strip { display: flex; align-items: center; gap: 8px; margin-top: 12px; padding: 10px 13px; background: var(--positive-bg, #f0fdf4); border: 1px solid var(--positive-border, #bbf7d0); border-radius: 10px; font-size: 13px; font-weight: 600; color: var(--positive-ink, #166534); }
.wl-live-strip svg { flex-shrink: 0; }
.wl-live-strip span { flex: 1; min-width: 0; }
.wl-unpub { flex-shrink: 0; background: none; border: none; font-size: 12.5px; font-weight: 800; color: var(--positive-ink, #16a34a); text-decoration: underline; cursor: pointer; padding: 4px; }
.wl-hr { height: 1px; background: var(--bg, #f1f5f9); margin: 14px 0; }
.wl-row { display: flex; align-items: center; gap: 12px; }
.wl-row-txt { flex: 1; min-width: 0; }
.wl-row-name { display: flex; align-items: center; gap: 7px; font-size: 13.5px; font-weight: 800; color: var(--text); flex-wrap: wrap; }
.wl-row-name-sub { font-style: normal; font-weight: 600; color: var(--text-muted); font-size: 12px; }
.wl-row-name svg { color: var(--primary-ink); }
.wl-row-desc { font-size: 12px; color: var(--text-muted); margin-top: 2px; line-height: 1.45; }
.wl-row-link { text-decoration: none; border-radius: 10px; margin: -6px; padding: 6px; }
.wl-row-link:hover { background: var(--bg); }
.wl-row-arrow { color: var(--text-light, #94a3b8); flex-shrink: 0; }
.wl-sections-heading { display:flex; align-items:start; justify-content:space-between; flex-wrap:wrap; gap:12px; padding-bottom:22px; }
.wl-brand-presets { display:flex; flex-wrap:wrap; gap:8px; margin:16px 0 20px; }
.wl-brand-presets button { display:flex; align-items:center; gap:4px; min-height:44px; padding:9px 12px; border:1px solid var(--border); border-radius:7px; background:var(--surface); color:var(--text); font:inherit; font-size:13px; cursor:pointer; }
.wl-brand-presets button[aria-pressed=true] { border-color:var(--primary); box-shadow:0 0 0 1px var(--primary); }
.wl-brand-presets button:focus-visible { outline:2px solid var(--primary); outline-offset:3px; }
.wl-brand-presets button span { width:12px; height:20px; border-radius:3px; }.wl-brand-presets button span + span { margin-right:5px; }
.wl-sections-heading > span { font-size:12px; color:var(--primary-ink); background:var(--primary-soft); padding:6px 10px; border-radius:6px; }
.wl-sections { container-type:inline-size; }
.wl-section-groups { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:28px; }
@container(max-width:780px) { .wl-section-groups { grid-template-columns:minmax(0,1fr); } }
.wl-section-group header { padding:14px 16px; background:var(--bg); border-radius:8px; }
.wl-section-group h3 { font-size:14px; margin:0; color:var(--text); }.wl-section-group header p { margin:4px 0 0; font-size:12px; color:var(--text-muted); }
.wl-sections .wl-section-row { padding:20px 0; gap:16px; cursor:default; align-items:start; }
.wl-section-icon { flex-shrink:0; padding:9px; background:var(--primary-soft); color:var(--primary-ink); border-radius:8px; display:flex; }
.wl-section-row.is-hidden .wl-section-icon { background:var(--bg); color:var(--text-muted); }
.wl-section-edit { display:inline-flex; align-items:center; gap:6px; align-self:start; border:0; padding:5px 0; margin-top:3px; background:none; color:var(--primary-ink); font:inherit; font-size:12px; font-weight:650; cursor:pointer; text-decoration:none; }
.wl-section-edit:hover { text-decoration:underline; }.wl-section-edit:focus-visible { outline:2px solid var(--primary); outline-offset:2px; }
.wl-section-content-hint { font-size:12px; color:var(--text-muted); line-height:1.5; }
.wl-section-control { min-height:44px; cursor:pointer; flex-shrink:0; }.wl-sections .wl-section-state { font-size:12px; min-width:48px; }
.wl-sections .wl-section-actions { padding-top:20px; border-top:1px solid var(--border); }
@media(max-width:600px) { .wl-sections .wl-section-row { gap:10px; }.wl-section-icon { display:none; }.wl-sections .wl-section-state { display:block; min-width:0; font-size:11px; }.wl-section-control { flex-direction:column-reverse; gap:5px; }.wl-section-edit { min-height:40px; } }

/* Editor workspace: neutral controls, independent of the customer's palette. */
.website-page { padding: 0; max-width: none; --text:#172a38; --text-muted:#607589; --text-secondary:#496074; --surface:#fff; --border:#dfe6ed; --primary:#245cf4; --bg:#f4f7f9; }
.se-header { display:flex; align-items:center; justify-content:space-between; gap:16px; padding:18px 22px; background:#fff; border:1px solid #dfe6ed; border-radius:0; flex:none; }
.se-heading,.se-header-actions,.se-row { display:flex; align-items:center; gap:12px; }
.se-row { justify-content:space-between; }
.se-heading h1 { font-size:21px; line-height:1.3; margin:0; color:#172a38; }
.se-heading p { font-size:12px; margin:3px 0 0; color:#607589; }
.se-icon { width:42px; height:42px; border-radius:13px; display:grid; place-items:center; flex:none; background:#e9f3fa; color:#087f8c; }
.se-icon.rose { background:#fff0f3; color:#ba305b; }.se-icon.violet { background:#f1edff; color:#6646cf; }
.se-save-status { font-size:12px; color:#607589; }
.se-workspace { display:grid; grid-template-columns:390px minmax(0,1fr); flex:1; min-height:0; border-radius:0; overflow:hidden; }
.se-panel { display:flex; flex-direction:column; min-height:0; border-right:1px solid #435164; background:#1b2839; }
.se-tabs { display:flex; padding:12px 10px; gap:3px; border-bottom:1px solid #435164; flex:none; }
.se-tabs button { flex:1; min-width:0; display:flex; flex-direction:column; align-items:center; gap:6px; padding:10px 3px; color:#c8d3e0; border:1px solid transparent; background:transparent; border-radius:9px; cursor:pointer; font-size:11px; font-weight:600; }
.se-tabs button.active { color:#fff; background:#344459; border-color:#687c94; }.se-tabs button:hover { background:#304155; }
.se-panel-scroll { overflow:auto; overscroll-behavior:contain; padding:16px; scrollbar-color:#65758a #1b2839; }
.se-panel .wl-card { margin:0 0 16px; padding:20px; border-radius:15px; border:1px solid #dbe3eb; background:#fff; color:#172a38; }
.se-panel h2 { font-size:16px; font-weight:700; margin:0; color:#172a38; }.se-panel h3 { font-size:13px; font-weight:650; margin:0; color:#172a38; }
.se-panel p { color:#607589; font-size:12px; line-height:1.6; margin:7px 0 14px; }
.se-card-heading { display:flex; align-items:center; gap:12px; padding:0 0 18px; margin-bottom:0; border-bottom:1px solid #e7edf3; }.se-card-heading p { margin:3px 0 0; }
.se-card-part { padding-top:20px; }.se-card-part + .se-card-part { margin-top:22px; border-top:1px solid #e7edf3; }
.se-status { display:inline-flex; gap:5px; align-items:center; padding:5px 8px; border-radius:7px; font-size:10px; background:#f1f4f7; color:#607589; }.se-status.live { background:#e9f7ef; color:#216446; }.se-status i,.se-preview-label i { height:6px; width:6px; border-radius:50%; background:currentColor; }
.se-address { display:flex; gap:8px; align-items:center; background:#f4f7fa; border:1px solid #e7edf3; padding:10px; border-radius:8px; color:#386377; font-size:12px; margin:14px 0 10px; }.se-address span { flex:1; overflow-wrap:anywhere; min-width:0; }
.website-page .wl-btn-blue { background:#eaf1ff; color:#1648ba; border:1px solid #b9d2ff; min-height:40px; margin-top:10px; box-sizing:border-box; }
.website-page .wl-btn-blue:hover { background:#dce9ff; border-color:currentColor; }
.se-wide { width:100%; justify-content:center; }.se-theme-grid { display:grid; grid-template-columns:1fr 1fr; gap:10px; }
.se-theme { text-align:left; border:1px solid #dce5ed; border-radius:12px; padding:9px; background:#fff; cursor:pointer; color:#172a38; display:flex; flex-direction:column; gap:8px; }
.se-theme.selected { border-color:#087f8c; box-shadow:0 0 0 1px #087f8c; background:#f2fafb; }.se-theme:hover { border-color:#087f8c; }
.se-theme-preview { position:relative; display:flex; flex-direction:column; gap:11px; width:100%; height:144px; padding:11px; border-radius:7px; overflow:hidden; border:1px solid #0000000a; }
.mini-nav { display:flex; align-items:center; justify-content:space-between; height:10px; font-size:8px; opacity:.7; }.mini-nav i { height:3px; width:24px; background:currentColor; }
.mini-hero { display:flex; gap:8px; flex:1; align-items:center; }.mini-copy { flex:1; }.mini-copy b { font-size:14px; line-height:1.05; letter-spacing:-.4px; display:block; }.mini-copy>i { display:block; height:2px; width:80%; margin:8px 0; background:currentColor; opacity:.3; }.mini-button { display:block; width:28px; height:8px; border-radius:3px; background:var(--theme-primary); }
.mini-art { width:45%; height:74px; display:grid; place-items:center; position:relative; background:var(--theme-primary); border-radius:22px 6px 22px 6px; overflow:hidden; }.mini-art i { position:absolute; width:70%; height:70%; border:1px solid var(--theme-on); border-radius:50%; opacity:.6; }.mini-art i+i { height:1px; width:100%; border-radius:0; }
.mini-cards { display:flex; gap:5px; }.mini-cards i { height:12px; background:currentColor; opacity:.1; flex:1; border-radius:3px; }
.se-theme-preview.spotlight .mini-hero { background:var(--theme-primary); color:var(--theme-on); margin:0 -11px; padding:9px 10px; }.se-theme-preview.spotlight .mini-button { background:var(--theme-on); }.se-theme-preview.spotlight .mini-art { border-radius:50%; background:transparent; }
.se-theme-preview.studio .mini-hero { flex-direction:column; gap:7px; }.se-theme-preview.studio .mini-copy { text-align:center; }.se-theme-preview.studio .mini-copy b { font-family:Georgia,serif; font-size:17px; }.se-theme-preview.studio .mini-copy br { display:none; }.se-theme-preview.studio .mini-copy>i { display:none; }.se-theme-preview.studio .mini-button { margin:7px auto 0; }.se-theme-preview.studio .mini-art { width:100%; height:28px; border-radius:0; }.se-theme-preview.studio .mini-cards { display:none; }
.se-theme-preview.compact .mini-hero { align-items:flex-start; }.se-theme-preview.compact .mini-art { height:35px; width:35px; border-radius:8px; }.se-theme-preview.compact .mini-cards { flex-direction:column; }.se-theme-preview.compact .mini-cards i { flex:none; height:9px; }
.se-theme-name { display:flex; justify-content:space-between; gap:4px; font-size:12px; font-weight:700; }.se-theme small { display:block; font-size:10.5px; line-height:1.5; color:#607589; }
.se-palettes { display:grid; grid-template-columns:repeat(3,1fr); gap:8px; margin-bottom:20px; }
.se-palettes button { padding:4px; border:1px solid #dae4ee; border-radius:10px; background:#fff; cursor:pointer; }.se-palettes button[aria-pressed=true] { border-color:#087f8c; box-shadow:0 0 0 1px #087f8c; }.se-palettes button>span { padding:12px 8px; display:flex; justify-content:space-between; align-items:center; border-radius:7px; }.se-palettes b { font-size:21px; }.se-palettes i { width:18px; height:18px; background:var(--swatch); border-radius:50%; }.se-palettes small { display:block; font-size:10px; color:#345268; padding:6px 0; }
.se-colour-field { display:flex; align-items:center; gap:8px; justify-content:space-between; margin:15px 0; }.se-colour-field label { font-size:12px; font-weight:650; }.se-colour-field small { display:block; font-size:10px; font-weight:400; color:#607589; margin-top:4px; }.se-colour-input { display:flex; gap:6px; padding:6px; border:1px solid #d6e1ec; border-radius:9px; width:120px; flex:none; align-items:center; }.se-colour-input input[type=color] { border:0; padding:0; background:none; width:28px; height:28px; cursor:pointer; }.se-colour-input input:not([type=color]) { width:70px; border:0; padding:0; color:#172a38; background:#fff; font-size:11px; font-family:monospace; }
.se-colour-note { display:flex; gap:7px; align-items:center; padding:11px; background:#eff6f8; border-radius:9px; color:#456779; font-size:11px; line-height:1.5; }.se-colour-note svg { flex:none; color:#087f8c; }.se-error { color:#bc2637!important; }
.se-image-fields { display:grid; grid-template-columns:1fr 1.4fr; gap:14px; }.se-image-fields h3 { margin-bottom:10px; }.se-image-upload { width:100%; height:130px; border:1px dashed #b7cbdf; border-radius:12px; display:flex; flex-direction:column; align-items:center; justify-content:center; gap:12px; background:#f5f8fb; color:#4c667c; overflow:hidden; position:relative; cursor:pointer; }.se-image-upload img { position:absolute; width:100%; height:100%; object-fit:cover; }.se-image-upload.logo img { object-fit:contain; padding:9px; }.se-image-upload span { z-index:1; font-size:10px; border-radius:5px; padding:5px; background:#fff; color:#345268; }.se-image-upload img+span { margin-top:auto; margin-bottom:7px; }.se-text-btn { border:0; background:transparent; color:#2856be; font-size:11px; margin-top:8px; padding:3px; cursor:pointer; }
.se-count { background:#f1f5f9; border-radius:6px; padding:4px 7px; color:#607589; font-size:11px; }
.se-sections { display:flex; flex-direction:column; gap:12px; }.se-section { border:1px solid #dfe6ed; border-radius:12px; padding:12px; }.se-section.hidden { background:#f8fafc; }.se-section-main { display:flex; gap:9px; align-items:center; }.se-grip { color:#94a4b4; cursor:grab; }.se-section-icon { display:grid; place-items:center; background:#f0f3f7; color:#677d92; border-radius:10px; width:36px; height:36px; flex:none; }.se-section small { font-size:10px; color:#607589; line-height:1.5; display:block; margin-top:4px; }.se-section-actions { margin-top:13px; padding-top:11px; border-top:1px solid #e9eef3; display:flex; align-items:center; gap:5px; }.se-section-actions>span { flex:1; }.se-section-actions .wl-btn { padding:7px 8px; font-size:10px; gap:5px; }.se-section-actions .wl-icon-btn { width:24px; height:28px; }
.se-branding-row { border-top:1px solid #e7edf3; margin-top:18px; padding-top:18px; }.se-branding-row p { margin:4px 0 0; }.se-switch { border:0; border-radius:20px; width:40px; height:24px; padding:3px; background:#bdc9d7; cursor:pointer; }.se-switch i { display:block; width:18px; height:18px; border-radius:50%; background:#fff; }.se-switch[aria-checked=true] { background:#087f8c; }.se-switch[aria-checked=true] i { transform:translateX(16px); }
.se-preview { display:flex; flex-direction:column; min-width:0; min-height:0; background:#111b2a; }
.se-preview-toolbar { display:flex; align-items:center; gap:10px; padding:15px 18px; border-bottom:1px solid #354355; color:#dce6f3; min-height:77px; }
.se-preview-label { display:flex; align-items:center; gap:8px; margin-right:auto; font-size:12px; font-weight:600; }.se-preview-label i { background:#60d8dd; }
.se-device-switch { display:flex; gap:3px; border:1px solid #4c5e75; border-radius:10px; padding:3px; background:#1e2b3d; }.se-device-switch button,.se-refresh { display:flex; align-items:center; justify-content:center; gap:7px; padding:9px 10px; border:1px solid transparent; border-radius:7px; background:transparent; color:#cbd6e4; font-size:11px; cursor:pointer; }.se-device-switch button.active { background:#35475c; color:#fff; border-color:#6a7e98; }.se-refresh { border-color:#4c5e75; }
.se-preview-stage { flex:1; min-height:0; overflow:hidden; display:flex; align-items:flex-start; justify-content:center; padding:20px; background-image:radial-gradient(#59677a55 .65px, transparent .65px); background-size:18px 18px; }
.se-frame-wrap { flex:none; position:relative; background:#fff; border-radius:13px; overflow:hidden; box-shadow:0 16px 50px #0004; }.se-frame-wrap.mobile { border-radius:24px; box-shadow:0 0 0 5px #465469,0 16px 50px #0004; }.se-frame-wrap iframe { position:absolute; left:0; top:0; transform-origin:top left; border:0; background:#fff; }
.se-preview-footer { padding:11px; text-align:center; color:#b2c2d5; font-size:10px; border-top:1px solid #354355; }.se-preview-footer span { padding:0 6px; }
.se-loading { padding:70px 20px; display:flex; gap:12px; justify-content:center; color:#607589; }
.website-page .wl-btn-primary { background:#245cf4; border-color:#245cf4; color:#fff; }.website-page .wl-btn-soft { background:#fff; border:1px solid #dce5ed; color:#345268; }.website-page button:disabled { opacity:.5; cursor:default; }.website-page :focus-visible { outline:3px solid #63b4f9; outline-offset:2px; }
@media(min-width:1700px) { .se-workspace { grid-template-columns:450px minmax(0,1fr); }.se-panel-scroll { padding:22px; }.se-theme-preview { height:170px; }.se-theme small { font-size:12px; } }
@media(max-width:1100px) { .se-workspace { grid-template-columns:340px minmax(0,1fr); }.se-panel-scroll { padding:12px; }.se-panel .wl-card { padding:16px; }.se-save-status { display:none; }.se-preview-label { font-size:0; }.se-device-switch button span { display:none; }.se-colour-field small { max-width:110px; }.se-header { padding:15px; } }
@media(max-width:760px) { .se-header { flex-wrap:wrap; }.se-header-actions { width:100%; justify-content:flex-end; }.se-workspace { display:flex; flex-direction:column; flex:none; height:auto; overflow:visible; }.se-panel { max-height:none; border-right:0; flex:none; }.se-panel-scroll { max-height:65dvh; overflow:auto; }.se-tabs { position:sticky; top:0; z-index:3; background:#1b2839; }.se-tabs button { flex-direction:row; justify-content:center; }.se-preview { min-height:650px; height:80dvh; }.se-preview-stage { min-height:500px; }.se-preview-label { font-size:12px; }.se-theme-preview { height:165px; }.se-header .wl-btn { min-height:40px; } }
@media(max-width:760px) { .se-tabs button { flex-direction:column; font-size:10px; padding:8px 2px; }.se-tabs svg { flex-shrink:0; }.se-header-actions { gap:8px; }.se-header-actions .wl-btn { padding:9px 10px; font-size:11px; white-space:nowrap; } }
@media(prefers-reduced-motion:reduce) { .website-page * { animation:none!important; transition:none!important; scroll-behavior:auto!important; } }
</style>

<style scoped>
.se-nav-toggle { display: none; }
.se-address > svg, .se-address .wl-icon-btn { flex-shrink: 0; }
.se-address .wl-icon-btn { width: 30px; height: 32px; min-width: 30px; display: grid; place-items: center; background: #fff; border: 1px solid #dce5ed; border-radius: 7px; color: #345268; }
.se-header { padding-inline-start: 28px; }
@media(max-width:900px) { .se-nav-toggle { display: grid; place-items: center; } }

/* The setup route inherits the onboarding palette. The customer's colour
   swatches, theme thumbnails and iframe keep their own independent colours. */
#app .website-page.se-guided {
  --surface:inherit; --text:inherit; --text-muted:inherit; --text-secondary:inherit;
  --bg:inherit; --border:inherit;
  --setup-canvas:color-mix(in srgb,var(--bg) 68%,var(--primary-soft));
  --setup-shadow:0 12px 36px #243d6417,0 2px 5px #243d640a;
  background:var(--setup-canvas); color:var(--text);
  display:flex; flex-direction:column; width:100%; max-width:none; min-width:0;
  height:100dvh; margin:0; padding:0;
}
html.adm-dark #app .website-page.se-guided {
  --setup-canvas:var(--bg);
  --setup-shadow:0 12px 36px #0003;
}
.se-setup-header {
  display:flex; align-items:center; justify-content:space-between; gap:18px; flex:none;
  background:var(--surface); color:var(--text); padding:14px 24px; border-bottom:1px solid var(--border);
}
.se-setup-header h1 { margin:0; font-size:20px; line-height:1.4; padding-inline-start:18px; border-inline-start:1px solid var(--border); }
.se-setup-header > [role=status] { margin-inline-start:auto; font-size:12px; color:var(--text-secondary); }
.se-back {
  display:inline-flex; gap:8px; align-items:center; border:0; background:none; padding:0;
  color:var(--primary-ink); min-height:44px; cursor:pointer; font:inherit; font-size:14px; font-weight:600;
}
.se-back:hover { text-decoration:underline; }
.se-back:dir(rtl) svg { transform:rotate(180deg); }
.se-setup-header .wl-btn-primary { min-height:44px; border-radius:24px; padding-inline:20px; background:#245de5; border-color:transparent; }
.se-setup-header .wl-btn-primary:hover:not(:disabled) { background:#184ccb; }
.se-setup-actions { display:flex; gap:8px; margin-top:12px; flex-wrap:wrap; }
.se-setup-actions .wl-btn { flex:1 0 auto; justify-content:center; margin:0; font-size:12px; padding:0 10px; }
.se-guided .se-panel { min-width:0; border-color:var(--border); background:var(--bg); }
.se-guided .se-panel-scroll { scrollbar-color:var(--border-strong) transparent; scroll-padding-block:12px; }
.se-guided .se-tabs,.se-guided .se-preview-toolbar {
  background:var(--surface); color:var(--text); border-color:var(--border); padding-block:10px;
}
.se-guided .se-tabs button,.se-guided .se-device-switch button { color:var(--text-secondary); }
.se-guided .se-tabs button:hover,.se-guided .se-device-switch button:hover { background:var(--surface-hover); }
.se-guided .se-tabs button.active,.se-guided .se-device-switch button.active,.se-guided .wl-btn-blue {
  background:var(--primary-soft); color:var(--primary-ink); border-color:var(--primary-border);
}
.se-guided .se-panel .wl-card,.se-guided .se-theme,.se-guided .se-palettes button,
.se-guided .se-image-upload span,.se-guided .se-address .wl-icon-btn,.se-guided .wl-btn-soft,
.se-guided .se-device-switch,.se-guided .se-refresh {
  color:var(--text); background:var(--surface); border-color:var(--border);
}
.se-guided .se-panel .wl-card { overflow-wrap:anywhere; box-shadow:0 1px 3px #243d6405; }
.se-guided .se-panel :is(h2,h3),.se-guided .se-colour-input input:not([type=color]) { color:var(--text); background:transparent; }
.se-guided .se-panel p,.se-guided .se-panel small,.se-guided .se-loading { color:var(--text-secondary); }
.se-guided .se-panel .wl-warn { color:var(--warning-ink); }
.se-guided .se-panel .se-error { color:var(--danger-ink)!important; }
.se-guided :is(.se-card-heading,.se-card-part,.se-branding-row,.se-section,.se-section-actions,.se-colour-input) { border-color:var(--border); }
.se-guided :is(.se-address,.se-count,.se-status,.se-section-icon,.se-colour-note,.se-section.hidden,.se-image-upload) {
  color:var(--text-secondary); background:var(--bg-subtle); border-color:var(--border);
}
.se-guided .se-status.live { color:var(--positive-ink); background:var(--positive-bg); }
.se-guided .se-icon { color:var(--primary-ink); background:var(--primary-soft); }
.se-guided .se-icon.violet { color:var(--purple-ink); background:var(--purple-bg); }
.se-guided .se-icon.rose { color:var(--danger-ink); background:var(--danger-bg); }
.se-guided :is(.se-colour-note svg,.se-text-btn,.se-theme-name svg) { color:var(--primary-ink); }
.se-guided .se-switch[aria-checked=true] { background:#245de5; }
.se-guided .se-switch { flex:none; }
.se-guided .se-theme-grid { grid-template-columns:repeat(2,minmax(0,1fr)); }
.se-guided .se-theme { min-width:0; }
.se-guided .se-theme-name { width:100%; align-items:center; }
.se-guided .se-theme.selected,.se-guided .se-palettes button[aria-pressed=true] {
  border-color:var(--primary-ink); box-shadow:0 0 0 1px var(--primary-ink); background:var(--primary-soft);
}
.se-guided :is(.se-theme,.se-image-upload,.se-palettes button,.wl-icon-btn,.wl-btn-soft,.wl-btn-blue,.se-refresh):hover:not(:disabled) {
  border-color:var(--primary-ink); color:var(--primary-ink);
}
.se-guided .se-preview { background:var(--setup-canvas); }
.se-guided .se-preview-label { margin:0; margin-inline-end:auto; }
.se-guided .se-preview-label i { background:var(--positive-ink); }
.se-guided .se-preview-stage { background-image:radial-gradient(var(--border) .8px, transparent .8px); }
.se-guided .se-frame-wrap { box-shadow:var(--setup-shadow); }
.se-guided .se-frame-wrap.mobile { box-shadow:0 0 0 5px var(--surface),0 0 0 6px var(--border),var(--setup-shadow); }
.se-guided .se-preview-footer { color:var(--text-secondary); border-color:var(--border); font-size:11px; }
.se-guided .se-section-actions { flex-wrap:wrap; }
.se-guided .se-section-actions .wl-icon-btn { width:32px; height:36px; }
.se-guided .se-section-actions .wl-btn { height:36px; }
.se-guided :is(button,a,input,textarea):focus-visible { outline:2px solid var(--primary-ink); outline-offset:2px; }
@media(max-width:760px) {
  #app .website-page.se-guided { height:auto; min-height:100dvh; }
  .se-setup-header { position:sticky; top:0; z-index:5; gap:8px; padding:10px 14px; }
  .se-setup-header h1,.se-setup-header > [role=status] { position:absolute; width:1px; height:1px; padding:0; overflow:hidden; clip-path:inset(50%); }
  .se-setup-header .wl-btn,.se-back { font-size:13px; gap:6px; }
  .se-setup-header .wl-btn { padding-inline:12px; }
  .se-back { margin-inline-end:auto; }
  .se-guided .se-tabs { top:65px; }
  .se-guided .se-panel-scroll { overscroll-behavior-y:auto; }
  .se-guided .se-panel-scroll :is(button,a,input,textarea) { scroll-margin-block:6px; }
  .se-guided .se-preview-toolbar { min-height:64px; padding-inline:12px; gap:6px; }
  .se-guided .se-setup-actions .wl-btn { min-height:44px; height:auto; padding-block:8px; }
}
@media(max-width:390px) {
  .se-back-detail { display:none; }
  .se-guided .se-tabs { padding-inline:5px; }
  .se-guided .se-tabs button { overflow-wrap:anywhere; }
  .se-guided .se-panel .se-theme { padding:6px; }
  .se-guided .se-palettes { grid-template-columns:repeat(3,minmax(0,1fr)); gap:5px; }
  .se-guided .se-image-fields { grid-template-columns:minmax(0,1fr) minmax(0,1.3fr); gap:8px; }
}
@media(max-width:360px) {
  .se-setup-header { padding-inline:10px; }
  .se-setup-header .wl-btn,.se-back { font-size:12px; }
  .se-guided .se-panel-scroll { padding:8px; }
  .se-guided .se-panel .wl-card { padding:12px; }
}
</style>
