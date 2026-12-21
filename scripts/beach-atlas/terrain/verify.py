"""Check grid shape, provenance, alignment and useful land coverage. No correction to any public pin."""
from collections import Counter
from pathlib import Path
import argparse, json, numpy as np
from grids import catalog,coords,out,here,tiles,need

def verify(partial=False):
    rows=[];source_urls={}
    by_slug={b['slug']:b for b in catalog}
    assert len(by_slug)==len(catalog)
    radius=np.hypot(np.arange(720,dtype='float32')[:,None]-359.5,np.arange(960,dtype='float32')-479.5)
    for slug,b in by_slug.items():
        src=out/(slug+'.npz')
        if not src.is_file():
            if partial:continue
            raise FileNotFoundError(src)
        with np.load(src,allow_pickle=False) as item:
            m=json.loads(str(item['meta'])); z=item['z']
        assert m['slug']==slug and m['epsg']==6566 and m['resolution_m']==1 and m['north_up']
        assert z.shape==(720,960) and z.dtype==np.float32 and not np.isinf(z).any()
        x,y=coords(b);np.testing.assert_allclose(m['bounds'],[x-480,y-360,x+480,y+360],rtol=0,atol=1.e-5)
        assert m['lat']==b['lat'] and m['lng']==b['lng']
        assert m['center_x']==x and m['center_y']==y
        assert len(m['sources'])==len(m['source_details'])
        for url,details in zip(m['sources'],m['source_details']):
            assert url.startswith('https://') and len(details['sha256'])==64
            assert source_urls.setdefault(url,details['sha256'])==details['sha256']
        if m['source']=='USGS 3DEP PR_PuertoRicoUSVI_D24':
            assert m['sources']==[tiles[p]['url'] for p in need(b) if p in tiles]
        finite=np.isfinite(z)
        assert m['valid_pixels']==int(finite.sum()) and m['valid_fraction']==float(finite.mean())
        if m['valid_pixels']:
            assert m['sources'] and -200<float(np.nanmin(z))<=float(np.nanmax(z))<4000
            assert float(np.nanmin(z))==m['min_m'] and float(np.nanmax(z))==m['max_m']
        else:assert m['min_m']==m['max_m']==None and np.isnan(z).all()
        dry=z>.25
        low=z<=.05
        def closest(mask):return round(float(radius[mask].min()),1) if mask.any() else None
        category='no-data' if not m['valid_pixels'] else 'no-land' if not dry.any() else 'no-low-ground' if not low.any() else 'mixed'
        rows.append(dict(slug=slug,category=category,source=m['source'],valid_pixels=m['valid_pixels'],valid_fraction=m['valid_fraction'],min_m=m['min_m'],max_m=m['max_m'],nearest_dry_m=closest(dry),nearest_low_m=closest(low),tile_count=len(m['sources'])))
    summary=dict(total=len(catalog),processed=len(rows),categories=dict(Counter(r['category'] for r in rows)),sources_with_values=dict(Counter(r['source'] for r in rows if r['valid_pixels'])),unique_tiles=len(source_urls))
    print(json.dumps(summary))
    report=here/('coverage-partial.json' if partial else 'coverage.json')
    report.write_text(json.dumps(dict(summary=summary,locations=rows),ensure_ascii=False,allow_nan=False,indent=2))
if __name__=='__main__':
    parser=argparse.ArgumentParser()
    parser.add_argument('--partial',action='store_true')
    verify(parser.parse_args().partial)
