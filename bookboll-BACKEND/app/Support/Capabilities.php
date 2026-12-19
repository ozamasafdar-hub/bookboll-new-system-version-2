<?php

namespace App\Support;

/**
 * Capabilities — the single source of truth for what each role may DO.
 *
 * A direct port of the dashboard's lib/permissions.js, deliberately keeping the
 * same names and the same role→capability sets so the API enforces exactly what
 * the UI offers. Anything that changes here must change there too.
 *
 *   PLATFORM (Bookboll)             PROVIDER (a business, top → bottom)
 *   ─────────────────────────       ──────────────────────────────────────────
 *   super_admin    everything       provider_admin       Owner: full control
 *   country_admin  their countries  facility_admin       Manager: all but payouts
 *   platform_staff ops + approvals  provider_supervisor  Supervisor: ops + catalog
 *                                   staff                Staff: ops + payments
 *                                   provider_viewer      Viewer: read-only
 *
 * These live alongside the older `module.action` permissions, which still back
 * the legacy admin / senior_employee / junior_employee / guard roles.
 */
class Capabilities
{
    public const VIEW_ANALYTICS = 'view_analytics';
    public const VIEW_PAYMENTS = 'view_payments';
    public const VIEW_CUSTOMERS = 'view_customers';
    public const VIEW_EVENTS = 'view_events';
    public const REFUND_CREDIT = 'refund_credit';
    public const REFUND_STRIPE = 'refund_stripe';
    public const VIEW_CUSTOMER_WALLETS = 'view_customer_wallets';
    public const MANAGE_CREDIT_HOLDS = 'manage_credit_holds';
    public const EXPORT_ANALYTICS = 'export_analytics';
    public const EXPORT_EVENTS = 'export_events';

    // ── Operations ───────────────────────────────────────────────────────────
    public const VIEW_CALENDAR        = 'view_calendar';
    public const VIEW_BOOKINGS        = 'view_bookings';
    public const MANAGE_BOOKINGS      = 'manage_bookings';
    public const VIEW_SUBSCRIPTIONS   = 'view_subscriptions';
    public const MANAGE_SUBSCRIPTIONS = 'manage_subscriptions';
    public const MANAGE_CUSTOMERS     = 'manage_customers';
    public const ACCEPT_PAYMENTS      = 'accept_payments';

    // ── Business ─────────────────────────────────────────────────────────────
    public const MANAGE_LISTINGS      = 'manage_listings';
    public const MANAGE_PROMOCODES    = 'manage_promocodes';
    public const MANAGE_WEBSITE       = 'manage_website';
    public const MANAGE_WEBSITE_BLOG  = 'manage_website_blog';
    public const VIEW_WALLET          = 'view_wallet';
    public const MANAGE_PAYOUTS       = 'manage_payouts';
    public const WITHDRAW_FUNDS       = 'withdraw_funds';
    public const MANAGE_TEAM          = 'manage_team';
    public const MODERATE_EVENTS      = 'moderate_events';

    // ── Platform administration ──────────────────────────────────────────────
    public const MANAGE_GEOGRAPHY           = 'manage_geography';
    public const MANAGE_LOYALTY             = 'manage_loyalty';
    public const MANAGE_PLATFORM_WEBSITE    = 'manage_platform_website';
    public const MANAGE_PLATFORM_BLOG       = 'manage_platform_blog';
    public const MANAGE_PROMOCODES_PLATFORM = 'manage_promocodes_platform';
    public const MANAGE_PLATFORM_CATALOG    = 'manage_platform_catalog';
    public const APPROVE_LISTINGS           = 'approve_listings';
    public const APPROVE_WITHDRAWALS        = 'approve_withdrawals';
    public const APPROVE_PAYOUTS            = 'approve_payouts';
    public const DRAFT_POLICIES = 'draft_platform_policies';
    public const PLATFORM_ADMIN             = 'platform_admin';

    // ── Per-page exports ─────────────────────────────────────────────────────
    public const VIEW_REWARDS = 'view_rewards';
    public const VIEW_POINTS = 'view_points';
    public const CONFIGURE_REWARDS = 'configure_rewards';
    public const ADJUST_POINTS = 'adjust_points';
    public const PAUSE_REWARDS = 'pause_rewards';
    public const MANAGE_TAXES = 'manage_taxes';
    public const EXPORT_REWARDS = 'export_rewards';
    public const EXPORT_BOOKINGS      = 'export_bookings';
    public const EXPORT_PAYMENTS      = 'export_payments';
    public const EXPORT_CUSTOMERS     = 'export_customers';
    public const EXPORT_SUBSCRIPTIONS = 'export_subscriptions';
    public const EXPORT_CATALOG       = 'export_catalog';

