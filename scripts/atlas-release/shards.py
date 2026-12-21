"""Split a verified base artifact into geographic work queues. This does not select a release."""
import argparse,json,shutil,sys
from pathlib import Path
HERE=Path(__file__).resolve().parent
sys.path.insert(0,str(HERE.parent/'beach-atlas'))
import release,promote,review_gate
COUNT=16

def prepare(catalog,base,out):
    _,candidates=promote.inspect(catalog,base)
    rows=release.prepare(catalog)
    decisions={r['slug']:r for r in promote.read(review_gate.PATH)}
    pilots=set(promote.read(HERE.parent/'atlas-pilot'/'pilots.json'))
    fixes=set(promote.read(HERE/'imagery.json'))
    todo=[]
    for row in rows:
        slug=row['slug']
        scene=promote.read(base/'scenes'/slug/'scene.json')
        if slug in pilots or scene['mode']!='3d':continue
        d=decisions.get(slug,{})
        # Also prepare coastal scenes undergoing a final identity check. None
        # can ship without an independent inclusion and a versioned evidence row.
        if slug not in candidates and not (scene['water'] and d.get('action') in ('move','keep','alias','hold')
             and d.get('kind') in ('beach','unknown','access')):continue
        if slug in fixes:row['replacement']='ngs'
        todo.append(row)
    for i in range(COUNT):
        subset=todo[len(todo)*i//COUNT:len(todo)*(i+1)//COUNT]
        folder=out/str(i)
        for b in subset:
            name=b['slug'];shutil.copytree(base/'scenes'/name,folder/'scenes'/name)
        release.write(folder/'rows.json',subset)
    print(len(todo),'source windows queued, including provisional sites. Zero deployment permissions.')

if __name__=='__main__':
    p=argparse.ArgumentParser()
    for arg in ('catalog','base','out'):p.add_argument(arg,type=Path)
    args=p.parse_args()
    prepare(args.catalog,args.base,args.out)
