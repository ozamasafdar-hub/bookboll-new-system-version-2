# Provider team design batch 2 — verification

Verified 11 December 2026 on Railway preview. Runtime commit: `25830adc` (UI `d18cf1fa`). Deployment: `0e233009-10cc-48c8-ad68-043344693386`, successful.

## Changes

- Shared four-step provider editor: Account & role, Access scope, Permissions, Review. Used by provider team creation/editing and platform business invitations/editing.
- Role-specific icons and colors; searchable venue, listing and membership-program selectors; optional international phone field; active/inactive access; clear role-default and custom-permission summaries.
- Explicit whole-business default, scoped-wallet restriction, owner-only bank settings and platform-only Stripe refunds.
- Provider directory includes role filters with counts, a role guide, status filtering and clear edit actions.
- Fixed header/progress/footer and scrollable content adapt to small screens. Validation remains next to the relevant fields; review steps can be edited before saving.
- Scoped listing/program picker data now comes from the backend. Listing records are explicitly mapped to preserve venue IDs rather than losing them through the model accessor.

## Backend checks

32 tests passed (331 assertions) across ProviderAccessFoundationTest, BusinessSetupAccessTest and MultipleBusinessOwnersTest. After the venue-ID correction, all 6 ProviderAccessFoundationTest cases passed again (100 assertions), including business isolation, delegated listing/program restrictions and serialized venue IDs. Admin production build passed.

## Live preview checks

- All five provider role choices render and select correctly.
- Owner created staff with venue, listing and membership-program restrictions plus credit-refund and booking-export grants. API persistence and reopened editor matched.
- Platform administrator opened that provider account through the same four-step editor with its saved scope and permissions.
- Platform invitation created an inactive Viewer without write/refund grants. Preview invitation messaging remained disabled.
- An actual scoped Manager account saw only Supervisor, Staff and Viewer choices; inherited venue/listing/program restrictions remained selected; exports beyond the manager's own access were unavailable.
- Edge desktop (1440px) and mobile (390px and 360px) screenshots inspected. Light and dark themes checked. No horizontal drawer/page overflow, footer clipping or browser runtime errors observed.
- Temporary accounts 44054–44059 were deactivated after testing. No payments, refunds or exports were executed in this design pass; Batch 1 enforcement is retained.

Local browser evidence: `C:/Users/maxnu/Documents/Codex/payment-qa-output/provider-batch2-live-*.png` and `provider-batch2-live-results.json`.
