# Changelog

## [1.1.0] - 2026-12-10

- Trace IDs is now part of Tallyho. Click ID capture (GCLID, fbclid) into Gravity Forms hidden fields and HighLevel iframes, with the same settings, cookies and field names, under Settings → Tallyho. While the Trace IDs plugin is still active, Tallyho leaves click IDs to it and shows a notice to remove it.
- Spam check now runs at the end of `gform_after_submission` (priority 99) and re-reads the entry's stored status, so spam add-ons that mark entries from their own submission handlers are no longer counted as conversions. The marker is added when the confirmation renders (`gform_get_form_confirmation_filter`).
- Do Not Track is no longer honored; Global Privacy Control is. The settings page says so: "We do not respond to Do Not Track (DNT); we honor Global Privacy Control (GPC)." Tallyho reads GPC directly instead of through the shared `isTrackingOptOut()` helper, and the browser helper it prints for other tags is GPC only.
- Visitors sending Global Privacy Control get no click ID cookies (earlier ones are removed), blank click ID fields and untouched HighLevel iframes.
- New `meta_handled_by` field in the dataLayer push: `metatrac` when MetaTrac is active with a pixel ID, so GTM's Meta tags can leave form conversions to MetaTrac. The GTM import adds `DLV - meta_handled_by` and a `CE - tallyho_conversion (Meta)` trigger for Meta tags.
- On MetaTrac sites, Tallyho tells admins that it depends on MetaTrac to send form conversions to Meta. Settings → Tallyho has a Meta section that lists any forms MetaTrac isn't sending (Lead event off, or the form isn't in its selected forms) and links to MetaTrac's settings. Each form's LifeX Conversion Tracking section says whether MetaTrac sends that form.
- Requires PHP 8.1.

## [1.0.0] - 2026-10-17

- Pushes one `tallyho_conversion` dataLayer event per genuine Gravity Forms submission.
- Skips entries Gravity Forms marks as spam (Akismet, reCAPTCHA v3 scoring, CleanTalk when it marks spam).
- Honors Global Privacy Control and Do Not Track, server-side at submission and in the browser.
- Covers AJAX and non-AJAX on-page confirmations and redirect confirmations.
- Deduplicates on a site-scoped entry ID, also sent as `event_id` for Meta Pixel/CAPI and Google Ads.
- Per-form toggle and conversion name in Form Settings.
- Updates from GitHub Releases through the standard WordPress update screens.
