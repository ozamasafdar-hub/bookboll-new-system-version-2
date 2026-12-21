// ── Admin dashboard theme (dark mode) ─────────────────────────────────────────
// Uses the explicit light/dark palettes in dashboardTheme.css, scoped by the
// `adm-shell` class App.vue toggles while the dashboard is active.
//
// Default follows the user's local clock (light 07:00–18:59, dark 19:00–06:59,
// shared rule: timeDefaultTheme in customerSession.js). Only an EXPLICIT toggle
// is persisted — the computed default is never written, so an untouched theme
// keeps adapting day to day while a stored choice always wins.
import { computed, ref } from 'vue'
import { timeDefaultTheme } from './customerSession.js'

const KEY = 'bb_admin_theme'

function readStored() {
  try { return localStorage.getItem(KEY) } catch { return null }
}

const dashboardTheme = ref(readStored() || timeDefaultTheme())

// Signup runs on the dashboard origin. Keep its appearance independent
// of a staff account's preference and continue the choice across registration.
const setupKey = 'bb_setup_theme'
// The first resolved route can be a direct dashboard load in a former setup tab.
const inSetup = ref(null)
export const setupTheme = ref('light')
export const adminTheme = computed(() => inSetup.value ? setupTheme.value : dashboardTheme.value)

export function setSetupMode(active) {
  if (inSetup.value === active) return
  inSetup.value = active
  setupTheme.value = 'light'
  try {
    if (!active) sessionStorage.removeItem(setupKey)
    else if (sessionStorage.getItem(setupKey) === 'dark') setupTheme.value = 'dark'
  } catch { /* Private browsing may disable session storage. */ }
  document.documentElement.classList.toggle('provider-setup',active)
  applyAdminTheme()
}

export function toggleSetupTheme() {
  setupTheme.value = setupTheme.value === 'dark' ? 'light' : 'dark'
  try { sessionStorage.setItem(setupKey,setupTheme.value) } catch { /* Optional */ }
  applyAdminTheme()
}

export function applyAdminTheme() {
  if (typeof document !== 'undefined') {
    document.documentElement.classList.toggle('adm-dark', adminTheme.value === 'dark')
  }
}

export function toggleAdminTheme() {
  dashboardTheme.value = dashboardTheme.value === 'dark' ? 'light' : 'dark'
  try { localStorage.setItem(KEY, dashboardTheme.value) } catch { /* ignore */ }
  applyAdminTheme()
}

applyAdminTheme()   // apply at load (no flash); inert until <html> also has .adm-shell
