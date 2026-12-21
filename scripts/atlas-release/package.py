"""Assemble a new immutable, disabled release from pinned offline GIS inputs."""
import argparse
from collections import Counter, defaultdict
from io import BytesIO
import json
import math
from pathlib import Path
import re
import struct
import sys
from tempfile import TemporaryDirectory
from urllib.parse import urlsplit

from PIL import Image

ROOT = Path(__file__).resolve().parent
sys.path.insert(0, str(ROOT.parent/'beach-atlas'))
import release
import promote
from promote import digest, read, check_path

ORDER = ('aerial.webp','ground.png','focus.webp','detail.bin')
ID = ('id','slug','name','lat','lon','municipality')
VIEW = ('app.js','detail.js','engine.js','guides.js','index.html','mark.svg','ocean.js','sea.js','style.css')
POSTERS = {'start-wide.webp':(1280,720),'start-tall.webp':(414,896)}
MASKS = {'crash-boat-beach','pozo-teodoro','pocita-de-la-princes-beach'}
LIDAR = 'https://noaa-nos-coastal-lidar-pds.s3.amazonaws.com/'
PHOTO = 'https://coastalimagery.blob.core.windows.net/digitalcoast/'


def require(ok, msg):
    if not ok:
        raise ValueError(msg)


def fields(record, keys):
    return {k:record[k] for k in keys}


def subset(record, keys):
    return {k:record[k] for k in keys.split() if k in record}


def indexed(items):
    result = {r['slug']:r for r in items}
    require(len(result)==len(items),'Duplicate slugs')
    return result


def safe(url):
    parts = urlsplit(url)
    return (parts.scheme=='https' and parts.hostname and not parts.username and not parts.password
            and not re.search(r'[\x00-\x20]|(?:sig|token|secret|auth|key)=',url,re.I))


def locked(catalog, base):
    # Validate the complete input and the old, more limited review gate first.
    # Never treat a successful render or a flag in that gate as new clearance.
    files, candidates = promote.inspect(catalog,base)
    orig = indexed(read(catalog))
    rows = indexed(release.prepare(catalog))
    vetted = indexed(read(release.BATCH))
    corrected = indexed(read(ROOT/'corrections.json'))
    evidence = read(ROOT/'sources.json')
    require(all(safe(u) for u in evidence),'Invalid source reference')
    decisions = indexed(read(ROOT/'west.json')+read(ROOT/'east.json'))
    require(decisions.keys()==rows.keys() and len(rows)==421 and len(orig)==429,
            'The complete directory must be reviewed again')
    require({s for s,d in decisions.items() if d.get('relocated')}==set(corrected),'Correction mismatch')
    aliases = defaultdict(list)
    selected = {}
    for s,d in decisions.items():
        r=rows[s]
        action=d['disposition']
        require(action in ('include','alias','separate','exclude') and d['reason'].strip() and d['evidence']
                and all(type(i) is int and 0<=i<len(evidence) for i in d['evidence']), 'Unresolved decision '+s)
        if s in corrected:
            c=corrected[s]
            before={'lat':orig[s]['lat'],'lng':orig[s]['lon'],'municipality':orig[s]['municipality']}
            require(c['before']==before and c['id']==orig[s]['id'] and c['reason']==d['reason']
                    and c['sources']==[evidence[i] for i in d['evidence']], 'Stale relocation '+s)
            a=c['after']
            r.update(lat=a['lat'],lon=a['lng'],municipality=a['municipality'])
            vetted[s]=c
        require(fields(d,ID)==fields(r,ID), 'Identity or position drift '+s)
        if action=='alias':
            p=d['primary']
            require(p in decisions and decisions[p]['disposition']=='include','Alias chain or hidden target '+s)
            aliases[p].append(r['name'])
        else:
            require(d['primary'] is None,'Unexpected alias '+s)
        if action!='include':
            require(s not in corrected and 'baseline' not in d,'Inactive scene in package '+s)
            continue
        scene=read(base/'scenes'/s/'scene.json')
        signature=digest(''.join(scene['hashes'][k] for k in ('aerial.webp','ground.png','thumb.webp')).encode())
        require(d['baseline']==signature,'Changed review imagery or terrain '+s)
        if s not in candidates:
            require(d.get('display') and d['display'].get('en') and d['display'].get('es')
                    and any(not evidence[i].startswith(PHOTO) for i in d['evidence']),
                    'Additional identity and copy check required '+s)
        if s in vetted:
            require(vetted[s]['after']==dict(lat=r['lat'],lng=r['lon'],municipality=r['municipality']),
                    'Unmatched pin '+s)
        selected[s]=d
    require('mar-chiquita' in selected,'Default scene missing')
    return files, selected, aliases, [vetted[s] for s in sorted(selected) if s in vetted], decisions


