"""Produce a static, versionable review site. No credentials, DB access or deployment."""
import argparse, hashlib, json, shutil, sys
from pathlib import Path
import numpy as np
ROOT=Path(__file__).resolve().parent
sys.path.insert(0,str(ROOT.parent/'beach-atlas'))
import release,runtime
def read(path):return json.loads(path.read_bytes())
def compact(obj):
    return json.dumps(obj,ensure_ascii=False,allow_nan=False,separators=(',',':')).replace('<','\\u003c')
def digest(data):return hashlib.sha256(data).hexdigest()

def assemble(work,dist,vendor):
    if dist.exists() and any(dist.iterdir()):raise SystemExit('Use an empty staging directory')
    shutil.copytree(ROOT/'view',dist,dirs_exist_ok=True)
    if vendor:
        (dist/'vendor').mkdir()
        for f,(_,sha) in runtime.THREE_FILES.items():
            data=(vendor/f).read_bytes()
            runtime._verify(f,data,sha)
            (dist/'vendor'/f).write_bytes(data)
    else:runtime._vendor(dist/'vendor')
    report={r['slug']:r for r in map(json.loads,(work/'detail-report.jsonl').read_text().splitlines())}
    catalog=[]
    pilots=read(ROOT/'pilots.json')
    if not len(pilots)==len(set(pilots))==10:raise ValueError('Pilot count')
    for slug in pilots:
        src=work/'scenes'/slug
        dest=dist/'scenes'/slug; dest.mkdir(parents=True)
        meta=read(src/'scene.json');focus=read(work/'focus'/slug/'focus.json')
        with np.load(work/'heights'/(slug+'.npz'),allow_pickle=False) as h:lidar=json.loads(str(h['meta']))
        if meta['mode']!='3d' or meta['status']!='checked' or slug!=meta['slug'] or slug!=lidar['slug']:
            raise ValueError('Unverified pilot '+slug)
        x,y=lidar['center_x'],lidar['center_y']
        if abs(x-meta['bounds'][0]-384)>.1 or abs(y-meta['bounds'][1]-288)>.1:raise ValueError('Lidar misregistration')
        fpath=work/'focus'/slug/'focus.webp'
        chunks={'aerial.webp':(src/'aerial.webp').read_bytes(),'ground.png':(src/'ground.png').read_bytes(),
                'focus.webp':fpath.read_bytes() if focus['resolution'] else b'',
                'detail.bin':(work/'detail'/slug/'detail.bin').read_bytes()}
        if focus['resolution'] and (abs(x+focus['window'][0]-120-focus['bounds'][0])>.1 or
                                   abs(y-focus['window'][1]-96-focus['bounds'][1])>.1):
            raise ValueError('Mismatched detail crop')
        if len(chunks['detail.bin'])!=report[slug]['detail_bytes']:raise ValueError('Stale detail report')
        for key in ('aerial.webp','ground.png'):
            if key=='ground.png' and slug=='crash-boat-beach':
                meta['animation_mask']='Manual visual shoreline and dock correction on 2018 aerial, heights unchanged'
            elif digest(chunks[key])!=meta['hashes'][key]:raise ValueError(key)
        raw=b''.join(chunks.values())
        packet=digest(raw)[:16]+'.bin'
        (dest/packet).write_bytes(raw)
        shutil.copyfile(src/'thumb.webp',dest/'thumb.webp')
        meta.update(focus=focus,detail=report[slug],lidar=lidar,packet=packet,bytes=len(raw),
                    hashes={k:digest(v) for k,v in chunks.items() if v},lengths=list(map(len,chunks.values())),
                    packet_sha256=digest(raw),order=list(chunks),pilot=True)
        (dest/'scene.json').write_text(compact(meta))
        row={k:meta[k] for k in ['slug','name','mode','status','municipality','water','lat','lon','packet','lengths','bytes']}
        row['focus']={k:focus[k] for k in ['x','z','heading','window']}
        catalog.append(row)
        print(slug,len(raw),report[slug]['crowns'],report[slug]['roof_sections'])
    (dist/'catalog.json').write_text(compact(catalog))
    index=dist/'index.html'
    index.write_text(index.read_text().replace('/*CATALOG*/[]',compact(catalog)))
if __name__=='__main__':
    p=argparse.ArgumentParser()
    p.add_argument('--prepare',type=Path)
    p.add_argument('--work',type=Path,default=Path('build'))
    p.add_argument('--out',type=Path,default=Path('dist'))
    p.add_argument('--vendor',type=Path)
    args=p.parse_args()
    if args.prepare:
        items={r['slug']:r for r in release.prepare(args.prepare)}
        release.write(args.work/'rows.json',[items[s] for s in read(ROOT/'pilots.json')])
    else:assemble(args.work,args.out,args.vendor)
