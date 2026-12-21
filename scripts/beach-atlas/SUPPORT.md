# Puerto Rico scene water-mask support

Run `support.py` from the atlas build directory after the reviewed rows, photo windows and elevation grids are available. The output uses meters in EPSG 6566. Each north-up unsigned byte grid has shape (576, 768), one pixel per meter. Pixel centers start 0.5 m east and 0.5 m south of the projected upper-left corner. Water is 1 and the remaining area is 0.

```sh
python -m pip install numpy pyproj pyshp "shapely>=2.1" rasterio
python support.py --rows build/rows.json --base build/final --cache cache
```

The command writes one array per slug to `build/final/support` and a separate `sources.json` with per-window diagnostics, bounds, source URLs and archive hashes. Keep these files in build storage. NumPy can load a single array with `np.load(path, allow_pickle=False)`. All output aligns with the 768 × 576 meter aerial window and the central DEM slice `[72:648,96:864]`.

## Method and limits

1. [NOAA CUSP](https://www.fisheries.noaa.gov/inport/item/60812) shoreline vectors for Puerto Rico come from [tile N15W070](https://nsde.ngs.noaa.gov/downloads/N15W070.zip). River and canal edges close estuaries. Lake and pond lines, groins, breakwaters, and jetties are excluded. Survey dates differ among shoreline segments.
2. [US Census 2025 TIGER/Line Area Water](https://www2.census.gov/geo/tiger/TIGER2025/AREAWATER/) codes H2051 and H2053 provide an independent coastal water polygon covering bays, estuaries and ocean. The Census Coastline line layer can bridge bays and was not used.
3. The script clips the projected NOAA lines to each scene, splits them at intersections, and creates polygons. It assigns opposite classes across shared shoreline edges. Census water polygons determine which side is water. This preserves smaller islands and curved shores where the Census polygons are coarse.
4. If the NOAA lines cannot form separate faces, the script uses Census water for the window. It uses a mixed result where open linework leaves a large face spanning both land and water. Each result records the method. A disagreement with Census can arise from differing survey times, coastal lagoons, or narrow inlets.
5. Treat these grids as supporting observations for missing DEM cells. Measured terrain takes precedence. Shoreline change, image registration, mangroves, seawalls and tidal reefs all create uncertainty. A dry flag alone does not verify dry land, public access, navigability or safety. Never infer an ocean depth from a binary mask.

In the December 21, 2026 batch, all 421 scene arrays passed the alignment and binary checks. Of those, 335 used NOAA shoreline geometry, 17 used a mixed result and 69 used Census. All 63 windows without a NOAA coastal line were already held for review. The maximum fraction of the scene lacking both a DEM measurement and mapped water support was 4.641% at Balneario Punta Salinas. These diagnostics measure coverage. They do not constitute a surveyed accuracy assessment.
