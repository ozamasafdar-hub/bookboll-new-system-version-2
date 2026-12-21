/**
 * permissions.js — single source of truth for roles, capabilities & descriptions.
 *
 * ROLES are tiers the admin picks from a dropdown; each bakes in a sensible set of
 * capabilities. CAPABILITIES are individual actions (verbs) that map to dashboard
 * sections; they're shown in My Team's "Advanced — custom permissions" to fine-tune
 * a person beyond their role. Per-user overrides live on
 * admin_users.custom_permissions = { grant: [cap…], revoke: [cap…] }.
 *
 *   PLATFORM (Bookboll)              PROVIDER (a business, top → bottom)
 *   ──────────────────────────      ───────────────────────────────────────────
 *   super_admin    – everything     provider_admin       – Owner: full control
 *   country_admin  – assigned countries  facility_admin   – Manager: everything else
 *   platform_staff – ops/support    provider_supervisor  – Supervisor: ops + catalog
 *                                   staff                – Staff: ops + payments
 *                                   provider_viewer      – Viewer: read-only
 *
 * Each capability has a `side` (platform | provider | both) so the editor only
 * offers caps relevant to the role being edited.
 */

// ── Capability keys (verbs; one per section, view/manage split where useful) ───
export const CAP = {
  VIEW_ANALYTICS: 'view_analytics',
  VIEW_PAYMENTS: 'view_payments',
  VIEW_CUSTOMERS: 'view_customers',
  VIEW_EVENTS: 'view_events',
  REFUND_CREDIT: 'refund_credit',
  REFUND_STRIPE: 'refund_stripe',
  VIEW_CUSTOMER_WALLETS: 'view_customer_wallets',
  MANAGE_CREDIT_HOLDS: 'manage_credit_holds',
  EXPORT_ANALYTICS: 'export_analytics',
  EXPORT_EVENTS: 'export_events',
  VIEW_CALENDAR:        'view_calendar',
  VIEW_BOOKINGS:        'view_bookings',
  MANAGE_BOOKINGS:      'manage_bookings',
  VIEW_SUBSCRIPTIONS:   'view_subscriptions',
  MANAGE_SUBSCRIPTIONS: 'manage_subscriptions',
  MANAGE_CUSTOMERS:     'manage_customers',
  ACCEPT_PAYMENTS:      'accept_payments',
  MANAGE_LISTINGS:      'manage_listings',      // Venues & Programs
  VIEW_REWARDS: 'view_rewards',
  VIEW_POINTS: 'view_points',
  CONFIGURE_REWARDS: 'configure_rewards',
  ADJUST_POINTS: 'adjust_points',
  PAUSE_REWARDS: 'pause_rewards',
  MANAGE_TAXES: 'manage_taxes',
  EXPORT_REWARDS: 'export_rewards',
  MANAGE_PROMOCODES:    'manage_promocodes',    // Promotions
  MANAGE_WEBSITE:       'manage_website',       // My Website (site + tracking)
  MANAGE_WEBSITE_BLOG:  'manage_website_blog',  // My Website → Blog posts
  VIEW_WALLET:          'view_wallet',          // My Wallets — see earnings/balances
  MANAGE_PAYOUTS:       'manage_payouts',       // My Wallets — edit payout details
  WITHDRAW_FUNDS:       'withdraw_funds',       // My Wallets — withdraw
  MANAGE_TEAM:          'manage_team',          // Team
  MODERATE_EVENTS:      'moderate_events',      // Event Moderation
  // ── Platform administration (Bookboll) — granular ──
  MANAGE_GEOGRAPHY:           'manage_geography',           // Countries & cities (enable/disable)
  MANAGE_LOYALTY:             'manage_loyalty',             // Loyalty points per country
  MANAGE_PLATFORM_WEBSITE:    'manage_platform_website',    // Edit the Bookboll marketplace site
  MANAGE_PLATFORM_BLOG:       'manage_platform_blog',       // Marketplace blog posts
  MANAGE_PROMOCODES_PLATFORM: 'manage_promocodes_platform', // Platform-fee promocodes
  MANAGE_PLATFORM_CATALOG:    'manage_platform_catalog',    // Venues & program listings on the platform
  APPROVE_LISTINGS:           'approve_listings',           // Marketplace listings
  APPROVE_WITHDRAWALS:        'approve_withdrawals',        // Approvals: withdrawal requests (wallet verification)
  APPROVE_PAYOUTS:            'approve_payouts',            // Approvals: manual payout-method KYC setup
  DRAFT_POLICIES:              'draft_platform_policies',
  PLATFORM_ADMIN:             'platform_admin',             // Audit Logs (+ super-admin umbrella)
  // Per-page export buttons (granted individually under "Export data").
  EXPORT_BOOKINGS:      'export_bookings',
  EXPORT_PAYMENTS:      'export_payments',
  EXPORT_CUSTOMERS:     'export_customers',
  EXPORT_SUBSCRIPTIONS: 'export_subscriptions',
  EXPORT_CATALOG:       'export_catalog',
}

