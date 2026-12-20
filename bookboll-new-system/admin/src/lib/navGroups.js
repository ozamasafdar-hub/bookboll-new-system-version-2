import {
  ArrowLeftRight, Banknote, Bell, BookOpen, Building2, CalendarDays, CalendarClock,
  CalendarRange, ChartColumn, CirclePercent, ClipboardCheck, Code2, FileClock, Flag,
  Gift, Globe2, GraduationCap, House, Images, Landmark, Link2, MailCheck, MapPin,
  Megaphone, MessageCircle, Newspaper, PanelsTopLeft, ScrollText, Settings,
  ShieldCheck, SlidersHorizontal, Ticket, UserRound, Users, UsersRound, Wallet,
} from 'lucide-vue-next'
import { canAccessPage, PLATFORM_ROLES, CAP, can } from './permissions.js'

// Shared by the sidebar, mobile drawer, breadcrumbs, Home and membership tabs.
// The order here also determines keyboard navigation order.
export const NAV_GROUPS = [
  { key: 'home', label: 'Home', icon: House, to: '/admin' },
  { key: 'analytics', label: 'Analytics', icon: ChartColumn, to: '/dashboard' },

  { section: 'Operations', key: 'calendar', label: 'Venue calendar', icon: CalendarDays, to: '/calendar' },
  { section: 'Operations', key: 'bookings', label: 'Bookings', icon: BookOpen, to: '/bookings' },
  { section: 'Operations', key: 'memberships', label: 'Members & classes', icon: GraduationCap, items: [
    { path: '/subscriptions', label: 'Member register', icon: UsersRound, desc: 'Memberships, payments and attendance' },
    { path: '/membership-calendar', label: 'Class calendar', icon: CalendarRange, desc: 'Class schedules and attendance registers' },
  ] },
  { section: 'Operations', key: 'customers', label: 'Customers', icon: Users, to: '/customers' },
  { section: 'Operations', key: 'events', label: 'Venue events', platformLabel: 'Event moderation', icon: Flag, to: '/moderation' },

  { section: 'Business tools', key: 'listings', label: 'Listings & hours', icon: Building2, items: [
    { path: '/listings', query: { type: 'venue' }, label: 'Venue listings', icon: Building2, desc: 'Spaces, opening hours and prices' },
    { path: '/listings', query: { type: 'membership' }, label: 'Membership listings', icon: GraduationCap, desc: 'Plans, passes and classes' },
    { path: '/special-days', label: 'Schedule exceptions', icon: CalendarClock, desc: 'Holiday hours and closures' },
  ] },
  { section: 'Business tools', key: 'money', label: 'Payments & wallets', icon: Wallet, items: [
    { path: '/payments', label: 'Payment records', icon: ArrowLeftRight, desc: 'Customer payments and refunds' },
    { path: '/payment-setup', label: 'Wallet & payouts', icon: Landmark, providerOnly: true, desc: 'Earnings, bank details and transfers' },
    { path: '/payout-requests', label: 'Provider payouts', icon: Landmark, desc: 'Provider wallets, payout requests and transfers' },
    { path: '/bookboll-balance', label: 'Bookboll balance', icon: Banknote, desc: 'Company earnings and transfers' },
    { path: '/customer-wallets', label: 'Customer wallets', icon: Wallet, desc: 'Credit balances, refunds and protected funds' },
  ] },
  { section: 'Business tools', key: 'website', label: 'Website', platformLabel: 'Marketplace site', icon: Globe2, items: [
    { path: '/brand', label: 'Site editor', icon: PanelsTopLeft, desc: 'Branding, pages and publishing' },
    { path: '/banners', label: 'Homepage banners', icon: Images, desc: 'Slides, links and promotions' },
    { path: '/blog-posts', label: 'Blog posts', icon: Newspaper, desc: 'Marketplace and Bookboll for Business articles' },
    { path: '/website-blog', label: 'Blog posts', icon: Newspaper, providerOnly: true, desc: 'Articles for your website' },
    { path: '/website-domain', label: 'Custom domain', icon: Link2, desc: 'Your website address' },
    { path: '/website-embed', label: 'Booking widgets', icon: Code2, providerOnly: true, desc: 'Embed bookings on another website' },
    { path: '/tracking', label: 'Tracking integrations', icon: ChartColumn, desc: 'Analytics and advertising pixels' },
  ] },
  { section: 'Business tools', key: 'marketing', label: 'Marketing', icon: Megaphone, items: [
    { path: '/promocodes', label: 'Promo codes', icon: Ticket, desc: 'Discounts and campaigns' },
    { path: '/provider-rewards', label: 'Loyalty rewards', icon: Gift, desc: 'Points and discounts' },
    { path: '/whatsapp', label: 'WhatsApp', icon: MessageCircle, desc: 'Business messaging' },
    { path: '/email-sender', label: 'Email sender', icon: MailCheck, providerOnly: true, desc: 'Send from your own email address' },
  ] },

  { section: 'Administration', key: 'team', label: 'Team access', icon: UsersRound, to: '/team', providerOnly: true },
  { section: 'Administration', key: 'accounts', label: 'Businesses & staff', icon: UsersRound, items: [
    { path: '/team/businesses', label: 'Provider businesses', icon: Building2, desc: 'Businesses, owners and team access' },
    { path: '/team/platform', label: 'Platform staff', icon: ShieldCheck, desc: 'Bookboll staff and permissions' },
  ] },
  { section: 'Administration', key: 'admin', label: 'Platform tools', icon: ShieldCheck, items: [
    { path: '/approvals', label: 'Approvals', icon: ClipboardCheck, desc: 'Submissions, changes and review history' },
    { path: '/countries', label: 'Countries & cities', icon: MapPin, desc: 'Where Bookboll operates' },
    { path: '/audit-logs', label: 'Audit log', icon: FileClock, desc: 'Changes and account activity' },
  ] },
  { section: 'Administration', key: 'settings', label: 'Settings', icon: Settings, items: [
    { path: '/settings', label: 'Business & account', platformLabel: 'Account security', icon: UserRound, desc: 'Account details and security' },
    { path: '/notifications', label: 'Notifications', icon: Bell, desc: 'Inbox and alerts' },
    { path: '/service-rules', label: 'Service rules', icon: SlidersHorizontal, desc: 'Bookings, memberships and events' },
    { path: '/commercial-terms', label: 'Commercial terms', icon: CirclePercent, desc: 'Commission rates and exceptions' },
    { path: '/platform-policies', label: 'Platform policies', icon: ScrollText, desc: 'Terms and privacy policies' },
  ] },
]

