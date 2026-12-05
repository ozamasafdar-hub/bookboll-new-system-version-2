# Walk-in booking claims and calendar colours

Implemented December 5, 2026.

## Behaviour

- New bookings offer a Walk-in customer option, with WhatsApp phone entry selected initially and email as an alternative.
- The pending contact belongs to the invitation. The shared Walk-in customer record is never renamed or updated with that contact.
- Invitations use 256-bit random tokens stored only as SHA-256 digests, expire after 48 hours, and are consumed in a locked transaction on explicit claim. Reading the invitation does not consume it.
- An email link can sign in an existing customer-only account or create a customer account after collecting a name. Privileged accounts require normal authentication. Phone links use normal sign-in/sign-up before attaching the booking to the account with the matching phone number.
- Claiming transfers the booking, associated payment records and invoice ownership together, preserving amounts, payment status and staff attribution. Expired, used, cancelled, reassigned and blocked-account claims are rejected.
- Delivery failure leaves the saved booking intact, shows a warning and permits a scoped resend. Resending invalidates the previous invitation.
- Membership listings have the same preset/custom colour control as venue listings. Both calendars use that saved colour in day, week and month views, with individual legend entries.
- Each analytics tab has an action for its records. The generic Manage bookings heading action is removed. Staff without access to the destination can view the corresponding analytics record table instead.

## Delivery configuration

- Email uses the platform Laravel mailer. Log/array mailers are not reported as delivered outside tests.
- Set BOOKING_CLAIM_SITE_URL to the customer storefront origin (falls back to FRONTEND_URL).
- WhatsApp uses Bookboll's configured platform sender and an approved Meta utility template. Set BOOKING_CLAIM_WHATSAPP_TEMPLATE (default booking_claim) and BOOKING_CLAIM_WHATSAPP_LANGUAGE (default en). The template body must have one variable: the full claim URL. For example: “Your booking is ready. Claim it here: {{1}}. This private link expires in 48 hours.”
- Railway preview intentionally sends no email or WhatsApp messages. Authorized staff can obtain a preview claim link from the booking detail drawer. Copied accounts cannot claim workspace bookings.
- No Meta template was created or approved as part of this change. Real delivery requires the approved template and configured sender/mail service.

## Verification

- 11 booking claim tests, 63 assertions: creation, email account reuse/signup, staff authentication, expiry/replay, cancellation/reassignment, phone matching, preview restrictions, scoped resending, fake email delivery and mocked WhatsApp failure.
- 40 membership listing/suite regression tests, 436 assertions, including saved colour and scoped schedule feed validation.
- Admin and customer production builds pass.
- Local browser checks passed for admin/provider walk-in phone default, email validation and each accessible analytics action.
- Railway admin/provider checks passed for the walk-in controls and analytics actions. The actual New booking form created a phone walk-in with its pending contact and preview-link action.
- A new email customer claimed through the Railway marketplace, including a refresh before claiming. My bookings and the admin customer records reflected the transfer.
- A phone recipient signed in and claimed through the actual Railway marketplace on a mobile viewport. The booking, email and phone matched the account. Without a claim, the record stayed under Walk-in customer.
- Membership colour was saved through the listing form, then verified in all six combinations of membership/venue calendar and day/week/month views.
- A fresh-browser check found the first-visit city selector covering the claim page. Claim pages now bypass that prompt. Inspecting a link does not send a possibly stale session token.
- A focused session-token regression passed (1 test, 4 assertions) after using the standard customer-login token name so existing password/status revocation also covers email claim sessions.
- Admin and marketplace Railway services deployed successfully at 92ff74a6. The provider business service was unchanged by this change.

## Test data cleanup

Four unpaid test bookings and their private venue listing were removed. The bounded December 5 QA class was stopped and its draft membership archived, following the application's history-preserving removal behaviour. Three test customer accounts were disabled and their sessions revoked. No real payments, emails or WhatsApp messages were sent.
