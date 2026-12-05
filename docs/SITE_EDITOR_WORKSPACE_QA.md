# Site Editor workspace, SEO and calendar visibility

Verified December 5, 2026 on Railway preview. Implementation: 5bd56855.

## Site Editor workspace

- /brand uses the full available viewport. The ordinary dashboard top bar and setup/download prompts are hidden on this route; the business support banner remains available.
- Dashboard navigation collapses to a 72px icon rail on entry and expands on leaving. All top-level icons remain clickable, labelled for assistive technology, and named on hover. Group icons expand the appropriate submenu; direct links navigate immediately. The desktop edge handle also collapses/expands navigation on other pages. A mobile menu button retains access to the drawer.
- Appearance, Images, Content (provider), and Settings scroll within one continuous controls panel. The active section tracks scrolling, including the final section at the bottom.
- The address has accessible copy and new-tab actions. Both use the same resolved URL, including the working preview address when wildcard provider domains are unavailable.
- Verified platform and provider accounts at 1607 x 1230 and 390 x 844: viewport bounds, no horizontal overflow, all cards available, section jumps, scroll tracking, desktop/mobile exits, sidebar restoration, clipboard contents, and new-tab target. No browser page errors.
- Inspected desktop and mobile screenshots, including the deployed provider editor.

## Website identity and SEO

- Found that the homepage replaced the advertised name/tagline fallback, and the provider BusinessHome component installed a second head entry overriding custom SEO metadata.
- Removed that competing entry and aligned the editor snippet and homepage through matching websiteMetadata helpers.
- Custom title/description take precedence; blank values use trimmed website name/tagline and then the documented defaults.
- The editor draft bridge includes SEO metadata so the iframe updates title, description, and social previews before saving.
- Deployed browser checks passed for custom metadata and blank-field fallbacks in both platform and provider editor iframes.
- Saved both cases through the actual Railway API on private QA provider 40073, reloaded its actual homepage, and checked title, meta description, Open Graph title, and Twitter description. Restored and verified all four original identity/SEO values afterward.
- Existing canonical and provider noindex policy was preserved. Provider helper text accurately describes homepage/shared-link metadata.
- No marketplace settings were saved during browser checks.

## Venue calendar classes

- The preview membership-schedule API returns December 5 classes at venues 24 and 25. A saved selection excluding these venues reproduces the reported zero-class summary.
- The calendar now states how many classes are outside the venue filter and provides a Show all venues button. Intentional venue selections remain intact until that action is taken.
- Normalized program/venue filter identifiers to avoid mismatches between numeric and string API IDs. The venue calendar now also accepts its date query parameter.
- Reproduced the hidden-class notice on Railway, cleared the filter, and verified class elements in day, week and month views.
- No new bookings or membership classes were created.

## Validation and deployment

- Admin and storefront production builds passed.
- 13 focused Node tests passed: metadata fallback/editor parity, brand button contrast, calendar layout, and local calendar dates.
- Browser scripts outside git: editor-browser.mjs and editor-saved-seo.mjs in the local payment-qa-output folder.
- Both Railway admin and marketplace deployments of 5bd56855 reached SUCCESS. The unchanged business app was skipped.
- An authentication check briefly encountered a 502 while the admin/API service restarted. Repeating it after deployment succeeded.

## Compact navigation follow-up

- Updated the collapsed state to keep navigation icons visible instead of hiding the entire sidebar.
- Local browser checks passed for platform and provider accounts: 72px rail and 44px controls, accessible names/tooltips, current-group and other-group expansion, keyboard Enter, direct navigation restoring the full sidebar, a 1024px viewport, and the mobile drawer.
- Admin production build passed.