    /** @return string[] every capability, in a stable order */
    public static function all(): array
    {
        return [
            self::MANAGE_TAXES,self::VIEW_REWARDS,self::VIEW_POINTS,self::CONFIGURE_REWARDS,self::ADJUST_POINTS,self::PAUSE_REWARDS,self::EXPORT_REWARDS,
            self::VIEW_ANALYTICS,self::VIEW_PAYMENTS,self::VIEW_CUSTOMERS,self::VIEW_EVENTS,self::REFUND_CREDIT,self::REFUND_STRIPE,self::VIEW_CUSTOMER_WALLETS,self::MANAGE_CREDIT_HOLDS,self::EXPORT_ANALYTICS,self::EXPORT_EVENTS,
            self::VIEW_CALENDAR, self::VIEW_BOOKINGS, self::MANAGE_BOOKINGS,
            self::VIEW_SUBSCRIPTIONS, self::MANAGE_SUBSCRIPTIONS, self::MANAGE_CUSTOMERS,
            self::ACCEPT_PAYMENTS, self::MANAGE_LISTINGS, self::MANAGE_PROMOCODES,
            self::MANAGE_WEBSITE, self::MANAGE_WEBSITE_BLOG, self::VIEW_WALLET,
            self::MANAGE_PAYOUTS, self::WITHDRAW_FUNDS, self::MANAGE_TEAM,
            self::MODERATE_EVENTS, self::MANAGE_GEOGRAPHY, self::MANAGE_LOYALTY,
            self::MANAGE_PLATFORM_WEBSITE, self::MANAGE_PLATFORM_BLOG,
            self::MANAGE_PROMOCODES_PLATFORM, self::MANAGE_PLATFORM_CATALOG,
            self::APPROVE_LISTINGS, self::APPROVE_WITHDRAWALS, self::APPROVE_PAYOUTS,
            self::PLATFORM_ADMIN, self::DRAFT_POLICIES,
            self::EXPORT_BOOKINGS, self::EXPORT_PAYMENTS, self::EXPORT_CUSTOMERS,
            self::EXPORT_SUBSCRIPTIONS, self::EXPORT_CATALOG,
        ];
    }

    /** @return string[] */
    public static function exports(): array
    {
        return [
            self::EXPORT_BOOKINGS, self::EXPORT_PAYMENTS, self::EXPORT_CUSTOMERS,
            self::EXPORT_SUBSCRIPTIONS, self::EXPORT_CATALOG,
        ];
    }

    /** @return string[] */
    public static function platformAdminCaps(): array
    {
        return [
            self::MANAGE_GEOGRAPHY, self::MANAGE_LOYALTY, self::MANAGE_PLATFORM_WEBSITE,
            self::MANAGE_PLATFORM_BLOG, self::MANAGE_PROMOCODES_PLATFORM,
            self::MANAGE_PROMOCODES, self::MANAGE_PLATFORM_CATALOG,
            self::APPROVE_LISTINGS, self::APPROVE_WITHDRAWALS, self::APPROVE_PAYOUTS,
        ];
    }

    /** Shared operations set — the day-to-day desk work. @return string[] */
    public static function opsCaps(): array
    {
        return [
            self::VIEW_CALENDAR, self::VIEW_BOOKINGS, self::MANAGE_BOOKINGS,
            self::VIEW_SUBSCRIPTIONS, self::MANAGE_SUBSCRIPTIONS,
            self::MANAGE_CUSTOMERS, self::ACCEPT_PAYMENTS,
        ];
    }

    // ── Provider tiers, each building on the one below ────────────────────────

    /** @return string[] */
    public static function viewerCaps(): array
    {
        return [self::VIEW_REWARDS, self::VIEW_POINTS, self::VIEW_CALENDAR, self::VIEW_BOOKINGS, self::VIEW_SUBSCRIPTIONS,self::VIEW_CUSTOMERS,self::VIEW_PAYMENTS];
    }

    /** @return string[] */
    public static function staffCaps(): array
    {
        return array_merge(self::viewerCaps(), [
            self::MANAGE_BOOKINGS, self::MANAGE_SUBSCRIPTIONS,
            self::MANAGE_CUSTOMERS, self::ACCEPT_PAYMENTS, self::VIEW_CUSTOMERS, self::VIEW_PAYMENTS,
        ]);
    }

