/**
 * navGroups.js — the admin dashboard's navigation IA, shared by:
 *   • App.vue           — icon rail + hover flyouts + mobile drawer + breadcrumb
 *   • pages/GroupNav.vue — the group landing page (/nav/:group) opened by
 *                          CLICKING a grouped rail button (hover still flies out)
 *
 * Nav IA (redesigned 2026-07-05): task-based groups, ONE canonical home per page —
 * no page appears in two menus. The mental model:
 *   run the day    → Calendar · Bookings
 *   what you sell  → Listings · Schedule exceptions
 *   who buys       → Customers (customer profiles)
 *   your money     → Payments & Wallets (payments + both payout wallets)
 *   your presence  → My Website
 *   growth         → Marketing (promo codes + outbound channels)
 *   configuration  → My Team · Settings
 *   platform staff → Admin (approvals/moderation/countries/audit; capability-gated)
 * "Analytics" (the charts page) is top-level so it stops hiding inside a junk drawer.
 *
 * `desc` is the one-liner on the group landing page cards.
 */
import { LayoutDashboard, Calendar, BookOpen, Users, Wallet, ArrowLeftRight, Building2, CalendarDays, Globe as Globe2, SquareCheck as CheckSquare, ScrollText, Settings, SlidersHorizontal, Bell, UsersRound, Store, Flag, Home, Megaphone, ShieldCheck, Repeat, Newspaper, LineChart, Images, Code2, Banknote, Link2, MailCheck, QrCode, Ticket, GraduationCap } from 'lucide-vue-next'
import { canAccessPage, PLATFORM_ROLES } from './permissions.js'
import { Gift, Percent } from 'lucide-vue-next'
import WhatsappIcon from '../components/WhatsappIcon.vue'

