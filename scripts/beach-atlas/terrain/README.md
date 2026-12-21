# Puerto Rico scene elevations

Run in the cloud build directory on Linux with curl, Python 3, NumPy, pyproj and GDAL Python bindings. The processing does not require an API key, database access or a production host. The worker reads only the public pin coordinates and slugs.

```sh
# Debian installation of python3-gdal, python3-pyproj and python3-numpy
env -u PYTHONPATH PYTHON=/usr/bin/python3 bash terrain/run.sh
```

The default input is `inputs/map.json`, a JSON document containing a beaches array with slug, lat and lng. A list with lon instead of lng also works. Use absolute paths in `DEM_MAP` and `DEM_DIR` to select a different input or output folder. `DEM_WORKERS` defaults to six concurrent USGS tile downloads. The raw D24 tiles are cached until every requesting location is processed. To keep those tiles, omit `--prune` from the crop command. To rerun a different source snapshot, use separate scratch and output directories. The CLI skips previously built files if coordinates, slug and projection still match.

## Pipeline

1. `index.py` pages through the public USGS National Map S3 inventory for PR_PuertoRicoUSVI_D24 work units 1, 2, 3, 4 and 6, covering Vieques, Mona, Culebra, and the western and eastern mainland. The index is cached in the working folder.
2. `grids.py` projects each WGS84 coordinate to NAD83(2011) / Puerto Rico and Virgin Islands, EPSG 6566. It downloads every overlapping one-kilometer DEM tile only once per run. Missing source tiles are distinct from failed downloads.
3. `crop.py` checks byte length, projection and georeferencing, records a SHA-256 hash for each tile, and streams per-pin results. Each one-metre sample is an exact area-weighted average over the overlapping half-metre cells. Windows can span tiles. Cells with under 50% valid coverage remain NaN. No zero elevation is substituted for a missing value.
4. `fallback.py` looks up windows with no valid D24 data in two independent USGS surveys available through NOAA Digital Coast. It uses the 2018 half-metre DEM first, then the older one-metre DEM. It uses one dataset for an entire window. An alternate needs at least 100 square metres above 0.25 m elevation. Otherwise the window stays unfilled.
5. `verify.py` checks all outputs against the source pins and writes `coverage.json`. `test.py` checks fractional cell support and tile seams independently. A mixed-elevation classification does not validate a pin, ocean boundary or suitability for publication.

Each `build/dem/<slug>.npz` contains `z`, a north-up 720 by 960 float32 grid in metres, and `meta`, a scalar JSON string with center, projected outer bounds (west, south, east, north), coverage, source URLs and checksums. Column 0, row 0 is centered at offset (-479.5, +359.5) metres from the exact projected pin. Camera coordinates use north as negative local z. Elevation is referenced to the Puerto Rico Vertical Datum of 2002, EPSG 6641. Missing survey values are not depths. There is no derived underwater surface. Check for zero valid cells and hold those locations for review.

## Source records

- [USGS 3DEP PR_PuertoRicoUSVI_D24 via NOAA InPort 80279](https://www.fisheries.noaa.gov/inport/item/80279/full-list), 2023–2025 airborne lidar, bare earth, CC0 1.0.
- [USGS 2018 post-Maria via NOAA Digital Coast 9101](https://www.fisheries.noaa.gov/inport/item/60105/full-list), bare earth, PRVD02.
- [USGS Puerto Rico via NOAA Digital Coast 8654](https://www.fisheries.noaa.gov/inport/item/55314/full-list), older one-metre bare-earth DEM, PRVD02. The bulk catalog calls this 2015–2017, while InPort uses 2016–2017.

Keep generated rasters, downloads, STAC, indexes and logs outside Git. Distribute the software and generated site assets separately.
