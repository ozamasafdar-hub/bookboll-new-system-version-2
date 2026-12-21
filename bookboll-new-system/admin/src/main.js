import { createApp } from 'vue'
import { createRouter, createWebHistory } from 'vue-router'
import { createHead } from '@unhead/vue'
import './style.css'
import App from './App.vue'
import { dialogFocus } from './lib/dialogFocus.js'
import { installUnsavedGuards } from './lib/unsavedGuard.js'
import { initAuth, authUser, authLoading } from './lib/auth.js'
import { i18n } from './lib/i18n.js'
import { initAutoTranslate } from './lib/autoTranslate.js'

// Load the requested workspace, rather than every editor/calendar on first visit.
const Login = () => import('./pages/Login.vue')
const AuthCallback = () => import('./pages/AuthCallback.vue')
const Home = () => import('./pages/Home.vue')
const Dashboard = () => import('./pages/Dashboard.vue')
const Bookings = () => import('./pages/Bookings.vue')
const Calendar = () => import('./pages/Calendar.vue')
const Listings = () => import('./pages/Listings.vue')
const Customers = () => import('./pages/Customers.vue')
const Payments = () => import('./pages/Payments.vue')
const Promocodes = () => import('./pages/Promocodes.vue')
const SpecialDays = () => import('./pages/SpecialDays.vue')
const Team = () => import('./pages/Team.vue')
const Countries = () => import('./pages/Countries.vue')
const Approvals = () => import('./pages/Approvals.vue')
const AuditLogs = () => import('./pages/AuditLogs.vue')
const Settings = () => import('./pages/Settings.vue')
const PaymentSetup = () => import('./pages/BusinessWallet.vue')
const BookbollBalance = () => import('./pages/BookbollBalance.vue')
const CustomerWallets = () => import('./pages/CustomerWallets.vue')
const Subscriptions = () => import('./pages/ProviderMembers.vue')
const MembershipCalendar = () => import('./pages/MembershipCalendar.vue')
const Moderation = () => import('./pages/Moderation.vue')
const Brand = () => import('./pages/Brand.vue')
const Banners = () => import('./pages/Banners.vue')
const BlogAdmin = () => import('./pages/Blog.vue')
const Tracking = () => import('./pages/Tracking.vue')
const Notifications = () => import('./pages/Notifications.vue')
const EmailSender = () => import('./pages/EmailSender.vue')
const WhatsAppPage = () => import('./pages/WhatsApp.vue')
const WebsiteBlog = () => import('./pages/WebsiteBlog.vue')
const WebsiteEmbed = () => import('./pages/WebsiteEmbed.vue')
const WebsiteDomain = () => import('./pages/WebsiteDomain.vue')
const GroupNav = () => import('./pages/GroupNav.vue')

const admin = (path, component) => ({ path, component, meta: { area: 'admin' } })