const ALL = Object.values(CAP)
const ALL_EXPORTS = [CAP.EXPORT_BOOKINGS, CAP.EXPORT_PAYMENTS, CAP.EXPORT_CUSTOMERS, CAP.EXPORT_SUBSCRIPTIONS, CAP.EXPORT_CATALOG]

// Platform-administration set (Bookboll) + shared operations set.
const PLATFORM_ADMIN_CAPS = [
  CAP.MANAGE_GEOGRAPHY, CAP.MANAGE_LOYALTY, CAP.MANAGE_PLATFORM_WEBSITE, CAP.MANAGE_PLATFORM_BLOG,
  CAP.MANAGE_PROMOCODES_PLATFORM, CAP.MANAGE_PROMOCODES, CAP.MANAGE_PLATFORM_CATALOG,
  CAP.APPROVE_LISTINGS, CAP.APPROVE_WITHDRAWALS, CAP.APPROVE_PAYOUTS,
]
const OPS_CAPS = [
  CAP.VIEW_CALENDAR, CAP.VIEW_BOOKINGS, CAP.MANAGE_BOOKINGS, CAP.VIEW_SUBSCRIPTIONS, CAP.MANAGE_SUBSCRIPTIONS,
  CAP.MANAGE_CUSTOMERS, CAP.ACCEPT_PAYMENTS,
]

// ── Provider role tiers (each builds on the one below) ────────────────────────
const VIEWER_CAPS = [CAP.VIEW_REWARDS, CAP.VIEW_POINTS, CAP.VIEW_CALENDAR, CAP.VIEW_BOOKINGS, CAP.VIEW_SUBSCRIPTIONS, CAP.VIEW_CUSTOMERS, CAP.VIEW_PAYMENTS]
const STAFF_CAPS = [
  ...VIEWER_CAPS, CAP.MANAGE_BOOKINGS, CAP.MANAGE_SUBSCRIPTIONS, CAP.MANAGE_CUSTOMERS, CAP.ACCEPT_PAYMENTS,
]
// Supervisor adds catalog and promotions. Exports / website / wallet
// are NOT base — owner/manager grant them per-person (matrix "special permission").
const SUPERVISOR_CAPS = [
  ...STAFF_CAPS, CAP.MANAGE_LISTINGS, CAP.MANAGE_PROMOCODES,
]
// Manager handles operations and lower-role team members; wallet and exports are opt-in.
const MANAGER_CAPS = [
  ...SUPERVISOR_CAPS, CAP.CONFIGURE_REWARDS,
  CAP.MANAGE_WEBSITE, CAP.MANAGE_WEBSITE_BLOG, CAP.MANAGE_TEAM, CAP.VIEW_ANALYTICS,
]
const OWNER_CAPS = [CAP.MANAGE_TAXES, CAP.EXPORT_REWARDS, CAP.PAUSE_REWARDS, CAP.ADJUST_POINTS, ...MANAGER_CAPS, ...ALL_EXPORTS, CAP.VIEW_WALLET, CAP.WITHDRAW_FUNDS, CAP.MANAGE_PAYOUTS, CAP.VIEW_EVENTS, CAP.MODERATE_EVENTS, CAP.EXPORT_ANALYTICS, CAP.EXPORT_EVENTS]

// Country Admin = super-equivalent BUT scoped to their countries, so they do NOT hold
// the GLOBAL Bookboll-HQ content caps (one marketplace site/blog/catalog for everyone)
// nor the provider-own-website caps (they have no personal white-label). Everything
// else (geography, loyalty, approvals, payouts, promocodes, team, ops, audit, exports)
// they get — enforced per-jurisdiction in the pages.
const COUNTRY_ADMIN_EXCLUDE = [
  CAP.MANAGE_PLATFORM_WEBSITE, CAP.MANAGE_PLATFORM_BLOG, CAP.MANAGE_PLATFORM_CATALOG,
  CAP.MANAGE_WEBSITE, CAP.MANAGE_WEBSITE_BLOG,
]
const COUNTRY_ADMIN_CAPS = ALL.filter(c => !COUNTRY_ADMIN_EXCLUDE.includes(c))