def blob(path):
    check_path(path)
    require(path.is_file() and path.stat().st_size>0,'Missing asset '+str(path))
    return path.read_bytes()


def image(raw, size, fmt):
    with Image.open(BytesIO(raw)) as img:
        require(img.size==size and img.format==fmt and img.getexif().get(274,1)==1,'Invalid raster or orientation')
        img.load()


def close(a,b):
    return len(a)==len(b) and all(abs(x-y)<.01 for x,y in zip(a,b))


def parts(path):
    info=read(path/'scene.json')
    require(re.fullmatch(r'[0-9a-f]{16}\.bin',info['packet']) and info['order']==list(ORDER),
            'Unexpected pilot packet')
    raw=blob(path/info['packet'])
    require(digest(raw)==info['packet_sha256'] and len(raw)==info['bytes']==sum(info['lengths'])
            and info['packet']==digest(raw)[:16]+'.bin','Bad pilot packet')
    data={}
    start=0
    for k,n in zip(ORDER,info['lengths'],strict=True):
        require(type(n) is int and n>0,'Invalid component size')
        data[k]=raw[start:start+n]
        require(digest(data[k])==info['hashes'][k],'Pilot component mismatch '+k)
        start+=n
    return info,data


def geometry(data, detail):
    magic,trees,roofs,runs=struct.unpack_from('<4sIII',data)
    require(magic==b'BFD1' and (trees,roofs,runs)==(detail['crowns'],detail['roof_sections'],2*detail['lagoon_runs'])
            and len(data)==detail['detail_bytes']==16+trees*8+roofs*14+runs*4,'Geometry count mismatch')
    for start,stop,fmt in [(16,16+trees*8,'<HHhBB'),(16+trees*8,16+trees*8+roofs*14,'<HHhhHHh')]:
        for x,y,*_ in struct.iter_unpack(fmt,data[start:stop]):
            require(x<=3072 and y<=2304,'Geometry outside scene')
    last=0
    for offset,end in struct.iter_unpack('<II',data[16+trees*8+roofs*14:]):
        require(last<=offset<end<=110592,'Bad lagoon mask')
        last=end