const router = createRouter({
  history: createWebHistory(import.meta.env.BASE_URL),
  scrollBehavior(to, from, savedPosition) {
    if (to.path === '/payments') {
      if (from.path === to.path) return false
      if (savedPosition) return savedPosition
    }
    return { top: 0 }
  },
  routes: [
    { path: '/login', component: Login, meta: { area: 'auth' } },
    { path: '/auth/callback', component: AuthCallback, meta: { area: 'auth', allowAuthed: true } },
    { path: '/signup', redirect: '/get-started' },
    { path: '/get-started', component: () => import('./pages/ProviderSignup.vue'), meta: { area:'auth', allowAuthed:true } },
    admin('/setup', () => import('./pages/ProviderSetup.vue')),

    admin('/admin', Home),
    admin('/nav/:group', GroupNav),
    admin('/dashboard', Dashboard),
    admin('/bookings', Bookings),
    { path: '/checkin', redirect: '/subscriptions' },
    admin('/calendar', Calendar),
    admin('/listings', Listings),
    { path: '/memberships', redirect: to => ({ path: '/listings', query: { ...to.query, type: 'membership' }, hash: to.hash }) },
    admin('/membership-calendar', MembershipCalendar),
    admin('/customers', Customers),
    { ...admin('/payments', Payments), beforeEnter: to => {
      if (to.query.view !== 'offline-memberships') return
      const {view, ...query} = to.query
      return {path:'/payments', query:{source:'subscription',collection:'direct',...query}, replace:true}
    } },
    { path:'/bookboll-fees', redirect:to=>({path:'/payments',query:to.query,hash:to.hash}) },
    admin('/promocodes', Promocodes),
    admin('/provider-rewards', () => import('./pages/ProviderRewards.vue')),
    admin('/special-days', SpecialDays),
    admin('/team', Team),
    admin('/team/businesses', Team),
    admin('/team/platform', Team),
    admin('/countries', Countries),
    admin('/approvals', Approvals),
    admin('/moderation', Moderation),
    admin('/brand', Brand),
    admin('/banners', Banners),
    admin('/blog-posts', BlogAdmin),
    admin('/website-blog', WebsiteBlog),
    admin('/website-embed', WebsiteEmbed),
    admin('/website-domain', WebsiteDomain),
    admin('/tracking', Tracking),
    admin('/notifications', Notifications),
    admin('/service-rules', () => import('./pages/ServiceRules.vue')),
    admin('/commercial-terms', () => import('./pages/CommercialTerms.vue')),
    admin('/platform-policies', () => import('./pages/PlatformPolicies.vue')),
    admin('/email-sender', EmailSender),
    admin('/whatsapp', WhatsAppPage),
    admin('/audit-logs', AuditLogs),
    { ...admin('/settings', Settings), beforeEnter: to => {
      const links = [to.query.tab, to.query.section, to.hash.slice(1)]
      if (links.includes('notifications')) return '/notifications?tab=mine'
      if (links.includes('policies')) return '/service-rules'
      return true
    } },
    { path: '/settings/notifications', redirect: '/notifications?tab=mine' },
    admin('/payment-setup', PaymentSetup),
    { path:'/payout-requests', redirect: { path:'/payment-setup', query:{payouts:'1'} } },
    admin('/bookboll-balance', BookbollBalance),
    admin('/customer-wallets', CustomerWallets),
    { path: '/wallet', redirect: '/payment-setup' },
    { path: '/wallet/:purpose', redirect: '/payment-setup' },
    admin('/subscriptions', Subscriptions),

    { path: '/', redirect: '/admin' },
    { path: '/classes', redirect: '/memberships' },
    { path: '/classes-subscriptions', redirect: '/memberships' },
    { path: '/wallet/subscription', redirect: '/memberships' },
    { path: '/subscribers', redirect: '/subscriptions' },
    { path: '/venue-requests', redirect: '/approvals' },
    { path: '/loyalty', redirect: '/countries' },
    { path: '/locations', redirect: '/listings' },
    { path: '/addons', redirect: '/listings' },
    { path: '/resources', redirect: '/listings' },
    { path: '/providers', redirect: '/team/businesses' },
    { path: '/admin-users', redirect: '/team/platform' },
    { path: '/my-team', redirect: '/team' },
    { path: '/payment-accounts', redirect: '/listings' },
  ],
})

import { legacyPoolLink } from './lib/creditPool.js'
router.beforeEach(async (to) => {
  const poolLink = legacyPoolLink(to)
  if (poolLink) return poolLink
  // Fetch route code while the server verifies the session. Rendering and data
  // access still wait for the normal authentication/permission guards.
  const component = to.matched.at(-1)?.components?.default
  if (typeof component === 'function') component().catch(() => {})
  if (authLoading.value) await initAuth()
  if (to.path === '/subscriptions' && to.query.view === 'plans') return { path: '/memberships', replace: true }
  const area = to.meta?.area || 'admin'
  if (area === 'admin' && !authUser.value) return to.path === '/setup' ? '/login?setup=1' : '/login'
  if (area === 'auth' && authUser.value && !to.meta?.allowAuthed) return '/admin'
})

installUnsavedGuards(router)

createApp(App).directive('dialog', dialogFocus).use(router).use(i18n).use(createHead()).mount('#app')
initAutoTranslate()

import './adminWorkspace.css'
