# Beach atlas browser lab

This job tests a built ten-pilot release. Run from `pilots/atlas/` in a Linux cloud runner with Node 24 and the runner's Chrome.

```sh
npm ci --ignore-scripts --prefix bench
npm test --prefix bench
node bench/run.mjs dist report
```

The input is a standalone folder with `index.html`, `catalog.json`, all viewer dependencies and `scenes/`. Keep the output directory separate and use a fresh one per run. Upload the report directory even on failure. The job writes `index.md`, `measurements.json` and viewport PNGs, including failure captures when possible. CSS-pixel screenshots support visual review. They cannot prove visual equivalence.

Use `BENCH_CHROMIUM` for an absolute path to a dedicated Chromium binary if the cloud image has no Chrome channel. The report identifies the browser version and graphics renderer. The benchmark uses an isolated Playwright context and loopback HTTP origin. It needs no account or secrets.

## Coverage

- Cold desktop navigation to every pilot using the slugs in `../pilots.json`.
- Two trials by default on each profile for Mar Chiquita. Each trial includes cold navigation, a close-up camera movement, a warm visit in a fresh tab sharing the browser cache, then a search and in-page selection of Flamenco. The switch must retain the same document. This yields 21 measurements total. `BENCH_REPEATS` accepts 1–4 trials.
- Desktop uses 1365 × 768 CSS pixels, DPR 1, 50/10 Mbps and 20 ms latency. Phone uses 390 × 844 CSS pixels, DPR 2, touch input, 10/4 Mbps and 80 ms latency. Both run in Chromium with the same processor and SwiftShader software rendering.
- Functional checks cover pilot identity, live WebGL 2, the complete scene packet, a nonempty drawing buffer, viewer controls, camera activation, frame completion, app errors and HTTP failures. An aerial fallback fails the test. The harness limits each wait for a full frame to 28 seconds and stops scheduling new trials after eight minutes.

## How to read results

First visual and interactive use the viewer's `atlas-first-visual` and `atlas-interactive` marks relative to navigation start. Full uses `atlas-full-frame` from that same start. Switching measures the result click event timestamp to `atlas-switch-full`. Both full-frame timings require a completed WebGL fence during the interval. A GPU completion timestamp can precede physical display scanout.

The camera probe counts unique WebGL fences observed complete during 1.5 seconds from the close-up button click. It counts completed work observed during animation, so callbacks without a completed frame add nothing. A dash means the metric was not sampled.

Transfer sums same-origin Resource Timing `transferSize` for requests that start and finish within the measured interval, including the navigation. Sizes are decimal kB. Chrome estimates response headers, and a browser cache hit can report zero transfer. The JSON includes per-request encoded and decoded body sizes, target scene requests begun before switching, and later completions visible at the time of sampling. Text is served with Brotli quality 5. HTML bypasses cache. Other assets use immutable caching as in a versioned release. The server prepares all files in memory before navigation.

The report flags first visual ≥300 ms, interactive ≥700 ms, full detail ≥1,000 ms, switching ≥300 ms and completed frame rate below 60 fps. These are comparison targets. Functional failures set a nonzero exit code even if earlier samples were recorded. Budget misses remain visible without failing the job.

A cold context clears the browser's site cache. Process startup, OS file cache, production CDN behavior, TLS, cellular variability and physical phone CPU/GPU limits are outside the test. With two trials, compare individual runs and rerun outliers. Use physical devices before making launch claims.