    /**
     * Supervisor adds catalog and promotions. Exports, website and
     * wallet are NOT base — the owner/manager grants those per person.
     *
     * @return string[]
     */
    public static function supervisorCaps(): array
    {
        return array_merge(self::staffCaps(), [
            self::MANAGE_LISTINGS, self::MANAGE_PROMOCODES,
        ]);
    }

    /** Manager handles operations and lower-role team members; wallet and exports are opt-in. @return string[] */
    public static function managerCaps(): array
    {
        return array_merge(self::supervisorCaps(), [self::CONFIGURE_REWARDS,
            self::MANAGE_WEBSITE, self::MANAGE_WEBSITE_BLOG, self::MANAGE_TEAM,
            self::VIEW_ANALYTICS,
        ]);
    }

    /** @return string[] */
    public static function ownerCaps(): array
    {
        return array_merge(self::managerCaps(), self::exports(), [self::MANAGE_TAXES,self::ADJUST_POINTS,self::PAUSE_REWARDS,self::EXPORT_REWARDS,self::VIEW_WALLET,self::WITHDRAW_FUNDS,self::MANAGE_PAYOUTS,self::VIEW_EVENTS,self::MODERATE_EVENTS,self::EXPORT_ANALYTICS,self::EXPORT_EVENTS]);
    }

    /**
     * Country Admin is super-equivalent but scoped to their countries, so they do
     * NOT hold the global Bookboll-HQ content caps (there is one marketplace site,
     * blog and catalog for everyone) nor the provider-own-website caps (they have
     * no white-label of their own). Everything else they get, enforced
     * per-jurisdiction by the query scoping.
     *
     * @return string[]
     */
    public static function countryAdminCaps(): array
    {
        $exclude = [
            self::MANAGE_PLATFORM_WEBSITE, self::MANAGE_PLATFORM_BLOG,
            self::MANAGE_PLATFORM_CATALOG, self::MANAGE_WEBSITE, self::MANAGE_WEBSITE_BLOG,
        ];

        return array_values(array_diff(self::all(), $exclude));
    }

    /**
     * role → capabilities. Mirrors ROLE_CAPS in lib/permissions.js.
     *
     * @return array<string, string[]>
     */
    public static function roleMap(): array
    {
        return [
            // Platform
            'super_admin'    => self::all(),
            // Legacy Laravel role that predates the split; the dashboard treats it
            // as a full platform owner (currentUser.js pickPrimaryRole).
            'admin'          => self::adminCaps(),
            'country_admin'  => array_values(array_diff(self::adminCaps(), [self::REFUND_STRIPE])),
            'platform_staff' => array_merge(self::opsCaps(), [self::VIEW_PAYMENTS,self::VIEW_CUSTOMERS,self::VIEW_EVENTS,self::MODERATE_EVENTS,self::REFUND_CREDIT]),
            'platform_viewer' => [self::VIEW_CALENDAR,self::VIEW_BOOKINGS,self::VIEW_SUBSCRIPTIONS,self::VIEW_CUSTOMERS,self::VIEW_PAYMENTS,self::VIEW_EVENTS],
            'data_room' => [self::VIEW_ANALYTICS],

            // Provider
            'provider_admin'      => self::ownerCaps(),
            'facility_admin'      => self::managerCaps(),
            'provider_supervisor' => self::supervisorCaps(),
            'staff'               => self::staffCaps(),
            'provider_viewer'     => self::viewerCaps(),

            // Legacy provider-side rows kept working
            'senior_employee' => [
                self::VIEW_CUSTOMERS, self::VIEW_PAYMENTS,
                self::VIEW_CALENDAR, self::VIEW_BOOKINGS, self::MANAGE_BOOKINGS,
                self::MANAGE_CUSTOMERS, self::ACCEPT_PAYMENTS,
            ],
            'junior_employee' => [self::VIEW_CALENDAR, self::VIEW_BOOKINGS, self::MANAGE_BOOKINGS],
            'guard'           => [self::VIEW_CALENDAR, self::VIEW_BOOKINGS],
        ];
    }

    public static function adminCaps(): array
    {
        return array_values(array_diff(self::all(), [self::DRAFT_POLICIES,self::MANAGE_TAXES,self::MANAGE_PLATFORM_WEBSITE,self::MANAGE_PLATFORM_BLOG,self::MANAGE_PLATFORM_CATALOG]));
    }

