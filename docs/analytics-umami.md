# Analytics integration (GA4)

Updated 2026-11-30. The filename is retained for existing links; Umami is no longer configured. `GA_MEASUREMENT_ID` enables the GA4 tag in the shared header. `window.bfTrack(name, props)` sends custom events to GA4 and also PostHog when present. Blocking analytics must never prevent site actions.

## Outcomes and supporting actions

| Event | Trigger | Interpretation |
| --- | --- | --- |
| `sign_up` | Successful verification creates a new email or Google user | New verified account, not a returning login |
| `generate_lead` | Advertising inquiry successfully stored | Inquiry, not a sale or revenue |
| `A3_directions_click` | Visitor opens beach directions | Intent to visit, not a confirmed arrival |
| `favorite_add` / `favorite_remove` | Successful favorite persistence | Saved/removed beach |
| `nearby_beaches_click` | Sticky mobile Nearby link | Navigation to alternatives |
| `visit_planner_click` | Practical planning links | Navigation to planning resources |
| `A1_list_to_detail_click` | Any link to a different beach page, recognised by URL | Which lists send people to beaches (`ui_source`) |
| `tours_cta_click` | "See tours" buttons on boat-access beaches | `ui_source` is `hero-tours` or `sticky-tours` |
| `nav_search` | Finished menu search (`search_term`, `results_count`) | `results_count` 0 means a missing beach or name |
| `google_photos_unavailable` | Photo viewer failed, or its button is hidden (`reason`) | `button_hidden` once per visit: monthly budget spent |
| `L2_list_sent` | Beach list emailed successfully | Email capture |

`sign_up`, `generate_lead`, `A3_directions_click`, `favorite_add`, `R2_referral_click` and `L2_list_sent` are key events in GA property 543500092 (the last two since December 17, 2026). On that date directions links on collection and guide cards also began counting, so `A3_directions_click` steps up from then. Signups and inquiries have no default monetary value and count once per event. Existing unrelated key events were preserved. The old `S1_signup_from_quiz` / `S2_signup_from_checkin` key events were removed in December 2026; the URL-based implementation is removed because it counted returning users as signups.

`inc/analytics.php` queues verified signups/inquiries in the session. The next shared-header page consumes them; the client additionally deduplicates the event ID within the tab. Reloads, duplicate inquiries, failed verification and honeypot responses do not create another outcome. IDs are used locally for deduplication and are not analytics properties. Only method/source/package/category context is permitted. Delivery remains subject to consent, blockers and browser/network availability; this is not a replacement for the database as the outcome system of record.

Favorite HTMX responses expose `X-Beach-Favorite: added|removed`. Only successful responses count; tracking does not inspect heart emoji. Other fetch-based favorite paths keep their existing success tracking. Both full and minimal footers load the wrapper.

## Traffic quality

- Nonproduction pages, webdriver sessions and explicit `bf_analytics_probe` / `design` test URLs set `traffic_type=internal` and `debug_mode=true` before GA config.
- GA already has an **active** Internal Traffic exclusion for `traffic_type` exactly `internal`; verified September 10. This existing filter excludes matching incoming events. It does not repair historical reports.
- Saved comparison **Organic Search baseline** matches Session default channel group exactly `Organic Search`. Apply it when evaluating search recovery separately from the Direct traffic anomaly. Existing Mobile and Direct comparisons remain available.
- No country-wide or blanket Direct-traffic exclusion was created. Server logs and GA geography alone do not prove that every such visitor is a bot.
- The configured GA page location removes token, code, state, redirect, email and ref query parameters and URL fragments. Campaign parameters remain available for attribution.
- Auth and advertising pages have their own content groups. Landing-page visits are not conversions.

## Validation

```bash
node --test scripts/test-analytics-events.js
# Disposable dev database only; creates and removes temporary verification fixtures:
php scripts/test-analytics-outcomes.php
php scripts/check-analytics-ga.php --urls=http://127.0.0.1:8083/,http://127.0.0.1:8083/login
```

The local inquiry flow was also checked end to end: successful persistence produces one event, reload/duplicate/honeypot produce none. Test submissions must use a disposable local DB with no admin recipients or live email delivery.

