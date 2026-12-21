# Puerto Rico Beach Finder · 3D release

> **Separate full rollout.** The first release is the [ten-beach SEO pilot](apex-seo.md). Its package has no pin updates. Keep the full archive and all pin commands out of that release.

The atlas is a static viewer and a repeatable public-data build. The two beach templates load no scene code until a visitor selects the link. The global switch is off by default. The generator has read-only repository access and no deployment, database or object-store credentials.

> **Historical review workflow.** Use the [Apex release candidate checklist](apex-release.md) for the final scoped package and pin command. The earlier 60-row proposal and template below are for audit and reproduction only.

## What the December 2026 snapshot represents

The public directory contains 421 published listings. The map also contains eight other records. The workflow reconciles IDs, slugs, coordinates, towns and names before indexing the 421. A change in membership or coordinates that invalidates this snapshot needs a new review. There is no forced relocation to the nearest beach.

| Review code | Listings | Interpretation |
| --- | ---: | --- |
| checked | 173 | A named source corroborates the location or beach sector. Some references are inventories and mapping compilations. |
| changed | 47 | The preview uses a proposed coordinate correction. |
| town | 13 | The municipality changes. The pin stays in place. |
| prior | 27 | A prior review supports the point. Fresh confirmation is incomplete. |
| review | 161 | Includes conflicting names, likely aliases, locations offshore and ambiguous approaches. |

The 60 database changes and references are in [the proposed batch](../config/beach-pins/2026-12.json). The source-locked [review table](../scripts/beach-atlas/review.json) maps slug to the original public UUID, latitude, longitude, municipality, review code and distance in metres from the proposed or retained pin to NOAA CUSP shoreline. Proximity does not establish identity. A park entrance, viewpoint or dock can be a valid site and a poor swimming or driving destination. No access, water depth or swimming safety is certified.

The [second pass](../scripts/beach-review/decisions.json) covers 198 initially withheld records and 17 related records. Among the first 198, it corroborates 19 existing positions and moves Dogman’s to the surf location. It proposes 25 aliases, separates 36 other features and leaves 117 sites unresolved. Four location decisions also have open description or access checks. Dogman’s is one of these. Keep it out of driving directions.

The exporter excludes unresolved entries, duplicate candidates, other feature types, ambiguous names and records awaiting page corrections. Its 222 candidates all start disabled. The review artifact includes aliases.json as a proposed search index. Keep the original records and URLs. An alias has no power to approve its primary. The ten enhanced scenes are built by a separate [pilot workflow](../.github/workflows/atlas-pilot.yml).

## Reproduce in cloud CI

[Beach atlas workflow](../.github/workflows/beach-atlas.yml) runs on the development branch for relevant files. It also supports workflow dispatch once installed on the default branch. Standard GitHub-hosted Ubuntu jobs run both PHP test suites, Python tests and syntax checks. Four geographic batches build independent rasters. Each worker deduplicates survey tiles within its batch and prunes the temporary survey downloads. The last job checks exact membership, coordinates, asset hashes and gate coverage, then builds the self-contained viewer and a review template.

Download the public-beach-catalog, `beach-atlas-<commit>` and review-template artifacts from the **same run** into a clean cloud workspace. The review files expire after seven days. Start any static HTTP server in the extracted review site on a private cloud preview. No service keys are necessary. Open the root or use a URL such as `index.html?beach=aviones-beach&lang=es`. The generated site is for evaluation only. It contains held locations and public source references. Do not install its entire directory on production.

All paths in the next example are relative to `scripts/beach-atlas`. In a cloud runner with the dependencies from the workflow, the equivalent unsharded build is as follows.

```sh
python3 public_catalog.py build/catalog.json
python3 release.py prepare build/catalog.json build/rows.json
env -u PYTHONPATH PYTHON=/usr/bin/python3 DEM_MAP="$PWD/build/rows.json" DEM_DIR="$PWD/build/dem" DEM_WORKERS=4 bash terrain/run.sh
python3 pipeline/images.py build/rows.json --workers 5 --out build/photos
python3 pipeline/scenes.py build/rows.json --out dist
python3 release.py stage build/catalog.json dist
python3 promote.py template build/catalog.json dist approvals.json
```

