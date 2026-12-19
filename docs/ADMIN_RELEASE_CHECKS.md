# Admin release checks · 20 December 2026

[Eight-batch roadmap](ADMIN_EXPORTS_POLICIES_WALLETS_ALERTS_PLAN.md) · [Policy editor on preview](https://bookboll-admin-preview.up.railway.app/platform-policies)

**Release decision — hold production and general policy publication.** The Arabic drafts are ready for review. No general policy was published and no production service was changed. Test releases and acceptances used private rehearsal workspaces. A final read of the main workspace confirmed all 45 Arabic defaults, zero draft revisions, no released versions and no pending decisions or agreement history for the two QA signers.

## What needs a decision

1. **Event payments.** Provider terms §9 describe online seat fees paid into a host’s connected Stripe account and say Bookboll does not process that money. Customer terms §8 describe online collection and host booking credit. Reconcile the two descriptions with checkout, including deposits, before approving either language.
2. **Agreement.** The final sections of the customer, provider and privacy documents describe continued use as acceptance. The application requests explicit acceptance of effective customer and provider releases and treats privacy as a separate notice. Review the wording for each audience. The translation preserves the source.
3. **Publication.** Review the Arabic and English text side by side, including current fee rates, cancellation windows and payout rules. Check the change summary in both languages. The editor has a single summary field, so include both languages when preparing the release. Obtain separate approval for production and for publishing the reviewed text.

## Preview revisions

Application branch `codex/payments-railway-preview`. Translation and test changes landed in `6104678396d8`. The date and dark-mode fix followed in `532e46498a29`. The business language menu changed in `30d2cf52172f`. Updating the test fixtures and documentation in `8c7e84ec1a70` triggered an admin redeploy with unchanged application code. The final admin check repeated the draft, access, balance and sign-in checks on that deployment.

| Railway preview service | Running source | Deployment ID |
|---|---|---|
| [bookboll-admin](https://railway.com/project/b06ae313-6155-4840-8d56-eb85b129dea3/service/45ae9d65-41a7-4694-b2ad-4b3b5be119a7?environmentId=4e93ebf7-420e-4390-8c47-51cf198e98dd&id=4f44bacf-cfa0-4af6-980a-c08db4cf94b6) | `8c7e84ec1a70` | `4f44bacf-cfa0-4af6-980a-c08db4cf94b6` |
| [bookboll-marketplace](https://railway.com/project/b06ae313-6155-4840-8d56-eb85b129dea3/service/eaea175b-f4cf-4faa-bf2e-3c0d3966d692?environmentId=4e93ebf7-420e-4390-8c47-51cf198e98dd&id=173459fa-d4aa-490b-b8ea-3b171f59e235) | `532e46498a29` | `173459fa-d4aa-490b-b8ea-3b171f59e235` |
| [bookboll-business](https://railway.com/project/b06ae313-6155-4840-8d56-eb85b129dea3/service/466bb8c9-adf2-40b5-963f-72518b02df43?environmentId=4e93ebf7-420e-4390-8c47-51cf198e98dd&id=9b54ab0f-9334-426d-bc2c-abf12aaa5c9d) | `30d2cf52172f` | `9b54ab0f-9334-426d-bc2c-abf12aaa5c9d` |

The admin service returned transient HTTP 502 responses during replacement. The interrupted checks passed after Railway reported success. Check readiness before running sign-in tests or starting any publication.

## Verification

Chrome used desktop and phone viewports at 1474 and 390 CSS pixels in light and dark mode. Narrow checks included 320 pixels, touch emulation and Arabic right-to-left layout. These were browser tests with QA accounts. No physical device certification is implied.

| Batch | Preview checks and observations |
|---|---|
| 1 · Wallets | Checked the company view, the platform view of a provider and the owner view. Four cards, next request date, calculation, debt history and search worked. 43 adjusted payments matched 36 grouped rows with AUD 153.81 reversed in both views. No offline debt was recorded. |
| 2 · Payout banks | Opened both drawers. Exercised Wise sandbox recipient review, Qatar and Australia fields, masking, confirmation, back navigation, country reset and Escape. Staff, viewer and support sessions were denied bank changes. Exited the support session. No bank was saved or transfer initiated. |
| 3 · Staff alerts | All 29 action links matched their sources. The snapshot had 15 businesses, 5 venues, 6 listings, 2 programs, no new payout approvals and one transfer requiring review. All 28 submissions were overdue. The [operations queue](https://bookboll-admin-preview.up.railway.app/notifications?tab=operations) still needs a reviewer. No decisions were made. |
| 4 · Booking exports | A filtered CSV contained 34 unique bookings. The all-record scope reported 19,214. Tested custom columns, masked previews, remembered preferences, selected-row Excel and the Free plan upgrade prompt. |
| 5 · Members and payments | Exported 106 members and 80 filtered membership payments. Checked two-row Excel files, linked collection and refund views, allocation options and the Free plan gate. Across all three reports the API rejected unknown and duplicate fields, stale counts and provider requests for internal treasury columns. |
| 6 · Policy editor | Verified 16 customer, 17 provider and 12 privacy topics, both languages, rule placeholders, search, keyboard editing, comparison, scheduling controls, review gates, isolated publication and history. Compared each rendered section with the release response. Checked branded customer pages, provider pages, dates and language-menu contrast. |
| 7 · Agreements | Tested customer and owner sign-in, deferral, review, explicit agreement, history and repeat sign-in. Tested stale submissions, simultaneous decisions, skipped versions, wrong business, the non-owner gate and recognition of a branded-site acceptance on the marketplace. A privacy release alone did not trigger agreement. |

The company’s available, processing, in-transfer and statement balances and both checked provider wallets stayed unchanged across comparison reads. The QA scripts removed their isolated releases and linked agreements. No QA plan changes were made. Preview checks used a Super Admin, Free provider owners, facility managers, restricted staff, a viewer, a support session and customers. Successful Premium exports, plan expiry and scoped platform permissions were checked with isolated backend fixtures. Repeat those paths on preview with dedicated accounts before a production sign-off.

### Automated checks

- Admin, marketplace and business builds succeeded. All 795 frontend tests passed (495 admin, 295 marketplace and 5 business). The builds reported non-blocking bundle-size and import warnings.
- All 3,302 backend tests passed across the full run and targeted rerun. The first pass had 3,133 passes and 169 failures across 17 suites. After enabling PDO SQLite, restoring the payment rules and both preview routing files to the isolated checkout and updating the two fixtures, all 185 cases in those same 17 suites passed with 946 assertions. That gives 3,117 unaffected passes plus 185 verified rerun cases. The total includes the 139 SQLite tests.
- Use a dedicated disposable MariaDB database with the PHP PDO SQLite extension enabled. The accounting, event, credit and refund tests also create in-memory SQLite tables. The [invitation](../bookboll-BACKEND/tests/Feature/EventJoinPaymentTest.php) and [refund report](../bookboll-BACKEND/tests/Feature/PaymentRefundReportCacheTest.php) fixtures now include the policy and notification migrations they depend on. No assertions were removed.
- [Policy regression coverage](../bookboll-BACKEND/tests/Feature/PlatformPolicyTest.php) now uses the actual Arabic defaults and checks all section headings and bodies, numeric references, placeholders, paragraph and bullet counts, support addresses and the resolved public response. [Agreement tests](../bookboll-BACKEND/tests/Feature/PolicyAgreementTest.php) cover subject and release boundaries.

## Release and rollback checklist

- Before release, capture a database backup and confirm the intended revision, environment, migration status, access scopes, customer-review pause and messaging safeguards. Batch 8 adds no schema changes. Check the earlier platform policy and agreement migrations on a recent copy.
- Deploy the reviewed application only after separate approval. Verify health, a read-only wallet comparison, export access and the existing public pages before publishing terms. Existing saved drafts keep their own contents. Compare them with the translated defaults before publishing.
- For each approved publication, check the audience, language pair, effective time, resolved rules and summary. Verify one prompt per affected customer or business and no repeat after acceptance. Monitor failed requests, agreement errors and unexpected access denials.
- If a release causes problems, stop further publication. Roll back application code to a known compatible build with the agreement checks intact. Retain policy versions and acceptance records. Correct published text through a newly reviewed version. Never delete agreements to undo a release.