export function visibleNavigation(user) {
  if (!user?.role) return []
  const { role, custom_permissions: overrides } = user
  const platform = PLATFORM_ROLES.includes(role) || role === 'country_admin'
  const global = role === 'super_admin' || user.platform_scope_all
  const label = item => platform && item.platformLabel ? { ...item, label: item.platformLabel } : item
  function allowed(item) {
    const path = item.path || item.to
    if (platform && item.providerOnly) return false
    if (!global && ['/bookboll-balance', '/payout-requests'].includes(path)) return false
    if (platform && ['/brand', '/banners', '/website-domain', '/tracking'].includes(path)
      && !can(CAP.MANAGE_PLATFORM_WEBSITE, role, overrides)) return false
    if (path === '/brand' && !platform && role !== 'provider_admin' && !user.owner_user_id) return false
    return canAccessPage(path, role, overrides)
  }
  return NAV_GROUPS.map(label).map(group => group.to ? group
    : { ...group, items: group.items.filter(allowed).map(label) })
    .filter(group => group.to ? allowed(group) : group.items.length > 0)
}

export function isCurrentItem(item, route) {
  const path = item.path || item.to
  // The operator's payout shortcut redirects to the selected provider's wallet.
  if (path === '/payout-requests' && route.path === '/payment-setup') return true
  if (path !== route.path) return false
  if (!item.query) return true
  return Object.entries(item.query).every(([key, value]) =>
    (route.query[key] || (key === 'type' ? 'venue' : '')) === value)
}