Use a new output path per run. The last command is only needed when regenerating the review template. The [independent coast checks](../scripts/beach-atlas/SUPPORT.md) are available separately. To remeasure the nearest marine line from the reviewed coordinates, run `python3 check_shore.py build/rows.json build/distances.json --zip cache/N15W070.zip` in the environment described there. The shoreline comparison is diagnostic. The renderer uses measured terrain and imagery for the water mask.

## Review, package and roll back

1. Inspect the location name, municipality, access type, terrain coverage, imagery, ocean edges, mobile views and any known duplicates. Inspect the sources, sample dates and source terms. The map includes places that share a beach. Keep any questionable row disabled. Check performance on target phones and networks and record cold and warm results separately.
2. Set only the approved field of individual approved rows in the review template to true. Preserve the rest of the record. Use the same source revision and artifacts for export. This is an offline packaging step in a cloud runner.
3. Run `python3 promote.py export build/catalog.json dist approvals.json pr-001 package-pr-001` with a fresh immutable release ID and output directory. Empty, held, stale or altered approvals fail. The package contains only approved scenes, a rebuilt viewer and a matching per-slug manifest. It excludes review notes, aliases on hold, previous pins and the correction batch.
4. Put the package's `public/3d/<release>/` subtree on the static origin and the matching `config/3d/<release>.json` outside the web root in the application. Preserve these directories across deployments. Serve correct MIME types for JS, JSON, WebP and PNG. Use immutable caching only on versioned release URLs, with Brotli or gzip on text. Keep the previous release until smoke tests pass. Check the approved URLs and the absence of links for held records in both site layouts and languages.
5. The data update is a separate operation. From the repository root `php scripts/apply-beach-pins.php --dry-run` checks the configured database. After separate authorization, the same tool with `--apply` makes a verified private backup, checks that each published beach still matches its expected identity and original values, then applies the batch atomically. It rejects mixed or stale states. Keep the exact batch for `--rollback`, which reverses just those pin fields. Repeating either operation is safe. Recheck any cached directory/map responses after a data change.
6. Follow the existing independent code review and production release process. Only an authorized live rollout sets BEACH_3D_RELEASE to the matching release and explicitly sets BEACH_3D_ROLLOUT to all and BEACH_3D_ENABLED to 1. A missing file or coordinate mismatch hides the link. Disable discovery immediately with BEACH_3D_ENABLED=0. To withdraw static content too, remove the affected version from the origin and purge its cache. The PHP switch alone cannot revoke bookmarked public URLs.

## Representation and limits

A scene spans 768 × 576 m in EPSG 6566 centered on the reviewed WGS84 point. The 1 m ground grid comes from an area-averaged [USGS survey](../scripts/beach-atlas/terrain/README.md) and uses alternate surveys when dry coverage in the visible area is insufficient. Terrain is bare earth. The red and green bytes of the 768 × 576 lossless ground PNG encode decimetres as ((red × 256 + green) − 1000) ÷ 10 m. Blue is a softened visualization mask. A large, level marine surface can support extending water to an adjacent survey void. Gaps and water fractions are recorded per scene. The shader adds reflections and motion to the photograph. This is not a bathymetric model. Shoreline dates differ, and lagoons may animate.

The 1920 × 1440 WebP is a 0.4 m output grid, encoded at quality 88 from [2018 NOAA / FEMA imagery](https://www.fisheries.noaa.gov/inport/item/54911) with [USDA NAIP coverage](https://www.fisheries.noaa.gov/inport/item/69789) where available. An output pixel size does not guarantee equivalent native detail everywhere. Each scene.json identifies its actual survey and aerial URLs and imagery dates. Incomplete DEMs or imagery fall back to a still image or a missing-data notice. No individually modeled vegetation, props or editorial stops are generated. Three.js r180 is vendored at build time with the MIT license and checked against pinned hashes.

The directory and viewer are shared. Each page requests only one scene. Search loads thumbnails lazily. WebGL 2 is required for 3D. The viewer records `atlas-full-frame` after its initial GPU fence, separate from DOM readiness. Measure navigation to that mark on a cold cache. Asset byte counts alone cannot establish a sub-second result.
