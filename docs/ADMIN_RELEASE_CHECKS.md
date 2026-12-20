# Admin release checks · 20 December 2026

[Eight-batch roadmap](ADMIN_EXPORTS_POLICIES_WALLETS_ALERTS_PLAN.md) · [Policy editor on preview](https://bookboll-admin-preview.up.railway.app/platform-policies)

**Published on Railway preview only.** All 45 English topics are live in the main preview workspace. Production was untouched. The earlier bilingual plan is superseded.

## Updates during signed-in sessions · 20 December 2026

Verified `59dbc2ad` on Railway preview. The main workspace remained on customer and provider terms version 2 and privacy version 1. Production was untouched.

- Before the change, protected requests returned HTTP 428 as soon as new terms became effective. An idle page could keep displaying the previous screen until a request ran. Returning focus alone did not prompt either audience.
- Open sessions now check the effective policy before in-app navigation, on return to the tab, on reconnect and every 15 seconds while visible. The routine check returns only the policy ID and pending flag. An idle screen may still display previously loaded content until the next check completes. Protected actions are enforced independently on the server.
- Three separate browser contexts were already signed in as a customer, business owner and staff member at publication. All 12 checks passed across desktop light (navigation), mobile light (focus), desktop dark (visibility restored) and mobile dark (idle, Arabic controls). Idle prompts appeared about 9–10 seconds from the start of the publish requests. No browser or layout errors were detected.
- Checked blocked reads, booking creation, cancellation and customer refund decisions with empty test payloads. Staff could not sign. A customer decision unlocked only the customer account. Owner acceptance restored team access in the existing sessions. Each subject recorded a single new agreement.
- An update interrupted an open historical copy. A further update replaced the pending prompt for both audiences. The server rejected the stale version with HTTP 409. Verified the latest agreement and the original signed copy, then removed all rehearsal releases and decisions. Main QA histories and four company wallet totals were unchanged.
- Both affected builds passed, with 790 frontend tests and 85 backend tests (836 assertions).

## Mandatory acceptance on Railway preview · 20 December 2026

[Customer terms v2](https://bookboll-marketplace-preview.up.railway.app/terms?policyVersion=2) took effect at 01:10:47 UTC. [Provider terms v2](https://bookboll-business-preview.up.railway.app/terms?policyVersion=2) followed at 01:10:49 UTC. Only the section on changes to terms was revised for each audience. Privacy remained at version 1. Older references to deferral below describe the previous behaviour.

- A customer accepts once per account. An authorised owner accepts once per business. Until acceptance, users can read the terms, contact support or sign out. Staff can recheck after an owner accepts.
- Code revisions `0f295efe`, `11287ab0` and `824d0f8d` enforced the check, fixed fresh customer sign-in and handled repeated Escape presses. The local suites passed 84 backend tests with 817 assertions and 795 frontend tests. The three frontend builds passed.
- Isolated preview tests covered sign-out, failed status and save requests, owner approval, staff recheck, repeated Escape, outside clicks, a forced native dialog close, public policy pages and a branded customer site. Each rehearsal was removed. Pending account reads and writes returned HTTP 428. No booking, cancellation or refund was submitted with valid transaction data.
- Checked the published prompts at 1474 and 390 CSS pixels in light and dark mode with English and Arabic controls. The text stayed in English. Both QA subjects accepted version 2 once. Verified the earlier signed content and acceptance history, access after acceptance and no renewed prompt at the next login. Company wallet totals were unchanged.

## Earlier version 2 rehearsal · 20 December 2026

The main Railway preview stayed on version 1. Each isolated test used the published English sections for version 1 and added a sentence to the changes section for version 2. The test never updated production.

- Both a customer and an authorised business owner saw exactly one automatic version 2 prompt per pending sign-in. Only the new summary appeared. Choosing **Not now** left the decision pending and the next session prompted again. Acceptance cleared the prompt on later visits, including the branded customer site and the provider staff dashboard.
- In **Agreements**, both signed copies opened in newest-first order. Every section title and paragraph matched its original version. The version 1 acceptance timestamp, role, language and surface were unchanged. Three simultaneous submissions followed by a delayed retry kept a single version 2 record and the first timestamp.
- Drafts and an updated privacy notice triggered no agreement. The scheduled customer update stayed hidden until effective. The provider release did not change the customer decision. The server rejected stale acceptance and staff signing for the owner.
- Chrome covered both roles at 1474 and 390 CSS pixels in light and dark mode. Light runs used English controls and sign-in forms. Dark runs used Arabic controls and fresh authenticated sessions. All eight paths passed. Removed all isolated versions and decisions, then compared the three main preview releases and both original QA histories with the pre-test values. No differences were found.

## Version 1 publication and acceptance · 20 December 2026

| Document | Effective time (UTC) | Topics | Acceptance |
|---|---|---|---|
| [Privacy notice](https://bookboll-marketplace-preview.up.railway.app/privacy-policy?policyVersion=1) | 00:34:18 | 12 | No prompt |
| [Customer terms](https://bookboll-marketplace-preview.up.railway.app/terms?policyVersion=1) | 00:34:20 | 16 | Once per customer |
| [Provider terms](https://bookboll-business-preview.up.railway.app/terms?policyVersion=1) | 00:34:22 | 17 | Once per business by an authorised owner |

- Checked the 45 English sections against the tracked defaults and resolved preview rules before and after publication. The public pages, version links and editor history agreed. Each document had exactly one release.
- Verified 40 Chrome views of the three documents and branded customer terms at 1474, 390 and 320 CSS pixels in English and Arabic site settings. Desktop and mobile used both themes. The narrow checks used dark mode. The text remained English and left-to-right.
- For each audience, tested the published prompt in all four desktop and mobile theme combinations. Deferral left the protected action blocked. Accepted once in the main workspace per QA subject. The customer and business owner each had one English agreement. Repeat sign-in showed no prompt and history matched the published document in all four combinations. The branded site recognised the customer decision. Staff saw the owner requirement and could proceed after owner acceptance.
- Tested all eight independent review, defer, accept, history and repeat-session paths with identical isolated copies of version 1. Removed those copies and agreements. The two main QA decisions remain in the audit trail. The four company wallet totals were unchanged.

## Policy corrections and publication

1. **Event payments.** Customer §8 and provider §9 now explain that Bookboll processes both full online payments and deposits. Any remainder after the fee becomes non-withdrawable booking credit in the event currency once the event ends and funds are verified. Card payments require confirmation of receipt in Wise. Players pay any balance on arrival directly to the host. The venue booking is separate.
2. **Agreement.** Customers accept for themselves. An authorised owner accepts for the business. Signing in or continuing to use the site does not record agreement. Account access, including existing records, cancellations and refunds, requires acceptance of the current terms. Privacy updates are notices and leave marketing preferences unchanged.
3. **Future releases.** Review the English terms, summary and resolved rules before publishing. Controls may use Arabic. Changes to the preview documents require a new version. Production deployment and publication require separate approval.

## Preview revisions

The `codex/payments-railway-preview` branch uses `569b915eb44d` on all three services. It supersedes the bilingual reader from `146f0d62fed8` and `d70d4c0964ff`.

| Railway preview service | Running source | Deployment ID |
|---|---|---|
| [bookboll-admin](https://railway.com/project/b06ae313-6155-4840-8d56-eb85b129dea3/service/45ae9d65-41a7-4694-b2ad-4b3b5be119a7?environmentId=4e93ebf7-420e-4390-8c47-51cf198e98dd&id=f6e8f257-e172-4701-b12c-aadd1674d205) | `569b915eb44d` | `f6e8f257-e172-4701-b12c-aadd1674d205` |
| [bookboll-marketplace](https://railway.com/project/b06ae313-6155-4840-8d56-eb85b129dea3/service/eaea175b-f4cf-4faa-bf2e-3c0d3966d692?environmentId=4e93ebf7-420e-4390-8c47-51cf198e98dd&id=482ea519-db70-433d-8f32-6ef2a4f9bf1c) | `569b915eb44d` | `482ea519-db70-433d-8f32-6ef2a4f9bf1c` |
| [bookboll-business](https://railway.com/project/b06ae313-6155-4840-8d56-eb85b129dea3/service/466bb8c9-adf2-40b5-963f-72518b02df43?environmentId=4e93ebf7-420e-4390-8c47-51cf198e98dd&id=41222064-e91a-4c8b-9d7d-70379c6321a5) | `569b915eb44d` | `41222064-e91a-4c8b-9d7d-70379c6321a5` |

The admin service returned transient HTTP 502 responses during replacement. The interrupted checks passed after Railway reported success. Check readiness before running sign-in tests or starting any publication.

## Earlier English-only checks before general preview publication

All three frontend builds succeeded. All 795 frontend tests passed. The 84 focused backend tests passed with 806 assertions. The policy tests cover all 45 English topics, resolved rules, older bilingual snapshots, duplicate releases, scheduled publication, Arabic field rejection and agreement permissions. Existing versions and acceptance records remain stored as originally signed. The reader only returns English. If an old change note contains Arabic, it directs readers to the full terms. A publisher needs an English summary for any new release.

Chrome tested desktop (1474 px), mobile (390 px) and narrow mobile (320 px) layouts. The 36 checks before publication and 40 isolated release views covered customer terms, provider terms, privacy and branded customer terms under English and Arabic site settings. Both desktop and mobile ran in light and dark mode. The narrow checks used dark mode. Automatic translation was blocked during testing. The policy body remained English and left-to-right. The editor covered editing, search, required rule values, saving, comparison, review, scheduling controls, isolated publication, history and denied provider access. The agreement API checks covered stale versions, concurrent requests, skipped updates and role restrictions.

Customer and provider sign-in, deferral, history, owner-only acceptance and repeat sessions passed. English was recorded as the policy language for all new test agreements, including those accepted through Arabic controls. A branded-site agreement carried across to the marketplace. Temporary releases and their agreements were removed. All 45 main draft topics were English only. No general release was issued. The four company balance figures and both checked provider wallets were unchanged.

## Earlier Batch 8 verification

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

### Earlier bilingual policy checks

Chrome passed 36 public page checks across customer terms, provider terms, privacy and branded customer terms. The checks compared each revised paragraph in English and Arabic at 1474 and 390 pixels in both themes, plus Arabic at 320 pixels in dark mode. External automatic translation was blocked to verify the built-in wording independently. Some surrounding text on the older pages still relies on automatic translation. The isolated release reader used all 45 bilingual sections. Repeated customer and owner logins showed no second prompt after acceptance. Cleanup and the wallet comparison passed.

All three builds succeeded. The 795 frontend tests passed, including the 300 marketplace and business tests rerun after the locale fix. The focused backend run passed 82 tests with 845 assertions covering bilingual wording, agreement permissions, event payments, host credit and access controls. The larger regression totals below are from the original Batch 8 run.

### Original Batch 8 automated checks

- Admin, marketplace and business builds succeeded. All 795 frontend tests passed (495 admin, 295 marketplace and 5 business). The builds reported non-blocking bundle-size and import warnings.
- All 3,302 backend tests passed across the full run and targeted rerun. The first pass had 3,133 passes and 169 failures across 17 suites. After enabling PDO SQLite, restoring the payment rules and both preview routing files to the isolated checkout and updating the two fixtures, all 185 cases in those same 17 suites passed with 946 assertions. That gives 3,117 unaffected passes plus 185 verified rerun cases. The total includes the 139 SQLite tests.
- Use a dedicated disposable MariaDB database with the PHP PDO SQLite extension enabled. The accounting, event, credit and refund tests also create in-memory SQLite tables. The [invitation](../bookboll-BACKEND/tests/Feature/EventJoinPaymentTest.php) and [refund report](../bookboll-BACKEND/tests/Feature/PaymentRefundReportCacheTest.php) fixtures now include the policy and notification migrations they depend on. No assertions were removed.
- [Policy regression coverage](../bookboll-BACKEND/tests/Feature/PlatformPolicyTest.php) now verifies the English-only workflow. [Agreement tests](../bookboll-BACKEND/tests/Feature/PolicyAgreementTest.php) cover subject and release boundaries.

## Release and rollback checklist

- Before release, capture a database backup and confirm the intended revision, environment, migration status, access scopes, customer-review pause and messaging safeguards. Batch 8 adds no schema changes. Check the earlier platform policy and agreement migrations on a recent copy.
- Deploy the reviewed application only after separate approval. Verify health, a read-only wallet comparison, export access and the existing public pages before publishing terms. Existing saved drafts keep their own contents. Compare them with the translated defaults before publishing.
- For each approved publication, check the audience, English text, effective time, resolved rules and summary. Verify one prompt per affected customer or business and no repeat after acceptance. Monitor failed requests, agreement errors and unexpected access denials.
- If a release causes problems, stop further publication. Roll back application code to a known compatible build with the agreement checks intact. Retain policy versions and acceptance records. Correct published text through a newly reviewed version. Never delete agreements to undo a release.