export const NAV_GROUPS = [
  { key: 'home', label: 'Home', icon: Home, to: '/admin' },
  { key: 'analytics', label: 'Analytics', icon: LayoutDashboard, to: '/dashboard' },
  { key: 'calendar', label: 'Venue calendar', icon: Calendar, to: '/calendar' },
  { key: 'bookings', label: 'Bookings', icon: BookOpen, to: '/bookings' },
  { key: 'memberships', label: 'Memberships', icon: GraduationCap,
    blurb: 'Manage members, attendance and scheduled classes.',
    items: [
      { path: '/subscriptions', label: 'Member register', icon: UsersRound, desc: 'Member access, payments and attendance' },
      { path: '/membership-calendar', label: 'Class calendar', icon: CalendarDays, desc: 'Scheduled classes and attendance registers' },
      { path: '/listings', query: { type: 'membership' }, label: 'Membership listings', icon: GraduationCap, desc: 'Membership plans and class schedules' },
    ]},
  { key: 'listings', label: 'Listings', icon: Building2, items: [
    { path: '/listings', query: { type: 'venue' }, label: 'Venue booking listings', icon: Building2, desc: 'Bookable spaces, hours and prices' },
    { path: '/listings', query: { type: 'membership' }, label: 'Membership listings', icon: GraduationCap, desc: 'Membership plans and class schedules' },
  ] },
  { key: 'special-days', label: 'Schedule exceptions', icon: CalendarDays, to: '/special-days' },
  { key: 'customers', label: 'Customers', icon: Users,
    blurb: 'The people who book with you and join your programs — profiles, contact details and booking history.',
    tips: [
      'A customer’s profile keeps their full booking and payment history.',
    ],
    items: [
    { path: '/customers', label: 'All customers', icon: Users, desc: 'Profiles, history & contact details' },
  ]},
  { key: 'money', label: 'Payments', icon: Wallet,
    blurb: 'Booking payments, business earnings and bank payouts.',
    tips: [
      'Full online payments go to your online wallet. Earnings become available 14 days after payment.',
      'Add bank details for automatic payout requests.',
    ],
    items: [
    { path: '/payments', label: 'Payment Records', icon: ArrowLeftRight, desc: 'Every payment, in and out' },
    { path: '/payment-setup', label: 'Online wallet', icon: Banknote, desc: 'Earnings, bank details and scheduled payouts' },
    { path: '/payout-requests', label: 'Payout requests', icon: Banknote, desc: 'Approve payouts and track bank transfers or returns' },
    { path: '/bookboll-balance', label: 'Bookboll balance', icon: Banknote, desc: 'Company earnings, transfer fees and receipts' },
    { path: '/customer-wallets', label: 'Customer wallets', icon: Wallet, desc: 'Customer credit, AUD backing and returns' },
  ]},
  { key: 'website', label: 'My Website', icon: Globe2,
    blurb: 'Create, edit and publish your own booking website with your own branding — customers book you directly, no coding needed.',
    tips: [
      'Start in Site: add your logo, colors and pages, then hit Publish — your site goes live on your bookboll.com address.',
      'Ready to look fully independent? Connect a custom domain and add extra hero slides in Home banners.',
      'Embed & Widgets drops a booking button into any website you already have.',
    ],
    items: [
    { path: '/brand', label: 'Site Editor', icon: Store, desc: 'Branding, pages & publishing' },
    { path: '/website-domain', label: 'Custom domain', icon: Link2, desc: 'Use your own web address' },
    { path: '/banners', label: 'Home banners', icon: Images, desc: 'Hero slides on your homepage' },
    { path: '/website-blog', label: 'Blog', icon: Newspaper, desc: 'Posts on your own site' },
    { path: '/website-embed', label: 'Embed & Widgets', icon: Code2, desc: 'Booking widgets for any website' },
    { path: '/tracking', label: 'Tracking', icon: LineChart, desc: 'Analytics & ad pixels' },
  ]},
  { key: 'marketing', label: 'Marketing', icon: Megaphone,
    blurb: 'Bring customers in and keep them coming back — discounts, and messages sent from your own channels.',
    tips: [
      'Promo codes work at online checkout AND at your front desk when collecting payment.',
      'Connect WhatsApp and your own email sender so messages reach customers from YOUR business, not a generic address.',
    ],
    items: [
    { path: '/promocodes', label: 'Promo codes', icon: Ticket, desc: 'Discounts & campaigns' },
    { path: '/provider-rewards', label: 'Loyalty rewards', icon: Gift, desc: 'Your points and discount rules' },
    { path: '/whatsapp', label: 'WhatsApp', icon: WhatsappIcon, desc: 'Your business messaging channel' },
    { path: '/email-sender', label: 'Email sender', icon: MailCheck, desc: 'Send from your own email address' },
    { path: '/blog-posts', label: 'Blogs', icon: Newspaper, desc: 'Marketplace & For Business posts' },
  ]},
  { key: 'team', label: 'My Team', icon: UsersRound, to: '/team' },
  { key: 'accounts', label: 'Teams & accounts', icon: UsersRound, items: [
    { path: '/team/businesses', label: 'Provider businesses', icon: UsersRound, desc: 'Business owners, staff and venue access' },
    { path: '/team/platform', label: 'Platform team', icon: ShieldCheck, desc: 'Bookboll staff, roles and sign-in access' },
  ]},
  { key: 'admin', label: 'Admin', icon: ShieldCheck,
    blurb: 'Platform controls for the Bookboll team — what goes live, where we operate, and who did what.',
    tips: [
      'Approvals is the daily queue: new venues, programs and payout requests wait there.',
      'Audit Logs answers "who changed this?" for every important action.',
    ],
    items: [
    { path: '/approvals', label: 'Approvals', icon: CheckSquare, desc: 'Venues, programs & payout requests' },
    { path: '/moderation', label: 'Event Moderation', icon: Flag, desc: 'Review community games & events' },
    { path: '/countries', label: 'Countries & Cities', icon: Globe2, desc: 'Where Bookboll operates' },
    { path: '/audit-logs', label: 'Audit Logs', icon: ScrollText, desc: 'Who changed what, and when' },
  ]},
  { key: 'settings', label: 'Settings', icon: Settings,
    blurb: 'Account preferences, service rules and notifications.',
    tips: [
      'Notifications includes your inbox, personal alerts and any business messages you manage.',
    ],
    items: [
    { path: '/settings', label: 'General', icon: Settings, desc: 'Account & preferences' },
    { path: '/service-rules', label: 'Service rules', icon: SlidersHorizontal, desc: 'Bookings, memberships and events' },
    { path: '/commercial-terms', label: 'Commercial terms', icon: Percent, desc: 'Your commission rates and exceptions' },
    { path: '/platform-policies', label: 'Platform policies', icon: ScrollText, desc: 'Review and publish Bookboll terms and privacy' },
    { path: '/notifications', label: 'Notifications', icon: Bell, desc: 'Inbox and alert preferences' },
  ]},
]

// Keep direct business-wallet links accessible, without a duplicate staff menu item.
export const canShowNavItem = (path, role, overrides) =>
  !(path === '/payment-setup' && PLATFORM_ROLES.includes(role)) && canAccessPage(path, role, overrides)
