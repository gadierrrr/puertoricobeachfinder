"""Measure distances from PR site coordinates to NOAA CUSP marine shoreline.

Example: python check_shore.py input.json distances.json --zip N15W070.zip
Requires shapely >=2.1, pyshp >=2.3, pyproj >=3.4. The input is a JSON array of
{slug, lat, lon} entries. The longitude field may also be named lng.
"""
from __future__ import annotations
import argparse, hashlib, json, math
import urllib.request
from pathlib import Path
import shapefile
import shapely
from shapely.geometry import LineString, Point, shape
from pyproj import Transformer

URL="https://nsde.ngs.noaa.gov/downloads/N15W070.zip"
SNAPSHOT="e335d8414b4db24b38f34bff794858f499f56315bb3340a58d2987e984b8cf2b"
EXCLUDE=("Natural.Great Lake","Natural.River","Man-made.Canal","Groin.","Jetty.","Breakwater.")
def load_geometry(source: Path):
    to_utm = Transformer.from_crs(4269, 32619, always_xy=True)
    pieces, tags = [], []
    with shapefile.Reader(str(source)) as shp:
        for record in shp.iterShapeRecords():
            v=record.record
            if v.FIPS_ALPHA!="PR" or v.ATTRIBUTE.startswith(EXCLUDE):
                continue
            data=dict(attribute=v.ATTRIBUTE,source_date=v.SRC_DATE,accuracy=v.HOR_ACC,record=v.oid)
            for line in shapely.get_parts(shape(record.shape.__geo_interface__)):
                projected=shapely.transform(line, to_utm.transform, interleaved=False)
                coords=projected.coords
                for j in range(0,len(coords)-1,128):
                    pieces.append(LineString(coords[j:j+129]))
                    tags.append(data)
    if not pieces:
        raise ValueError("No Puerto Rico coastline features were found")
    return shapely.STRtree(pieces),tags

def measure(rows,source):
    tree,tags=load_geometry(source)
    to_utm=Transformer.from_crs(4326,32619,always_xy=True)
    data={}
    for row in rows:
        k=row["slug"]
        if not k or k in data:
            raise ValueError(f"Missing or duplicate slug {k!r}")
        lat=float(row["lat"])
        lon=float(row.get("lon",row.get("lng")))
        if not (17.5<=lat<18.9 and -68.1<=lon<-65.0):
            raise ValueError(f"Location outside the PR screening area for {k!r}")
        point=Point(to_utm.transform(lon,lat))
        i=tree.nearest(point)
        distance=point.distance(tree.geometries[i])
        if not math.isfinite(distance):
            raise ValueError(f"Invalid distance for {k!r}")
        data[k]=dict(lat=lat,lon=lon,shore_m=round(distance,1),segment=tags[i])
    return data

def main():
    cli=argparse.ArgumentParser(description=__doc__)
    cli.add_argument("input",type=Path)
    cli.add_argument("output",type=Path)
    cli.add_argument("--zip",type=Path,default=Path("N15W070.zip"))
    args=cli.parse_args()
    if not args.zip.is_file():
        with urllib.request.urlopen(URL,timeout=120) as handle:
            content=handle.read()
        if content[:2]!=b'PK':
            raise ValueError("NOAA download was not a ZIP archive")
        args.zip.write_bytes(content)
    sha=hashlib.sha256(args.zip.read_bytes()).hexdigest()
    data=measure(json.loads(args.input.read_text("utf-8")),args.zip)
    out=dict(source=URL,source_sha256=sha,same_file_as_2026_12_21=sha==SNAPSHOT,rows=data)
    args.output.write_text(json.dumps(out,ensure_ascii=False,indent=2)+"\n","utf-8")
    print(f"Measured {len(data)} rows with source hash {sha}")

if __name__=="__main__":
    main()
