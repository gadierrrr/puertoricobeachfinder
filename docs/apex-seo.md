# Apex SEO pilot

Launch scope is **ten beaches, twenty existing English and Spanish URLs, zero pin updates**. The public URL inventory and cohort list are versioned. Search data and production credentials stay outside this repository. This is a review candidate. No workflow here deploys, changes a flag, merges a PR, or writes to a live database.

## What the visitor gets

The beach article, photography, directions, language links, title, canonical and structured data stay on the existing PHP page. The server decides eligibility once before rendering the shared head. Eligible pages receive a small, scoped style and a deferred script with a CSP nonce. Each layout places one ordinary link over the hero. It opens a native dialog on activation, or if a shared URL ends in `#3d`. Only then does the same-origin viewer request a scene. Closing it releases the iframe and returns focus to the guide. Without dialog support the link opens the standalone viewer. Without JavaScript the article is still readable, but interactive 3D needs JavaScript.

The viewer has both a noindex meta directive and a noindex response header in the scoped Nginx block. Search robots can read these directives. The application sitemap contains guide URLs, never viewer files or fragments. The 3D header also permits same-origin framing only. Keep all changes confined to the versioned 3D location.

## Prepare and review in the cloud

The **Apex SEO pilot** workflow on the development branch reads only the public catalog, sitemap, robots and a fixed GitHub Actions archive. It checks the SHA-256 before extraction and rechecks the selected scene packets, their components, bundled viewer runtime and coordinates. The release key uses characters 13–24 of the commit digest so it is separate from the full candidate.

- The public URL check protects the 1,082 existing addresses including 858 beach routes. It permits additions and checks bilingual pairing, crawl rules and beach images. Any deliberate removal needs an explicit review of the inventory.
- The PHP fixture exercises both live templates in a disposable database with generated copy. It compares 80 pairs, with the pilot flag off and on. Browser tests check the launch and return path, controls, mobile targets, no-script HTML, direct links and zero 3D requests until intent. The Nginx check runs on loopback. Software-rendered timings are diagnostic only.
- The successful run publishes `seo-pilot-<commit>` with one immutable tar and its checksum. Review `seo-evidence-<commit>` for the URL, PHP, delivery, guide and rendering checks. Keep the accepted pilot archive in approved cloud storage before the Actions retention period ends. The source archive is from run 50896310561. If unavailable, recover the exact authenticated archive or review and pin a fresh candidate and checksum. Never waive the digest check.
- For a standalone rehearsal, repeat the workflow commands in a clean cloud checkout. Use a separate empty output directory for each build. Never serve the checkout or the fixture tree as a public preview.

## Approval and rollback

Before approving activation, save a private Search Console Web baseline, review unresolved indexing alerts and compare the selected pilot and control traffic. Check actual mobile performance and visual quality on the approved preview. Confirm the URL inventory against production, and ensure the previous release and flag settings are recoverable. Production access, independent PR review and release-owner approval are separate from a passing build.

1. Once authorized, use the repository's reviewed PR release process. Keep discovery off while staging. Confirm the reviewed revision, main CI and exact pilot tar digest against the run summary. Verify the extracted SHA256SUMS in an empty directory.
2. Install only the versioned public scene tree under the static web root and the corresponding single approval JSON outside the web root. The pilot cohort JSON ships with the source. No database changes or pin imports belong to this rollout. Validate and reload the reviewed Nginx configuration through the authorized release process.
3. Select the exact pilot key in `BEACH_3D_RELEASE` with `BEACH_3D_ROLLOUT=pilot`. Discovery stays off unless `BEACH_3D_ENABLED=1` is explicitly set. A missing manifest, an expanded manifest, unknown rollout, unpublished row, missing runtime or scene files, a non-beach classification or a moved pin suppresses the affected launch. The separate `all` setting is outside pilot approval.
4. After activation approval, enable the flag, refresh the PHP environment, invalidate stale HTML for the affected pages and check both languages at the edge. Verify a pilot, a control and a protected guide. Expect a 200, the original canonical and reciprocal languages, unchanged photography and copy, no premature scene requests, a usable Back action and noindex on the viewer only.
5. Roll back immediately for indexing errors, broken guides, early scene loads, blocked navigation or major mobile regressions. Set `BEACH_3D_ENABLED=0`, refresh the PHP environment, invalidate affected HTML and verify the links and bridge are gone. Restore the previous revision or static routing if needed. The discovery flag does not revoke public access to previously published static files.

## Private measurement

The pilot and control arrays in `config/3d/seo-pilot.json` are ordered by municipality pairs. This is a geographic comparison. Check traffic, query mix, device mix and seasonality before drawing conclusions. Keep any actual Search Console page paths selected by traffic and metrics private.

Use matching 28-day windows of complete Web data from the same property and filters. Exclude the activation day. Recheck both language groups, leaders and mobile performance at days 1, 7 and 28. A missing row stays unknown. After the reporting delay, run the comparison on the authorized private cloud reporting host, outside Actions.

```sh
python3 scripts/atlas-seo/measure.py \
  --before "$PRIVATE/before" --before-start "$BEFORE_FIRST_DAY" \
  --after "$PRIVATE/after" --after-start "$AFTER_FIRST_DAY" \
  > "$PRIVATE/seo-comparison.json"
```

Supply a `by-page.json` from the existing GSC workflow or a Pages.csv export in each directory. Optional `totals.json` comes from a separate query without dimensions. Dates use YYYY-MM-DD and describe the data, not the download date. Use repeated `--protect` arguments to add priority paths, including non-beach pages, to the ten leading baseline beach paths. Check `rows_by_host`, `host_warning` and `additional_hosts` for hostname changes. The report keeps www and bare-domain rows separate.

The bridge uses the existing `bfTrack` integration for apex_open, apex_ready, apex_full, apex_change, apex_fallback, apex_timeout and apex_close. It accepts only events from the active iframe and known slugs. Track the time to controls and full frame separately from page loading. Check event delivery in the authorized analytics environment. Do not expand if coverage is incomplete or a decline is unexplained. Inspect changes in impressions, clicks, CTR and position for each language and season before crediting the pilot with growth.