const ROLE_CAPS = {
  // ── Platform (Bookboll) ──
  super_admin:    ALL,
  // Spatie seed role used by admin@bookboll.com — same as super_admin in the shell.
  admin:          ALL.filter(c => ![CAP.DRAFT_POLICIES,CAP.MANAGE_TAXES,CAP.MANAGE_PLATFORM_WEBSITE,CAP.MANAGE_PLATFORM_BLOG,CAP.MANAGE_PLATFORM_CATALOG].includes(c)),
  country_admin:  ALL.filter(c => ![CAP.DRAFT_POLICIES,CAP.MANAGE_TAXES,CAP.REFUND_STRIPE,CAP.MANAGE_PLATFORM_WEBSITE,CAP.MANAGE_PLATFORM_BLOG,CAP.MANAGE_PLATFORM_CATALOG].includes(c)),
  // Full platform powers (per the matrix), scoped to assigned venues/countries.
  // Owner-business website/blog/team/payouts and audit logs are NOT included;
  // event moderation + exports are granted per-person.
  platform_staff: [...OPS_CAPS,CAP.VIEW_PAYMENTS,CAP.VIEW_CUSTOMERS,CAP.VIEW_EVENTS,CAP.MODERATE_EVENTS,CAP.REFUND_CREDIT],
  platform_viewer: [CAP.VIEW_CALENDAR,CAP.VIEW_BOOKINGS,CAP.VIEW_SUBSCRIPTIONS,CAP.VIEW_CUSTOMERS,CAP.VIEW_PAYMENTS,CAP.VIEW_EVENTS],
  data_room: [CAP.VIEW_ANALYTICS],

  // ── Provider (business) ──
  provider_admin:      OWNER_CAPS,
  facility_admin:      MANAGER_CAPS,
  provider_supervisor: SUPERVISOR_CAPS,
  staff:               STAFF_CAPS,
  provider_viewer:     VIEWER_CAPS,

  // ── Legacy (pre-migration) — kept so existing rows keep working ──
  senior_employee: [CAP.VIEW_CUSTOMERS, CAP.VIEW_PAYMENTS, CAP.VIEW_CALENDAR, CAP.VIEW_BOOKINGS, CAP.MANAGE_BOOKINGS, CAP.MANAGE_CUSTOMERS, CAP.ACCEPT_PAYMENTS],
  junior_employee: [CAP.VIEW_CALENDAR, CAP.VIEW_BOOKINGS, CAP.MANAGE_BOOKINGS],
  guard:           [CAP.VIEW_CALENDAR, CAP.VIEW_BOOKINGS],
}

// Ordered role lists for the role dropdown.
export const PLATFORM_ROLES = ['super_admin', 'admin', 'platform_staff', 'platform_viewer', 'data_room']
export const PROVIDER_ROLES = ['provider_admin', 'facility_admin', 'provider_supervisor', 'staff', 'provider_viewer']

/**
 * Does `role` (with optional per-user `overrides`) have capability `cap`?
 * super_admin always passes (overrides can't lock the owner out).
 */
export function can(cap, role, overrides = null) { return effectiveCaps(role, overrides).includes(cap) }

/** The role's BASE capability list (no per-user overrides). */
export function roleBaseCaps(role) {
  if (role === 'super_admin') return [...ALL]
  const base = ROLE_CAPS[role]
  return Array.isArray(base) ? [...base] : []
}

/** The effective capability list for a role + overrides (handy for the UI). */
export function effectiveCaps(role, overrides = null) {
  if (role === 'super_admin') return [...ALL]
  const base = ROLE_CAPS[role]
  if (!Array.isArray(base)) return []
  const revoke = new Set(overrides?.revoke || [])
  const set = new Set(base.filter(c => !revoke.has(c)))
  for (const g of (overrides?.grant || [])) if (!revoke.has(g)) set.add(g)
  if (ROLE_CAPS[role]) {
    const ceiling=roleCeiling(role)
    for (const c of set) if (!ceiling.includes(c)) set.delete(c)
    let changed=true
    while(changed) { changed=false; for(const [c,deps] of Object.entries(PLATFORM_DEPS)) if(set.has(c) && deps.some(d=>!set.has(d))) {set.delete(c);changed=true} }
  }
  return ALL.filter(c => set.has(c))
}

