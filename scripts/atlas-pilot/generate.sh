#!/usr/bin/env bash
# Start from a validated build/rows.json and corresponding build/dem/<slug>.npz.
set -euo pipefail
python3 lidar.py --rows build/rows.json --dem build/dem --cache inputs/lidar --out build/heights --ephemeral &
lidar_pid=$!
trap 'kill "$lidar_pid" 2>/dev/null || :' EXIT
python3 ../beach-atlas/pipeline/images.py build/rows.json --out build/photos --workers 4
python3 ../beach-atlas/pipeline/scenes.py build/rows.json --out build
python3 water.py --scenes build/scenes --out build/wet
cp build/wet/crash-boat-beach/ground.png build/scenes/crash-boat-beach/
python3 focus.py --rows build/rows.json --scenes build/scenes --out build/focus
python3 ngs.py --scenes build/scenes --focus build/focus --cache inputs
wait "$lidar_pid"
trap - EXIT
python3 detail.py --rows build/rows.json --heights build/heights --scenes build/scenes --out build/detail > build/detail-report.jsonl
python3 build.py
