"""Check a prepared candidate offline against the checkout's explicit release list."""
import argparse
import re
from pathlib import Path
from package import (read, ROOT, ORDER, POSTERS, VIEW, indexed, blob, digest,
                     require, fields, release)
import runtime


def verify(package, name):
    require(re.fullmatch(r'pr-[0-9]{8}-[0-9a-f]{12}',name),'Unsafe build name')
    files={}
    for p in package.rglob('*'):
        require(not p.is_symlink() and (p.is_dir() or p.is_file()),'Unexpected file')
        if p.is_file() and p!=package/'SHA256SUMS':
            files[p.relative_to(package).as_posix()]=digest(blob(p))
    checks=blob(package/'SHA256SUMS').decode().splitlines()
    require(len(files)==len(checks) and set(checks)=={h+'  '+p for p,h in files.items()},'Checksum mismatch')
    site=package/'public'/'3d'/name
    approved=read(package/'config/3d'/(name+'.json'))
    rows=read(site/'catalog.json')
    cards=indexed(rows)
    reviews=indexed(read(ROOT/'west.json')+read(ROOT/'east.json'))
    approved_set={s for s,r in reviews.items() if r['disposition']=='include'}
    require(set(cards)==set(approved)==approved_set,'Incomplete or unauthorized release')
    vetted=indexed(read(release.BATCH)) | indexed(read(ROOT/'corrections.json'))
    require(read(package/'config/3d'/(name+'-pins.json'))==[vetted[s] for s in sorted(approved_set & set(vetted))],
            'Pin batch differs from approved changes')
    index=(ROOT/'view/index.html').read_text().replace('/*CATALOG*/[]',
            (site/'catalog.json').read_text().strip().replace('<','\\u003c'))
    require((site/'index.html').read_text()==index,'Invalid embedded catalog')
    for view in set(VIEW)-{'index.html'}:
        source=(ROOT/'view' if view in ('app.js','ocean.js') else ROOT.parent/'atlas-pilot'/'view')/view
        require(blob(site/view)==blob(source),'Viewer changed '+view)
    require(set(p.name for p in (site/'scenes').iterdir())==approved_set,'Unexpected public folder')
    require(set(p.name for p in site.iterdir())==set(VIEW)|{'scenes','catalog.json','vendor'},'Unexpected viewer files')
    require(set(p.name for p in (site/'vendor').iterdir())==set(runtime.THREE_FILES),'Unexpected runtime')
    require(set(p.name for p in package.iterdir())=={'public','config','metadata','SHA256SUMS'},'Unexpected root')
    for root in ('public','config'):
        require([p.name for p in (package/root).iterdir()]==['3d'],'Unexpected files in '+root)
    require([p.name for p in (package/'public/3d').iterdir()]==[name],'Multiple releases')
    require({p.name for p in (package/'config/3d').iterdir()}=={name+'.json',name+'-pins.json'},'Invalid manifests')
    for key,(_,expected) in runtime.THREE_FILES.items():
        require(digest(blob(site/'vendor'/key))==expected,'Runtime checksum mismatch')
    pilots=set(read(ROOT.parent/'atlas-pilot'/'pilots.json'))
    for slug,card in cards.items():
        p=site/'scenes'/slug
        require(re.fullmatch('[a-z0-9-]+',slug) and re.fullmatch(r'[a-f0-9]{16}\.bin',card['packet']),'Invalid scene path')
        require(set(q.name for q in p.iterdir())=={card['packet'],'thumb.webp','scene.json'}|
                (set(POSTERS) if card['poster'] else set()),'Extraneous files '+slug)
        info=read(p/'scene.json')
        require(not {'before','evidence','reason','sources','id','pilot'}&info.keys(),'Internal metadata present')
        require(fields(info,('lat','lon','municipality','slug'))==fields(reviews[slug],('lat','lon','municipality','slug'))
                and approved[slug]==dict(lat=card['lat'],lng=card['lon'])
                and all(card[k]==v for k,v in release.index(info).items()),'Directory inconsistency '+slug)
        aliases=sorted(r['name'] for r in reviews.values() if r['disposition']=='alias' and r['primary']==slug)
        require(aliases==card['aliases'],'Unexpected alias '+slug)
        require(digest(blob(p/'thumb.webp'))==info['hashes']['thumb.webp']
                and card['packet']==info['packet'] and card['lengths']==info['lengths']
                and info['order']==list(ORDER) and card['poster']==(slug in pilots)
                and card['focus']==fields(info['focus'],('x','z','heading','window'))
                and abs(card['focus']['x'])<=384 and abs(card['focus']['z'])<=288,'Scene mismatch '+slug)
        raw=blob(p/card['packet'])
        require(len(raw)==sum(card['lengths'])==card['bytes'] and digest(raw)==info['packet_sha256']
                and digest(raw)[:16]+'.bin'==card['packet'],'Broken content address '+slug)
        start=0
        for part,n in zip(ORDER,card['lengths'],strict=True):
            require(type(n) is int and n>=0 and digest(raw[start:start+n])==info['hashes'][part],
                    'Packet component mismatch '+slug)
            start+=n
    print(len(cards),'scenes,',len(files),'verified files and',len(reviews),'review decisions')


if __name__=='__main__':
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument('package',type=Path)
    parser.add_argument('release')
    args=parser.parse_args()
    verify(args.package,args.release)