export function roleCeiling(role) {
  if ([...PROVIDER_ROLES,'senior_employee','junior_employee','guard'].includes(role)) {
    if (['provider_viewer','guard'].includes(role)) return [...VIEWER_CAPS,CAP.VIEW_ANALYTICS,CAP.VIEW_EVENTS]
    if (role==='provider_admin') return [...OWNER_CAPS]
    if (role==='facility_admin') return OWNER_CAPS.filter(c=>c!==CAP.MANAGE_PAYOUTS)
    return [...ROLE_CAPS[role],CAP.MANAGE_TAXES,...(role==='provider_supervisor'?[CAP.CONFIGURE_REWARDS]:[]),...ALL_EXPORTS,CAP.MANAGE_PROMOCODES,CAP.VIEW_CUSTOMERS,CAP.VIEW_PAYMENTS,CAP.VIEW_WALLET,CAP.VIEW_ANALYTICS,CAP.VIEW_EVENTS,CAP.EXPORT_ANALYTICS,CAP.EXPORT_EVENTS]
  }
  if(role==='data_room') return [CAP.VIEW_ANALYTICS]
  if(role==='platform_viewer') return [...ROLE_CAPS[role],CAP.VIEW_ANALYTICS,CAP.VIEW_WALLET,CAP.VIEW_CUSTOMER_WALLETS]
  if(role==='platform_staff') return ALL.filter(c=>![CAP.DRAFT_POLICIES,CAP.MANAGE_TAXES,CAP.REFUND_STRIPE,CAP.MANAGE_TEAM,CAP.MANAGE_PAYOUTS,CAP.WITHDRAW_FUNDS,CAP.APPROVE_PAYOUTS,CAP.APPROVE_WITHDRAWALS,CAP.MANAGE_GEOGRAPHY,CAP.MANAGE_LOYALTY,CAP.MANAGE_PLATFORM_WEBSITE,CAP.MANAGE_PLATFORM_BLOG,CAP.MANAGE_PLATFORM_CATALOG,CAP.PLATFORM_ADMIN].includes(c))
  if (role === 'admin') return [...ROLE_CAPS.admin, CAP.DRAFT_POLICIES]
  return ['admin','country_admin'].includes(role) ? ROLE_CAPS[role] : ALL
}
export const PLATFORM_DEPS = {
  view_points:['view_rewards'], adjust_points:['view_points'], export_rewards:['view_points'], configure_rewards:['view_rewards'], pause_rewards:['view_rewards'],
  manage_payouts:[CAP.VIEW_WALLET],withdraw_funds:[CAP.VIEW_WALLET],export_catalog:[CAP.MANAGE_LISTINGS],
  manage_bookings:['view_bookings'],manage_subscriptions:['view_subscriptions'],manage_customers:['view_customers'],accept_payments:['view_payments'],refund_credit:['view_payments'],refund_stripe:['view_customer_wallets'],manage_credit_holds:['view_customer_wallets'],moderate_events:['view_events'],export_bookings:['view_bookings'],export_payments:['view_payments'],export_customers:['view_customers'],export_subscriptions:['view_subscriptions'],export_analytics:['view_analytics'],export_events:['view_events'],
}
// ── Page access ───────────────────────────────────────────────────────────────
// Each gated route maps to the capability(ies) of its section. An array = "any of".
// `null` = any signed-in role. Unlisted pages are allowed.
export const PAGE_CAP = {
  '/':              null,
  '/dashboard':     CAP.VIEW_ANALYTICS,
  '/calendar':      CAP.VIEW_CALENDAR,
  '/bookings':      [CAP.VIEW_BOOKINGS, CAP.MANAGE_BOOKINGS],
  '/checkin':       [CAP.VIEW_SUBSCRIPTIONS, CAP.MANAGE_SUBSCRIPTIONS],
  '/customers':     [CAP.VIEW_CUSTOMERS,CAP.MANAGE_CUSTOMERS],
  '/subscribers':   [CAP.VIEW_SUBSCRIPTIONS, CAP.MANAGE_SUBSCRIPTIONS],
  '/subscriptions': [CAP.VIEW_SUBSCRIPTIONS, CAP.MANAGE_SUBSCRIPTIONS],
  '/membership-calendar': [CAP.VIEW_SUBSCRIPTIONS, CAP.MANAGE_SUBSCRIPTIONS],
  '/listings':      [CAP.MANAGE_LISTINGS, CAP.MANAGE_PLATFORM_CATALOG],
  '/memberships':   [CAP.MANAGE_LISTINGS, CAP.MANAGE_PLATFORM_CATALOG],
  '/classes':       [CAP.MANAGE_LISTINGS, CAP.MANAGE_PLATFORM_CATALOG],
  '/special-days':  CAP.MANAGE_LISTINGS,
  '/payments':      [CAP.VIEW_PAYMENTS,CAP.ACCEPT_PAYMENTS],
  '/promocodes':    [CAP.MANAGE_PROMOCODES, CAP.MANAGE_PROMOCODES_PLATFORM],
  '/provider-rewards': CAP.VIEW_REWARDS,
  '/brand':         [CAP.MANAGE_WEBSITE, CAP.MANAGE_PLATFORM_WEBSITE],
  '/banners':       CAP.MANAGE_WEBSITE,
  '/website-embed': CAP.MANAGE_WEBSITE,
  '/website-domain': [CAP.MANAGE_WEBSITE, CAP.MANAGE_PLATFORM_WEBSITE],
  '/tracking':      CAP.MANAGE_WEBSITE,
  '/notifications': null, // Personal alerts. Server gates each shared control.
  '/email-sender':  CAP.MANAGE_WEBSITE,   // own SMTP sending identity (manager+)
  '/whatsapp':      [CAP.MANAGE_WEBSITE, CAP.MANAGE_PLATFORM_WEBSITE],
  '/website-blog':  CAP.MANAGE_WEBSITE_BLOG,
  '/payment-setup': [CAP.VIEW_WALLET, CAP.MANAGE_PAYOUTS],
  '/wallet':        [CAP.VIEW_WALLET, CAP.MANAGE_PAYOUTS, CAP.WITHDRAW_FUNDS],
  '/team':          CAP.MANAGE_TEAM,
  '/moderation':    [CAP.VIEW_EVENTS,CAP.MODERATE_EVENTS],
  '/approvals':     [CAP.APPROVE_LISTINGS, CAP.APPROVE_WITHDRAWALS],
  '/countries':     CAP.MANAGE_GEOGRAPHY,
  '/loyalty':       CAP.MANAGE_LOYALTY,
  '/blog-posts':    CAP.MANAGE_PLATFORM_BLOG,
  '/audit-logs':    CAP.PLATFORM_ADMIN,
  '/venue-requests':CAP.APPROVE_LISTINGS,
  '/settings':      null,
  '/commercial-terms': [CAP.VIEW_PAYMENTS, CAP.VIEW_WALLET],
  '/service-rules': null, // Everyone can read. The server decides who may change global rules.
}

