# Listing and schedule refinements — December 5, 2026

One shared deposit editor now mirrors the setting across storefronts and persists a shared policy. The fee floor uses the higher channel rate so fixed deposits and default percentages collect the same amount on marketplace and website. Channel commissions and cash permissions remain independent. Existing records retain their historical policy until edited.

The pricing sheet displays 24 hourly rows and keeps precise legacy rules until their hour is edited. Lower prices lower the base and preserve all other cell prices. Undo/redo includes the base. Overflow pastes clip at the sheet edge; cut only clears source cells actually pasted. Clicking a cell selects its price pill without enabling paint mode. Dynamic pricing is always visible; saved prices determine recommendations.

The calendar supports cumulative date selection and Shift-click ranges, including across months. Add change inherits the selected dates. Agenda actions use primary buttons.

Validation:
- 13 pricing/deposit JavaScript tests pass.
- Shared checkout policy feature tests cover percentage, fixed, inherited defaults, differing channel fees, several booking prices, storefront projections, normalization, round-trip persistence and invalid inputs.
- Existing deposit override and surface/commission regression suites pass (19 tests).
- Admin and marketplace production builds pass.
- Browser checks cover admin and provider, hourly rows, selected pill, lower base and undo/redo, edge paste/cut, shared deposit controls, invalid/red-field feedback, mobile layout and multiple-date transfer into the modal.
- Railway preview verification and fixture cleanup are recorded after deployment.