def survey(info, data, decision):
    s=decision['slug']
    require(fields(info,ID)==fields(decision,ID) and info['mode']=='3d' and info['water']
            and info['photo_coverage']>=.9999 and info['extent_m']==[768,576]
            and info['crs']==6566 and info['vertical_epsg']==6641,'Unmatched terrain or identity '+s)
    require(all(safe(t['url']) and t['url'].startswith(PHOTO) for t in info['imagery'])
            and len({t['date'][:4] for t in info['imagery']})==1, 'Mixed or unexpected imagery '+s)
    if decision.get('require_replacement'):
        require(info.get('replacement')==decision['require_replacement']=='ngs'
                and all('PuertoRico_RGBN_2019' in t['url'] for t in info['imagery']), 'Missing replacement '+s)
    if decision.get('relocated'):
        expected={'balneario-tres-hermanos':'naip', 'balneario-punta-guilarte':'ngs',
                  'playa-del-pueblo':'ngs', 'playa-pozuelo-guayama':'ngs',
                  'punta-bandera-luquillo-pr':'ngs'}.get(s)
        if expected:
            require(info.get('replacement')==expected,'Unexpected replacement source '+s)
        else:
            require(all('PuertoRico_2018_8633/' in t['url'] for t in info['imagery']),'Unexpected vintage '+s)
    image(data['aerial.webp'],(1920,1440),'WEBP')
    image(data['ground.png'],(768,576),'PNG')
    lidar=info['lidar']
    detail=info['detail']
    require(lidar['slug']==detail['slug']==s and close(lidar['bounds'],info['bounds'])
            and lidar['vertical_epsg']==6641 and lidar['epsg']==6566
            and lidar['catalog'].startswith(LIDAR),'Misaligned lidar '+s)
    if lidar.get('available',True):
        require(lidar['license']=='CC-BY-1.0' and lidar['license_url']=='https://creativecommons.org/licenses/by/1.0/'
                and lidar['returns']>0 and lidar['sources'],'Missing survey attribution '+s)
    else:
        require(not (detail['crowns'] or detail['roof_sections']), 'Geometry without returns '+s)
    geometry(data['detail.bin'],detail)
    f=info['focus']
    u,v,w,h=f['window']
    require(all(math.isfinite(f[k]) for k in ('x','z','heading')) and abs(f['x'])<=384 and abs(f['z'])<=288,
            'Camera outside scene '+s)
    if f['resolution']:
        west,south,east,north=info['bounds']
        cx,cy=(west+east)/2+u,(south+north)/2-v
        require([w,h]==[240,192] and close(f['bounds'],[cx-w/2,cy-h/2,cx+w/2,cy+h/2])
                and f['resolution'] in (.125,.25) and f['coverage']>=.999 and f['sources']
                and all(t['url'].startswith(PHOTO) and t['date'][:4]==info['imagery'][0]['date'][:4]
                        for t in f['sources']),'Unregistered close-up '+s)
        image(data['focus.webp'],(round(w/f['resolution']),round(h/f['resolution'])),'WEBP')
    else:
        require((w,h)==(0,0) and not data['focus.webp'],'Missing detail fallback '+s)
    result=promote.public_record(info)
    require(all(safe(url) and url.startswith(('https://prd-tnm.s3.amazonaws.com/',LIDAR)) for url in result['terrain_files']),
            'Unknown terrain provenance '+s)
    result.update(subset(info,'animation_mask imagery_metadata_url'))
    result['focus']=subset(f,'x z heading window bounds resolution coverage nearest_filled_pixels')
    result['focus']['sources']=[fields(t,('url','date','pixels','sample_m')) for t in f['sources']]
    result['detail']=subset(detail,'crowns palm_forms roof_sections height_source estimated dry_lidar_fraction lagoon_runs')
    result['lidar']=subset(lidar,'source attribution license license_url catalog epsg vertical_epsg returns method')
    result['lidar'].update(available=lidar.get('available',True),missing_tiles=sorted(lidar.get('missing_tiles',{})))
    result['lidar']['sources']=[]
    for t in lidar['sources']:
        require(safe(t['url']) and t['url'].startswith(LIDAR),'Invalid source tile')
        result['lidar']['sources'].append(fields(t,('key','url','sha256','start','end')))
    if 'display' in decision:
        display=decision['display']
        result['name']=display['name']
        if display.get('en') and display.get('es'):
            result['description']=fields(display,('en','es'))
    return result


def scene(d, alias_names, base, pilot, layers, relocated, site, is_pilot):
    s=d['slug']
    dest=site/'scenes'/s
    dest.mkdir(parents=True)
    if is_pilot:
        source=pilot/'scenes'/s
        info,data=parts(source)
        for name,size in POSTERS.items():
            poster=blob(source/name)
            image(poster,size,'WEBP')
            (dest/name).write_bytes(poster)
    else:
        path=(relocated if d.get('relocated') else layers)/s
        source=path/'base'
        info=read(source/'scene.json')
        require(d.get('relocated') or info.get('aligned') is True,'Missing imagery pass '+s)
        info.update({k:read(path/(k+'.json')) for k in ('detail','focus','lidar')})
        data={k:blob(source/k) for k in ORDER[:2]}
        data['focus.webp']=blob(path/'focus.webp') if info['focus']['resolution'] else b''
        data['detail.bin']=blob(path/'detail.bin')
        for key in ORDER[:2]:
            require(digest(data[key])==info['hashes'][key],'Invalid '+key+' for '+s)
        require(digest(data['detail.bin'])==info['detail']['detail_sha256'],'Stale geometry '+s)
        if data['focus.webp']:
            require(digest(data['focus.webp'])==info['focus']['sha256'],'Stale focus '+s)
    thumb=blob(source/'thumb.webp')
    image(thumb,(384,288),'WEBP')
    if not is_pilot:
        require(digest(thumb)==info['hashes']['thumb.webp'],'Stale poster '+s)
    if not d.get('relocated'):
        original=base/'scenes'/s
        old=read(original/'scene.json')
        require(close(old['bounds'],info['bounds']),'Mismatched bounds '+s)
        if s in MASKS:
            require(info.get('animation_mask'),'Undocumented mask '+s)
            with Image.open(original/'ground.png') as g1, Image.open(BytesIO(data['ground.png'])) as g2:
                require(all(g1.getchannel(c).tobytes()==g2.getchannel(c).tobytes() for c in 'RG'),
                        'Height change '+s)
        else:
            require(digest(data['ground.png'])==old['hashes']['ground.png'],'Unexpected terrain change '+s)
    result=survey(info,data,d)
    packet=b''.join(data[k] for k in ORDER)
    sha=digest(packet)
    result.update(packet=sha[:16]+'.bin',packet_sha256=sha,order=ORDER,bytes=len(packet),
                  hashes={k:digest(v) for k,v in data.items()},lengths=[len(data[k]) for k in ORDER])
    result['hashes']['thumb.webp']=digest(thumb)
    (dest/'thumb.webp').write_bytes(thumb)
    (dest/result['packet']).write_bytes(packet)
    release.write(dest/'scene.json',result)
    card=release.index(result)
    card.update(fields(result,('packet','lengths')),poster=is_pilot,aliases=sorted(alias_names),
                focus=fields(result['focus'],('x','z','heading','window')))
    return card, result