/** Can `role` (+ overrides) open the page at `path`? */
export function canAccessPage(path, role, overrides = null) {
  if (path === '/moderation' && !PLATFORM_ROLES.includes(role) && role !== 'country_admin') return false
  if (path === '/setup') return role === 'provider_admin' && can(CAP.MANAGE_LISTINGS,role,overrides) && can(CAP.MANAGE_WEBSITE,role,overrides)
  if (path === '/platform-policies') return role === 'super_admin' || (role === 'admin' && can(CAP.DRAFT_POLICIES, role, overrides))
  if (path === '/commercial-terms' && ![...PROVIDER_ROLES, 'senior_employee', 'junior_employee', 'guard'].includes(role)) return false
  if (path === '/provider-rewards' && !PROVIDER_ROLES.includes(role)) return false
  if (role==='data_room') return path==='/dashboard'
  // Home renders only the current user's navigation and authorised summaries.
  if (path === '/admin') return !!ROLE_CAPS[role]
  if (['/tracking','/email-sender','/whatsapp','/roles'].includes(path) && (PLATFORM_ROLES.includes(role) || role === 'country_admin')) return role==='super_admin'
  if (path === '/customer-wallets') return PLATFORM_ROLES.includes(role) && can(CAP.VIEW_CUSTOMER_WALLETS, role, overrides)
  if (path === '/bookboll-fees') return PLATFORM_ROLES.includes(role) && can(CAP.ACCEPT_PAYMENTS, role, overrides)
  if (path === '/team/platform' || path === '/team/businesses') return PLATFORM_ROLES.includes(role) && can(CAP.MANAGE_TEAM, role, overrides)
  if (path === '/payout-requests' || path === '/bookboll-balance' || path?.startsWith('/bookboll-balance/')) return ['super_admin','admin'].includes(role) && can(CAP.VIEW_WALLET,role,overrides)
  let cap = PAGE_CAP[path]
  // Sub-routes (e.g. /wallet/subscription) inherit their base section's cap so they can't
  // slip past the gate just because the exact path isn't mapped.
  if (cap === undefined && path && path.indexOf('/', 1) > 0) cap = PAGE_CAP['/' + path.split('/')[1]]
  if (cap === undefined) return !['platform_staff','platform_viewer'].includes(role) || path.startsWith('/nav/')
  if (cap === null) return true
  if (Array.isArray(cap)) return cap.some(c => can(c, role, overrides))
  return can(cap, role, overrides)
}

