# Platform access: batch 1

Implemented 10–11 December 2026. Visual redesign and workflow polish remain batch 2.

| Role | Default access | Hard restrictions |
|---|---|---|
| Superadmin | Entire platform | Last active Superadmin is protected |
| Admin | Administration within assigned scope | Cannot create or manage peer Admins or Superadmins; cannot widen own access |
| Platform Staff | Bookings, memberships, collections, customers, event moderation, credit refunds | Stripe refunds never allowed; customer wallets and exports require explicit grants |
| Viewer | Read-only operational records within scope | No mutations, refunds or exports |
| Data Room | Scoped aggregate analytics | No customer records, exports or mutations |

Country, city, business and venue selections intersect. Empty assignments deny record access. Only Superadmin assigns entire-platform scope. Lower-role delegation must fit the actor's scope and capabilities. Revocations and prerequisite permissions apply on the API and client. Stripe refunds remain exclusively in Customer Wallets for permitted platform administrators.

The migration preserves explicit assignments, converts Country Admin to scoped Admin, and records before/after access in platform_access_migrations. Previously unrestricted Admins receive an explicit entire-platform flag. platform:access-audit --plan previews the legacy conversion; platform:access-audit reads the recorded migration. Provider roles retain their existing defaults.

A follow-up migration normalizes orphan platform-directory Staff/Supervisor accounts to Platform Staff (and legacy read-only accounts to Viewer), preserving venue assignments. Accounts attached to provider businesses are excluded. Retired or forbidden custom override keys are removed and audited.

Validation: 143 feature tests, 618 assertions, covering platform roles, account administration, business assignments, customer scope, shared credit, venue coordinates and booking cancellation. Admin production build succeeds; 19 client permission assertions pass; 36 changed PHP files lint successfully.

The foundation suite was rerun after adding legacy normalization: 13 tests, 67 assertions pass. Railway preview passed 25 live checks across Admin, Platform Staff, Viewer and Data Room, including scope denial, peer-admin restrictions, self-escalation prevention, export restrictions, opt-in wallet access, hard Stripe-refund denial for Staff, collection revocation, and session invalidation after access changes. Temporary test accounts were deactivated. Browser inspection verified all five role choices, country/city/business/venue controls, and Staff advanced defaults with no Stripe permission.

Known older-suite status: the isolated unchanged HEAD also fails 22 PaymentDetailsAndRefundTest cases that expect retired direct-Stripe refund behavior or older fee allocation. The new scope checks additionally return 404 rather than 403 for two out-of-scope receipt tests. These are separate from the passing release suite.