The GA health endpoint and HTML checks verify configuration/tag presence, not guaranteed ingestion. Do not create fake production signups or inquiries to inflate key-event counts. Internal filtering can prevent labelled probes from appearing in normal reports.

For server-side traffic triage, `scripts/traffic-log-summary.py` reads nginx combined logs and prints aggregate counts without client addresses or query strings. Non-asset requests include API calls and are not equivalent to GA sessions.

## Referral measurement

- `R1_referral_impression`: once per rendered tour element after at least 25%
  is visible, including cards inserted by HTMX. Internal probes do not write
  to the first-party impression ledger.
- `R2_referral_click`: primary/keyboard and middle-click activation. Right-click
  alone is not a referral. Delegated capture listeners also cover nested cards.
- `ui_source` replaces the ambiguous custom `source` property in `bfTrack`.
  `referral_campaign` replaces `campaign` on referral events. Neither describes
  the incoming acquisition source. Register event-scoped custom dimensions for
  the new parameters when using them in GA reports; historical events retain
  their old parameter names.
- The server redirect ledger excludes HEAD, known crawler/preview agents,
  prefetch/prerender requests, explicit probes, and missing destinations.
  API-generated Viator URLs remain unchanged byte-for-byte.
- Guide scroll tracking includes the live `article.guide-article` markup.
  Late-loading analytics initializes immediately; a PostHog context failure
  cannot prevent the GA listeners from initializing.

### Marking referral clicks as a key event

`R2_referral_click` is the site's booking-intent outcome and should be a GA4
key event so referral clicks appear in Advertising, Acquisition and landing-page
reports next to `sign_up` and `generate_lead`. Applied December 17, 2026, counted
once per session. The steps below are kept for reference.

1. In GA property 543500092 open **Admin → Data display → Key events** and
   choose **New key event**. Enter `R2_referral_click` exactly (event names are
   case-sensitive). If the event already appears under **Admin → Data display →
   Events**, toggling **Mark as key event** there is equivalent.
2. Set the counting method to **Once per session**. Visitors often open several
   tours in a row; per-session counting keeps one visit from inflating the
   number. Use the event count (not key events) when you need raw click volume.
3. Leave the default value empty. A click is not a booking and has no known
   commission; revenue comes from the Viator import at
   `/admin/referrals?tab=revenue`.
4. Do not mark `R1_referral_impression` as a key event. It is a viewability
   signal, not an outcome.
5. Register event-scoped custom dimensions for the parameters the click sends
   (`referral_campaign`, `provider`, `placement`, `page_type`, `page_slug`)
   if they are not already registered, so key-event reports can be broken
   down by placement and page.

Key-event marking applies from the time it is saved; GA does not reclassify
earlier events. Expect up to 24–48 hours before new key-event counts show in
standard reports. Record the date it was enabled here when it is done so later
comparisons account for the change.

### Page attribution in Viator reports

Manual Viator links (campaign target URL plus `pid`/`mcid`/`campaign`) send
`campaign=<campaign-slug>__<page_type>-<page_slug>`, for example
`viator-tours-san-juan__beach-condado-beach`, so Viator's Campaign report shows
which page drove the visit or booking. Without page context the value is the
bare campaign slug. The page part is lowercased and limited to letters, digits and hyphens;
the whole value is capped at 100 characters. API-generated product
URLs are still used byte-for-byte and keep the campaign value Viator assigned.
The revenue import keeps each page row separate and attributes it to the
campaign before `__`. Viator rows from before this change carry the bare slug.

Legacy guide CTAs (`affiliateCTA()` in `inc/affiliate.php`) now report the
canonical guide slug from the locale route table and the visitor's language,
instead of an empty slug and a hardcoded `en`. Pass a fourth `$context` argument
to override `page_type`, `page_slug`, `placement` or `locale`.

Client GA events, server redirects, Viator visitors, gross bookings, and paid
commission are different measures. Blockers, consent, repeated clicks, source
scope, provider attribution, reporting lag, and time zones can cause differences.
No historical GA backfill or provider-side booking adjustment is implied.

Additional regression checks (disposable dev DB):

```bash
php scripts/test-referral-tracking.php
php scripts/test-referral-reporting.php
```