// ── Human-facing capability metadata (My Team "Advanced" permission editor) ───
// label = verb phrase; group = editor section; side = which role sides see it.
export const CAP_INFO = {
  [CAP.VIEW_ANALYTICS]: {label:'View analytics',group:'Reports',side: 'both'},
  [CAP.VIEW_PAYMENTS]: {label:'View payments',group:'Operations',side: 'both'},
  [CAP.VIEW_CUSTOMERS]: {label:'View customers',group:'Operations',side: 'both'},
  [CAP.VIEW_EVENTS]: {label:'View events',group:'Operations',side: 'both'},
  [CAP.REFUND_CREDIT]: {label:'Refund to Bookboll credit',group:'Refunds & wallets',side: 'platform'},
  [CAP.REFUND_STRIPE]: {label:'Refund credit through Stripe (Customer wallets only)',group:'Refunds & wallets',side:'platform'},
  [CAP.VIEW_CUSTOMER_WALLETS]: {label:'View customer wallets',group:'Refunds & wallets',side:'platform'},
  [CAP.MANAGE_CREDIT_HOLDS]: {label:'Place or release credit holds',group:'Refunds & wallets',side:'platform'},
  [CAP.EXPORT_ANALYTICS]: {label:'Export analytics',group:'Export data',side: 'both'},
  [CAP.EXPORT_EVENTS]: {label:'Export events',group:'Export data',side: 'both'},
  [CAP.VIEW_CALENDAR]:        { label: 'View calendar',        group: 'Operations', side: 'both' },
  [CAP.VIEW_BOOKINGS]:        { label: 'View bookings',        group: 'Operations', side: 'both' },
  [CAP.MANAGE_BOOKINGS]:      { label: 'Manage bookings',      group: 'Operations', side: 'both' },
  [CAP.VIEW_SUBSCRIPTIONS]:   { label: 'View membership subscribers',   group: 'Operations', side: 'both' },
  [CAP.MANAGE_SUBSCRIPTIONS]: { label: 'Manage members & attendance', group: 'Operations', side: 'both' },
  [CAP.MANAGE_CUSTOMERS]:     { label: 'Manage customers',     group: 'Operations', side: 'both' },
  [CAP.ACCEPT_PAYMENTS]:      { label: 'Accept payments',      group: 'Operations', side: 'both' },
  [CAP.MANAGE_LISTINGS]:      { label: 'Manage venues & programs', group: 'Catalog',   side: 'both' },
  [CAP.VIEW_REWARDS]: { label: 'View loyalty programme', group: 'Loyalty rewards', side: 'provider' },
  [CAP.VIEW_POINTS]: { label: 'View customer points', group: 'Loyalty rewards', side: 'provider' },
  [CAP.MANAGE_TAXES]: { label: 'Manage tax groups (whole business)', group: 'Business settings', side: 'provider' },
  [CAP.CONFIGURE_REWARDS]: { label: 'Configure rewards', group: 'Loyalty rewards', side: 'provider' },
  [CAP.ADJUST_POINTS]: { label: 'Adjust points', group: 'Loyalty rewards', side: 'provider' },
  [CAP.PAUSE_REWARDS]: { label: 'Pause rewards', group: 'Loyalty rewards', side: 'provider' },
  [CAP.EXPORT_REWARDS]: { label: 'Export rewards', group: 'Loyalty rewards', side: 'provider' },
  [CAP.MANAGE_PROMOCODES]:    { label: 'Manage provider promocodes', group: 'Marketing', side: 'both' },
  [CAP.MANAGE_WEBSITE]:       { label: 'Manage website',       group: 'My Website', side: 'provider' },
  [CAP.MANAGE_WEBSITE_BLOG]:  { label: 'Manage blog posts',    group: 'My Website', side: 'provider' },
  [CAP.VIEW_WALLET]:          { label: 'View wallets & payment setup', group: 'Payment setup', side: 'both' },
  [CAP.MANAGE_PAYOUTS]:       { label: 'Manage payouts & payment setup', group: 'Payment setup', side: 'both' },
  // Keep existing overrides intact; the retired wallet has no control to offer.
  [CAP.WITHDRAW_FUNDS]:       { label: 'Legacy wallet withdrawals', group: 'Payment setup', side: 'provider', retired: true },
  [CAP.MANAGE_TEAM]:          { label: 'Invite & manage team', group: 'Administration', side: 'both' },
  [CAP.MODERATE_EVENTS]:      { label: 'Moderate events',      group: 'Administration', side: 'both' },
  // Platform administration (Bookboll) — only offered for platform-side roles.
  [CAP.MANAGE_GEOGRAPHY]:           { label: 'Manage countries & cities',  group: 'Platform admin', side: 'platform' },
  [CAP.MANAGE_LOYALTY]:             { label: 'Manage loyalty points',      group: 'Platform admin', side: 'platform' },
  [CAP.MANAGE_PLATFORM_WEBSITE]:    { label: 'Edit platform website',      group: 'Platform admin', side: 'platform' },
  [CAP.MANAGE_PLATFORM_BLOG]:       { label: 'Manage platform blog posts', group: 'Platform admin', side: 'platform' },
  [CAP.MANAGE_PROMOCODES_PLATFORM]: { label: 'Manage platform-fee promocodes', group: 'Platform admin', side: 'platform' },
  [CAP.MANAGE_PLATFORM_CATALOG]:    { label: 'Manage platform listings',   group: 'Platform admin', side: 'platform' },
  [CAP.APPROVE_LISTINGS]:           { label: 'Approve marketplace listings',   group: 'Platform admin', side: 'platform' },
  [CAP.APPROVE_WITHDRAWALS]:        { label: 'Approve withdrawal requests', group: 'Platform admin', side: 'platform' },
  [CAP.APPROVE_PAYOUTS]:            { label: 'Approve payout-method setup', group: 'Platform admin', side: 'platform' },
  [CAP.DRAFT_POLICIES]: { label:'Draft platform policies', group:'Platform admin', side:'platform' },
  [CAP.PLATFORM_ADMIN]:             { label: 'View audit logs',            group: 'Platform admin', side: 'platform' },
  [CAP.EXPORT_BOOKINGS]:      { label: 'Export bookings',          group: 'Export data', side: 'both' },
  [CAP.EXPORT_PAYMENTS]:      { label: 'Export payments',          group: 'Export data', side: 'both' },
  [CAP.EXPORT_CUSTOMERS]:     { label: 'Export customers',         group: 'Export data', side: 'both' },
  [CAP.EXPORT_SUBSCRIPTIONS]: { label: 'Export members',     group: 'Export data', side: 'both' },
  [CAP.EXPORT_CATALOG]:       { label: 'Export venues & programs', group: 'Export data', side: 'both' },
}

