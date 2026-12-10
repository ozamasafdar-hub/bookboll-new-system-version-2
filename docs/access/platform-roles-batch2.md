# Platform access: batch 2

Implemented 11 December 2026 on Railway preview.

The platform account editor now uses four steps: account and role, access scope, permissions, and review. It reuses the existing account API, capability ceilings, scope rules and unsaved-change guard. Provider account editing keeps its existing workflow.

The design uses the existing Bookboll typeface and surface tokens, action blue (#245fe5), operational green (#08755c), read-only slate (#56677a), analytics violet (#6952aa), and amber for broad or sensitive access. Role icons identify responsibilities. Desktop uses a side panel; phones use the full viewport with an independently scrolling body and persistent Back/Continue/Save controls.

Included:
- Role filters and role-specific icons in the platform directory; Viewer and Data Room included in directory membership.
- Inline name/email validation with focus on the invalid field.
- Country, city, business and venue pickers with matching-venue preview and explicit empty-scope guidance.
- Searchable permissions, changes-only filtering, reset-to-role defaults and dependency guidance.
- Read-only review of scope and effective permissions, including refund, customer-wallet and export access.
- Improved aggregate analytics layout, status bars, currency record counts, date controls and empty states.

Validation: production build passed; role ceiling/dependency checks passed. Railway browser checks covered new-account validation, venue selection, Staff permission search and an unsaved wallet grant, review reflecting the grant while keeping Stripe blocked, and discard without creating an account. Mobile checks at the browser's effective 434px and 356px CSS widths showed no horizontal overflow and kept footer controls visible. Desktop and role-directory checks complete before delivery.

No production accounts or financial records were changed during UI testing.
