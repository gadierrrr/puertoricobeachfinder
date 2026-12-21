#!/usr/bin/env bash
# Cloud Linux, curl, Python 3 with osgeo.gdal, numpy and pyproj.
# Optionally set DEM_MAP, DEM_DIR, DEM_WORKERS (1 to 6) and PYTHON.
set -euo pipefail
here="$(cd "$(dirname "$0")" && pwd)"
cd "$here"
python="${PYTHON:-/usr/bin/python3}"
export OPENBLAS_NUM_THREADS=1
if [[ ! -s index.json ]]; then "$python" index.py; fi
"$python" test.py
"$python" -u grids.py > download.log 2>&1 &
dl_pid=$!
trap 'kill "$dl_pid" 2>/dev/null || :' EXIT
"$python" -u crop.py --follow --prune > crop.log 2>&1
wait "$dl_pid"
trap - EXIT
"$python" fallback.py
"$python" verify.py