/** Capabilities offered when editing `role` — filtered by the role's side. */
export function editableCapsForRole(role) {
  const side = ROLE_INFO[role]?.side || 'provider'
  return ALL.filter(c => {
    const s = CAP_INFO[c]?.side || 'both'
    return (s === 'both' || s === side) && roleCeiling(role).includes(c)
  })
}

// ── Capability dependencies ───────────────────────────────────────────────────
// A cap REQUIRES the caps listed (you can't manage bookings without viewing them,
// can't edit payouts/withdraw without seeing the wallet, can't export what you
// can't access). The editor cascades on these so a contradictory tick is impossible.
export const CAP_DEPS = PLATFORM_DEPS
// reverse index: cap → caps that depend on it
const CAP_DEPENDENTS = {}
for (const [c, reqs] of Object.entries(CAP_DEPS)) for (const r of reqs) (CAP_DEPENDENTS[r] ||= []).push(c)

/** Transitive prerequisites of `cap` (caps that must also be ON). */
export function prereqsOf(cap, acc = new Set()) {
  for (const p of (CAP_DEPS[cap] || [])) if (!acc.has(p)) { acc.add(p); prereqsOf(p, acc) }
  return acc
}
/** Transitive dependents of `cap` (caps that must turn OFF if `cap` is OFF). */
export function dependentsOf(cap, acc = new Set()) {
  for (const d of (CAP_DEPENDENTS[cap] || [])) if (!acc.has(d)) { acc.add(d); dependentsOf(d, acc) }
  return acc
}

