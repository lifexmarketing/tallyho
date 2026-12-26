# Tallyho Form Tracking

A WordPress plugin that pushes **one deduplicated dataLayer event per genuine Gravity Forms submission**, and optionally per embedded HighLevel form submission, so GTM can route it to GA4, Google Ads and Meta without confirmation page views or double counting. It also **captures ad click IDs** (GCLID, fbclid) into Gravity Forms hidden fields and HighLevel iframes, replacing the separate Trace IDs plugin.

- **Spam is excluded server-side.** Gravity Forms still shows a confirmation to entries it marks as spam (Akismet, reCAPTCHA v3 scoring, CleanTalk when it marks spam). This plugin checks the entry status before telling the browser anything, after other plugins' submission handlers have run (priority 99), and re-reads the stored status so spam add-ons that mark entries late are caught too.
- **Global Privacy Control is honored, always. Do Not Track is not.** GPC is checked on the submission request (server) and again in the browser. Opted-out visitors get no conversion push, no click ID cookies, blank click ID fields and untouched HighLevel iframes. There is no setting to turn this off. DNT is ignored on purpose: US state opt-out laws recognize GPC, not DNT. If a site's privacy policy describes how it responds to DNT (California's CalOPPA requires that disclosure), it should say the site does not respond to DNT and honors GPC.
- **Every confirmation type is covered:** AJAX on-page, non-AJAX on-page, and redirect to a thank-you page.
- **Cache-safe.** Nothing per-visitor is printed into page HTML. Conversion data travels only on the submission response (a POST, never page-cached).
- **One event, one ID.** The entry ID becomes `event_id` (`gf_<site key>_<entry id>`, where the site key is a short hash of the site's domain so IDs never collide across sites sharing a pixel), used for Meta Pixel/CAPI deduplication and Google Ads transaction IDs, and as a per-session guard so refreshes, back-button visits and duplicate listeners never fire twice.

## Requirements

- WordPress 6.0+, PHP 8.1+
- Gravity Forms 2.5+ (for the Form Settings section; not needed on sites that only track HighLevel forms)
- GTM installed on the site

## Install

1. Download `tallyho.zip` from the latest [release](https://github.com/lifexmarketing/tallyho/releases/latest) (not the "Source code" zip).
2. In WordPress, go to **Plugins → Add New → Upload Plugin**, upload the zip, and activate.
3. Updates then appear on the normal Plugins and Dashboard → Updates screens. "Enable auto-updates" works too.

### Moving a site from Trace IDs

Tallyho reads Trace IDs' saved settings and uses the same `tid_` cookies and Gravity Forms field names, so nothing needs reconfiguring and visitors' stored click IDs keep working.

1. Install and activate Tallyho. While Trace IDs is still active, Tallyho leaves click IDs to it and shows a notice.
2. Deactivate and delete Trace IDs. Tallyho takes over on the next page load.
3. Check **Settings → Tallyho** shows the expected click ID settings.

The plugin also defines the shared `window.isTrackingOptOut()` browser helper (GPC only) for other tags on the page, unless another plugin already has. Tallyho's own checks read GPC directly, so another plugin's copy of the helper that still checks DNT doesn't change what Tallyho does.

## Gravity Forms setup

Each form gets a **LifeX Conversion Tracking** section under **Form Settings**:

- **Push a conversion event when this form is submitted**: on by default. Turn it off for forms that aren't conversions (careers, support). GTM reports unmapped forms under the neutral `tallyho_form_submit` name, so they never count as leads unless you map them.
- **Conversion name**: optional GA4 event name, such as `estimate_form`. It travels with the form when the form is duplicated or the site is migrated, where form IDs can change.

Recommended: use **AJAX** with a **Text** confirmation where the client doesn't need a thank-you page. It's the cleanest path and avoids browser resubmission prompts on refresh.

## Click IDs

**Settings → Tallyho** (formerly Settings → Trace IDs):

- **GCLID** (on by default) and **fbclid** (off by default): when the landing page URL has the parameter, it's stored in a first-party `tid_<param>` cookie for the set number of days (90 by default).
- **Gravity Forms:** any hidden field whose **Allow field to be populated dynamically** parameter name matches gets the stored value. The browser fills it; the submission falls back to the cookie if the script didn't run. Fields always render empty in page HTML, so a cached page never hands one visitor's click ID to another.
- **HighLevel iframes** (off by default): appends stored click IDs to HighLevel iframe URLs, on HighLevel's domains or a white-label domain, including lazy-loaded and late-injected ones.
- **Gravity Forms maintenance:** buttons to add a click ID field to every form missing one, and to convert legacy HandL UTM Grabber fields.

## HighLevel forms

**Settings → Tallyho → HighLevel iframes → Form conversions** (off by default) pushes `tallyho_conversion` when an embedded HighLevel form is submitted. Forms are recognized by the iframe's `/widget/form/<id>` path, so white-label domains work without setup.

**Before turning it on, pause any GTM trigger that already counts these forms**, such as a confirmation page view, or they will count twice.

- **Event names:** list each form's ID (or link) and a GA4 event name, one per line. Give newsletter signups their own name, and keep their trigger off lead conversion tags. Unlisted forms are still tracked, under `tallyho_form_submit`.
- **Payload:** same fields as below, with `lx_source: 'highlevel'`, HighLevel's form ID as `form_id`, and `delivery` of `iframe` or `redirect`. HighLevel gives the page no submission ID, so Tallyho makes one up. It won't match an entry in HighLevel or deduplicate against events HighLevel sends itself.
- **Redirects:** the push is held for 1.5 seconds. If the form redirects in that time, the next page pushes it instead. The thank-you page must be on the same host as the form page (`www` and non-`www` count as different) and run Tallyho.
- **Spam:** Tallyho can't check these entries. It counts whatever HighLevel accepts.
- **Meta:** MetaTrac doesn't send HighLevel forms, so `meta_handled_by` is empty and GTM's Meta tags fire. If the form has its own Facebook pixel set in HighLevel, use one or the other.
- **Not covered:** calendars, surveys, and custom HTML forms that post to a HighLevel webhook.

HighLevel doesn't document the browser message this relies on. If HighLevel conversions stop on several sites at once, check whether HighLevel changed it.

## What gets pushed

```js
{
  event: 'tallyho_conversion',
  lx_source: 'gravityforms',
  form_id: '3',
  form_title: 'Request an Estimate',
  conversion_name: 'estimate_form',   // '' if not set on the form
  entry_id: '1542',
  event_id: 'gf_3f9a1c_1542',
  delivery: 'ajax',                   // 'ajax' | 'page' | 'redirect'
  meta_handled_by: ''                 // 'metatrac' when MetaTrac sends this conversion to Meta
}
```

**MetaTrac sites.** When MetaTrac is active with a pixel ID, it owns Meta: its Pixel and CAPI `Lead` (or Subscribe/Contact) events, with its own per-form choices. Tallyho then sets `meta_handled_by: 'metatrac'` so GTM's Meta tags skip the conversion and Meta doesn't count it twice. GA4 and Google Ads tags are unaffected.

That makes Tallyho depend on MetaTrac for Meta: a form MetaTrac isn't set to send (its Lead event is off, or the form isn't in its selected forms) won't reach Meta at all. Tallyho flags this for admins. **Settings → Tallyho** shows a Meta section listing any forms MetaTrac isn't sending, with a link to MetaTrac's settings, and each form's **LifeX Conversion Tracking** section says whether MetaTrac sends that form. Review MetaTrac's form settings whenever you add a form.

The site key (`3f9a1c` above) comes from the site's host name. If a site moves domains and you need IDs to stay stable, set it with:

```php
add_filter( 'tallyho_site_key', fn() => 'keystone' );
```

No form field values or personal data are pushed.

## GTM setup

1. Download `gtm/tallyho-gtm-import.json` from this repo. In GTM, go to **Admin → Import Container**, choose the file, pick a new or existing workspace, and choose **Merge → Rename conflicting tags, triggers, and variables**.
2. That adds:
   - Trigger **CE - tallyho_conversion**
   - Data Layer Variables for each field above
   - **LKP - form_id to conversion event**: map form IDs to event names for forms without a Conversion name. Replace the `999999` example row. Unmapped forms fall back to `tallyho_form_submit`, a neutral name that won't collide with GA4's own `form_submit` and won't count as a lead until you mark it.
   - **CJS - conversion event name**: the form's Conversion name if set, otherwise the lookup.
   - Trigger **CE - tallyho_conversion (Meta)**: the same event, except conversions MetaTrac already sends to Meta.
3. Add or repoint your tags to the trigger:
   - **GA4 Event**: Event Name `{{CJS - conversion event name}}`. Useful parameters: `form_id`, `form_title`, `event_id`.
   - **Meta Pixel** `Lead`: use the **CE - tallyho_conversion (Meta)** trigger, and pass `{{DLV - event_id}}` as the `eventID` so it deduplicates against CAPI. On MetaTrac sites this tag then stays quiet for form conversions.
   - **Google Ads Conversion**: Transaction ID `{{DLV - event_id}}`.
   - **Tags for one form only**, such as a Google Ads conversion for the estimate form: add a Custom Event trigger on `tallyho_conversion` where `{{DLV - form_id}}` equals the form's ID.
4. Remove or pause old confirmation page view triggers for the same forms, or you'll count twice.
5. Preview, test (below), publish.

## Testing a site

Add `?tallyho_debug=1` to any URL once. The browser console then logs every push and every skip with its reason (`Global Privacy Control`, `already sent`, and so on). `?tallyho_debug=0` turns it off. Debug state is stored in the browser only, so it is cache-safe.

1. **Genuine lead:** submit a test entry. Confirm one `tallyho_conversion` in GTM Preview and the GA4/Meta/Ads tags fire once.
2. **Refresh / back button:** reload the confirmation or go back to it. No second push.
3. **Spam:** submit with the name `akismet-guaranteed-spam` on an Akismet site. The entry lands in Spam and nothing is pushed.
4. **Privacy signal:** submit from a browser with Global Privacy Control on (Brave, Firefox setting, or an extension). Nothing is pushed.
5. **Redirect forms:** confirm the push happens on the thank-you page and the `tallyho_conv` cookie is gone afterwards.
6. **Click IDs:** open a page with `?gclid=test123`, then a form page. The click ID field should hold `test123`, and so should the entry. With GPC on, the `tid_gclid` cookie should disappear and the field should submit blank.
7. **MetaTrac sites:** in GTM Preview, the push should show `meta_handled_by: metatrac` and the Meta tag should not fire.
8. **HighLevel forms:** submit each form once. Expect one push with `lx_source: highlevel`, on the same page, or on the thank-you page if the form redirects.
9. **Cached sites:** run the cache-tracking-check skill on the form page and thank-you page after rollout.

## Notes and limits

- **Redirect confirmations need headers not yet sent.** If another plugin outputs content before Gravity Forms redirects, the cookie can't be set and that conversion is skipped. Debug mode won't see it, so test each redirect form once.
- **Payment forms** (Stripe Checkout, PayPal) that leave the site and come back: test them before relying on them. A slow return can exceed the 2 minute cookie, and Gravity Forms' handling of abandoned payments varies by add-on.
- **Redirects to another domain** won't carry the cookie. Keep thank-you pages on the same site (subdomains work only if `COOKIE_DOMAIN` covers them).
- **Redirect cookie lifetime** is 2 minutes, readable by JavaScript on purpose, `SameSite=Lax`, `Secure` on HTTPS. It holds the form ID, entry ID, conversion name, form title and `meta_handled_by`, never field values.
- **Script delay plugins.** The plugin excludes its script from WP Rocket's "Delay JavaScript execution" automatically. For FlyingPress, LiteSpeed, Perfmatters and similar, add `tallyho` and `isTrackingOptOut` to their delay exclusions (`tallyho` also covers the click ID script). Exclude GTM itself too, or the dataLayer event waits until the visitor interacts. AJAX confirmations are detected even if jQuery is delayed.
- **Non-AJAX refresh.** Refreshing a non-AJAX confirmation makes the browser offer to resubmit. If the visitor accepts and Gravity Forms creates a new entry, that is a new entry ID and counts as a new submission.
- **Opted-out visitors** still submit normally. Only the conversion push is suppressed. Expect attributed conversions to dip slightly after rollout. That's the policy working, not a tracking bug.

## Developer hooks

```php
// Final say on whether a submission pushes a conversion.
add_filter( 'tallyho_should_track', function ( $track, $form, $entry ) { return $track; }, 10, 3 );

// Adjust the payload, or return a non-array to skip it.
add_filter( 'tallyho_payload', function ( $payload, $form, $entry ) { return $payload; }, 10, 3 );

// Which plugin sends form conversions to Meta ('metatrac' when MetaTrac has a pixel ID, else '').
add_filter( 'tallyho_meta_handled_by', function ( $handler ) { return $handler; } );
```

In the browser, `window.tallyho.push({...})` uses the same guard and opt-out check, for other LifeX integrations.

## Releasing a new version

**One-time repo setup (do this before the first release):** every site installs whatever zip a release publishes, so protect it.

1. **Settings → Rules → Rulesets:** add a tag ruleset for `v*` that restricts creation, update and deletion to admins.
2. **Settings → Environments → release:** add yourself (and anyone else who should approve) as required reviewers. The release job waits for approval before publishing.
3. Protect `main` so changes arrive by pull request.

The workflow also refuses to release a tag that isn't on `main`, and third-party actions are pinned to commit SHAs.

**Each release:**


1. Update `Version:` in the plugin header **and** `TALLYHO_VERSION` in `tallyho.php`.
2. Add a `## [x.y.z]` section to `CHANGELOG.md`.
3. Commit to `main`, then tag and push:
   ```bash
   git tag v1.0.1 && git push origin v1.0.1
   ```
4. The **Release** workflow lints, runs the tests, checks the version numbers match the tag, builds `tallyho.zip`, and publishes the GitHub release.
5. Sites see the update within about 6 hours, or right away after **Dashboard → Updates → Check again**.

Draft and pre-release releases are ignored by sites, so you can stage a release as a pre-release first and test it by uploading the zip manually.

## License

GPL-3.0-or-later (see LICENSE)