    /** Hard role ceilings also apply to legacy stored grants. */
    public static function ceiling(string $role): array
    {
        if (in_array($role,self::providerRoles(),true)) {
            if (in_array($role,['provider_viewer','guard'],true)) return array_merge(self::viewerCaps(),[self::VIEW_CUSTOMERS,self::VIEW_PAYMENTS,self::VIEW_ANALYTICS,self::VIEW_EVENTS]);
            if ($role==='provider_admin') return self::ownerCaps();
            if ($role==='facility_admin') return array_values(array_diff(self::ownerCaps(),[self::MANAGE_PAYOUTS]));
            $base=$role==='provider_supervisor' ? [...self::supervisorCaps(), self::CONFIGURE_REWARDS] : (self::roleMap()[$role]??[]);
            return array_merge($base,self::exports(),[self::MANAGE_TAXES,self::MANAGE_PROMOCODES,self::VIEW_CUSTOMERS,self::VIEW_PAYMENTS,self::VIEW_WALLET,self::VIEW_ANALYTICS,self::VIEW_EVENTS,self::EXPORT_ANALYTICS,self::EXPORT_EVENTS]);
        }
        if ($role==='data_room') return [self::VIEW_ANALYTICS];
        if ($role==='platform_viewer') return array_merge(self::roleMap()[$role],[self::VIEW_ANALYTICS,self::VIEW_WALLET,self::VIEW_CUSTOMER_WALLETS]);
        if ($role==='platform_staff') return array_values(array_diff(self::all(), [self::MANAGE_TAXES,self::REFUND_STRIPE,self::MANAGE_TEAM,self::MANAGE_PAYOUTS,self::WITHDRAW_FUNDS,self::APPROVE_PAYOUTS,self::APPROVE_WITHDRAWALS,self::MANAGE_GEOGRAPHY,self::MANAGE_LOYALTY,self::MANAGE_PLATFORM_WEBSITE,self::MANAGE_PLATFORM_BLOG,self::MANAGE_PLATFORM_CATALOG,self::PLATFORM_ADMIN,self::DRAFT_POLICIES]));
        if ($role==='country_admin') return self::roleMap()[$role];
        return $role==='admin' ? [...self::adminCaps(), self::DRAFT_POLICIES] : self::all();
    }

    public static function prerequisites(): array
    {
        return [self::VIEW_POINTS=>[self::VIEW_REWARDS],self::ADJUST_POINTS=>[self::VIEW_POINTS],self::EXPORT_REWARDS=>[self::VIEW_POINTS],self::CONFIGURE_REWARDS=>[self::VIEW_REWARDS],self::PAUSE_REWARDS=>[self::VIEW_REWARDS],self::MANAGE_PAYOUTS=>[self::VIEW_WALLET],self::WITHDRAW_FUNDS=>[self::VIEW_WALLET],self::EXPORT_CATALOG=>[self::MANAGE_LISTINGS],self::MANAGE_BOOKINGS=>[self::VIEW_BOOKINGS],self::MANAGE_SUBSCRIPTIONS=>[self::VIEW_SUBSCRIPTIONS],self::MANAGE_CUSTOMERS=>[self::VIEW_CUSTOMERS],self::ACCEPT_PAYMENTS=>[self::VIEW_PAYMENTS],self::REFUND_CREDIT=>[self::VIEW_PAYMENTS],self::REFUND_STRIPE=>[self::VIEW_CUSTOMER_WALLETS],self::MANAGE_CREDIT_HOLDS=>[self::VIEW_CUSTOMER_WALLETS],self::MODERATE_EVENTS=>[self::VIEW_EVENTS],self::EXPORT_BOOKINGS=>[self::VIEW_BOOKINGS],self::EXPORT_PAYMENTS=>[self::VIEW_PAYMENTS],self::EXPORT_CUSTOMERS=>[self::VIEW_CUSTOMERS],self::EXPORT_SUBSCRIPTIONS=>[self::VIEW_SUBSCRIPTIONS],self::EXPORT_ANALYTICS=>[self::VIEW_ANALYTICS],self::EXPORT_EVENTS=>[self::VIEW_EVENTS]];
    }

    /** Roles that see the whole platform, unscoped. @return string[] */
    public static function globalRoles(): array
    {
        return ['super_admin'];
    }

    /** Platform-side roles (scoped by jurisdiction, not ownership). @return string[] */
    public static function platformRoles(): array
    {
        return ['super_admin', 'admin', 'country_admin', 'platform_staff', 'platform_viewer', 'data_room'];
    }

    /** Provider-side roles (scoped by business ownership). @return string[] */
    public static function providerRoles(): array
    {
        return [
            'provider_admin', 'facility_admin', 'provider_supervisor',
            'staff', 'provider_viewer', 'senior_employee', 'junior_employee', 'guard',
        ];
    }
}