// ── Human-facing role metadata (role dropdown + throughout the UI) ────────────
export const ROLE_INFO = {
  platform_viewer: {label:'Viewer',side:'platform',tagline:'Read-only records in assigned scope',color:'#64748b',bg:'#f8fafc',can:['View assigned bookings, members, customers, payments and events'],cannot:['Make changes, collect payments, refund or export']},
  data_room: {label:'Data Room',side:'platform',tagline:'Analytics only',color:'#7c3aed',bg:'#f5f3ff',can:['View aggregate analytics in assigned scope'],cannot:['View customer records, export or make changes']},
  admin: {
    label: 'Platform Admin', side: 'platform',
    tagline: 'Administration within assigned scope',
    color: '#3949ab', bg: '#eef2ff',
    can: ['Manage platform staff and issue online refunds'],
    cannot: ['Create or manage Admins or Superadmins; change global security settings'],
  },
  super_admin: {
    label: 'Super Admin', side: 'platform',
    tagline: 'Full platform control',
    color: '#dc2626', bg: '#fef2f2',
    can:    ['Everything across every country, provider and setting'],
    cannot: [],
  },
  country_admin: {
    label: 'Country Admin', side: 'platform',
    tagline: 'Runs their assigned countries',
    color: '#d97706', bg: '#fffbeb',
    can:    ['All platform tools for the providers & venues in their assigned countries'],
    cannot: ['Manage countries they are not assigned to'],
  },
  platform_staff: {
    label: 'Platform Staff', side: 'platform',
    tagline: 'Bookboll operations in assigned locations',
    color: '#0d9488', bg: '#f0fdfa',
    can:    ['Manage bookings, members, customers, collections and event moderation', 'Refund eligible payments to Bookboll credit'],
    cannot: ['Stripe refunds, payouts or team administration', 'Customer wallets and exports require special permission'],
  },
  provider_admin: {
    label: 'Owner', side: 'provider',
    tagline: 'Full control of the business',
    color: '#2563eb', bg: '#eff6ff',
    can:    ['Everything — bookings, venues & programs, payments, promotions, website', 'Connect the business’s Stripe account & manage its team'],
    cannot: ['See or touch other businesses'],
  },
  facility_admin: {
    label: 'Manager', side: 'provider',
    tagline: 'Runs the business day-to-day',
    color: '#0891b2', bg: '#ecfeff',
    can:    ['Everything for assigned venues — bookings, customers, payments, venues & programs, promotions', 'Manage lower-role team members'],
    cannot: ['Change bank details or ownership; grant access beyond their own', 'Wallet visibility and exports require permission'],
  },
  provider_supervisor: {
    label: 'Supervisor', side: 'provider',
    tagline: 'Senior operations + catalog',
    color: '#7c3aed', bg: '#f5f3ff',
    can:    ['Manage bookings, members, customers & accept payments', 'Manage venues & programs and promotions'],
    cannot: ['Payment setup, team, website or event moderation'],
  },
  staff: {
    label: 'Staff', side: 'provider',
    tagline: 'Front-desk operations',
    color: '#0284c7', bg: '#f0f9ff',
    can:    ['Manage bookings, members & attendance', 'Accept payments & manage customers'],
    cannot: ['Venues & programs, promotions, payment setup, team or website'],
  },
  provider_viewer: {
    label: 'Viewer', side: 'provider',
    tagline: 'Read-only',
    color: '#64748b', bg: '#f8fafc',
    can:    ['View assigned calendar, bookings, members, customers and payments'],
    cannot: ['Make any changes'],
  },
  // Legacy display (pre-migration users)
  senior_employee: { label: 'Senior Employee (legacy)', side: 'provider', tagline: 'Operations + payments', color: '#059669', bg: '#ecfdf5', can: ['Bookings, customers & payments'], cannot: ['Catalog, website, payouts or team'] },
  junior_employee: { label: 'Junior Employee (legacy)', side: 'provider', tagline: 'Bookings only', color: '#7c3aed', bg: '#f5f3ff', can: ['Calendar & bookings'], cannot: ['Payments, customers, catalog or export'] },
  guard:           { label: 'Guard (legacy)', side: 'provider', tagline: 'View-only', color: '#64748b', bg: '#f8fafc', can: ['View calendar & bookings'], cannot: ['Create, edit or accept anything'] },
}

export function roleLabel(role) {
  return ROLE_INFO[role]?.label || role
}
