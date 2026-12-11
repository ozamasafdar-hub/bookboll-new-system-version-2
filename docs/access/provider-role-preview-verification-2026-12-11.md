# Provider role verification — Railway preview

Date: 11 December 2026, Asia/Qatar. Live checks ran 22:02–22:06 local time.

## Result

All **133 authenticated preview API checks passed** against application commit `6315f4d7`, deployment `90596c4b-90a4-4243-a001-2f92e513d94c` (Railway SUCCESS).

These checks used each account's own login session, not Superadmin impersonation. They verify authorization and data boundaries; they are not an exhaustive browser layout walkthrough. Visual changes remain Batch 2. Live refund checks exercised authorization and previews against an existing refunded sandbox receipt; actual credit creation for each permitted role was verified with isolated automated fixtures, without moving external money.

## Accounts and role matrix

| Role | Preview account | Own records | Create bookings/memberships and collect cash | Credit-refund preview | Exports by default | Wallet by default |
| --- | --- | --- | --- | --- | --- | --- |
| Owner | 40073, existing QA owner | Pass | Pass | Allowed | Allowed | Allowed |
| Manager | 43970 | Pass | Pass | Allowed | Denied | Denied |
| Supervisor | 43971 | Pass | Pass | Denied | Denied | Denied |
| Staff | 43972 | Pass | Pass | Denied | Denied | Denied |
| Viewer | 43973 | Pass | Write denied | Denied | Denied | Denied |

For every role, other-business booking/member records, foreign booking collection, platform treasury, customer-wallet administration and Stripe refunds were denied. Own payment details, payment lists, membership lists and customer lists loaded successfully. Team management was limited to Owner and Manager.

## Custom permissions and scope

- A Manager could not create a peer Manager or Owner, grant an export permission they lacked, change their own scope, clear a Staff listing restriction, or edit a broader Viewer account.
- Explicit Staff grants enabled booking export, credit-refund preview and wallet visibility. They did not enable Stripe refunds, bank changes or another business's wallet.
- Venue 24, listing 77 and program 7 assignments survived a save/read round trip. An allowed booking/member remained accessible; a member in another program was denied.
- Foreign venue/listing assignments were rejected. Empty scope remained inside business 25.
- A restricted Staff account could not see whole-business wallet totals despite its wallet grant.
- Access edits invalidated the previous session immediately. Disabling the account invalidated its session.

The local suite additionally tests same-business venue/listing separation, permission ceilings/dependencies, support sessions, legacy booking IDs and last-owner/account-administration protections. See [Batch 1 policy and local verification](provider-roles-batch1.md).

## Existing account audit and cleanup

The read-only audit covered all 53 records returned by the existing provider-team directory: 31 Owner, 14 Manager, 2 Supervisor, 3 Staff, 2 Viewer and one legacy Admin-labelled account (37052). None had stored custom grants or revokes. Existing role assignments were not rewritten; the legacy Admin-labelled record was not silently converted to a provider role.

Cleanup was independently re-read after the test run:

- Accounts 43970–43973: inactive.
- QA bookings 21631–21634: cancelled.
- QA memberships 1924–1927: cancelled.
- All test login sessions were logged out or revoked. Existing Owner 40073 retained its role and scope.

The operational checks recorded QAR 4 partial cash collections against QAR 10 preview-only bookings. These are sandbox audit records, not real payments or customer messages.

Sanitized local evidence: `C:/Users/maxnu/Documents/Codex/payment-qa-output/provider-access-preview-evidence.json` and `provider-access-preview-cleanup.json`. No passwords or tokens are included.

## Additional findings

The new report-review permission check initially repeated business lookups for every payment row. It was moved outside the row loop; the subsequent preview deployment passed its startup/accounting checks and the live matrix above.

A cleanup probe used the unsupported individual `GET /admin/users/{id}` route, which returned an existing missing-handler server error. Cleanup verification used the supported team-directory endpoint instead; none of the 133 role checks depend on that unsupported route.

The broad historical refund suite has 23 pre-existing failures reproduced against the pre-batch implementations. Those tests expect older refund or fee rules and are not claimed as passing. All new and targeted access/refund regression checks passed.