def assemble(args, root):
    runtime,selected,aliases,pins,decisions=locked(args.catalog,args.base)
    pilots=set(read(ROOT.parent/'atlas-pilot'/'pilots.json'))
    require(pilots<=selected.keys() and len(pilots)==10,'Missing reference scenes')
    site=root/'public'/'3d'/args.release
    config=root/'config'/'3d'
    for name in VIEW:
        source=ROOT/'view'/name if name in ('app.js','index.html','ocean.js') else ROOT.parent/'atlas-pilot'/'view'/name
        site.mkdir(parents=True,exist_ok=True)
        (site/name).write_bytes(blob(source))
    (site/'vendor').mkdir()
    for name,data in runtime.items():
        if name.startswith('vendor/'):
            (site/name).write_bytes(data)
    cards=[]
    stats=[]
    for s,d in sorted(selected.items()):
        try:
            card,r=scene(d,aliases[s],args.base,args.pilot,args.layers,args.relocated,site,s in pilots)
        except Exception as exc:
            raise ValueError('Could not package '+s) from exc
        cards.append(card)
        stats.append(dict(slug=s,bytes=r['bytes'],aerial=r['imagery'][0]['date'][:4],
                          focus_m=r['focus']['resolution'],crowns=r['detail']['crowns'],
                          roofs=r['detail']['roof_sections'],lidar=r['lidar']['available'],
                          gaps=len(r['lidar']['missing_tiles']),sha256=r['packet_sha256']))
    release.write(site/'catalog.json',cards)
    index=site/'index.html'
    marker='/*CATALOG*/[]'
    template=index.read_text()
    require(template.count(marker)==1,'Catalog insertion point must occur once')
    index.write_text(template.replace(marker,(site/'catalog.json').read_text().strip().replace('<','\\u003c')))
    manifest={r['slug']:dict(lat=r['lat'],lng=r['lon']) for r in cards}
    release.write(config/(args.release+'.json'),manifest)
    release.write(config/(args.release+'-pins.json'),pins)
    report=dict(release=args.release,decisions=Counter(r['disposition'] for r in decisions.values()),
                map_only=8,scenes=len(cards),pins=len(pins),
                moves=sum(any(r['before'][k]!=r['after'][k] for k in ('lat','lng')) for r in pins),
                reframed=sum(bool(d.get('relocated')) for d in selected.values()),
                sources=Counter(r['aerial'] for r in stats),
                closeups=sum(bool(r['focus_m']) for r in stats),
                lidar=sum(r['lidar'] for r in stats),partial_lidar=[r['slug'] for r in stats if r['gaps']],
                crowns=sum(r['crowns'] for r in stats),roof_sections=sum(r['roofs'] for r in stats),
                scene_bytes=sum(r['bytes'] for r in stats),
                public_bytes=sum(p.stat().st_size for p in site.rglob('*') if p.is_file()))
    print(json.dumps(report,ensure_ascii=False))
    release.write(root/'metadata/report.json',report)
    release.write(root/'metadata/scenes.json',stats)
    paths=sorted(p for p in root.rglob('*') if p.is_file())
    (root/'SHA256SUMS').write_text(''.join(digest(p.read_bytes())+'  '+p.relative_to(root).as_posix()+'\n' for p in paths))


if __name__=='__main__':
    cli=argparse.ArgumentParser(description=__doc__)
    for name in ('catalog','base','pilot','layers','relocated','output'):
        cli.add_argument('--'+name,type=Path,required=True)
    cli.add_argument('--release',required=True)
    args=cli.parse_args()
    require(re.fullmatch(r'pr-[0-9]{8}-[a-f0-9]{12}',args.release),'Invalid release name')
    for path in (args.base,args.pilot,args.layers,args.relocated):
        promote.new_path(args.output,path)
    with TemporaryDirectory(dir=args.output.parent) as parent:
        dest=Path(parent)/'package'
        assemble(args,dest)
        dest.rename(args.output)
