"""Separate geographic evidence from permission to present a beach as a destination."""
from collections import Counter
from pathlib import Path
from urllib.parse import urlsplit
import release

PATH=Path(__file__).resolve().parent.parent/'beach-review'/'decisions.json'

def check(rows, decisions):
    records={r['slug']:r for r in rows}
    grouped={}; seen=set(); blocked=set()
    for d in decisions:
        s=d['slug']
        if s in seen or s not in records or records[s]['id']!=d['id']:
            raise ValueError('Missing, duplicate or stale pin decision '+s)
        seen.add(s)
        action=d['action']
        if action not in {'keep','move','hold','alias','classify'} or not d['reason'].strip():
            raise ValueError('Incomplete decision '+s)
        if d['kind'] not in {'beach','access','landmark','business','inland','offshore','unknown'}:
            raise ValueError('Unsupported type '+s)
        if not d['sources'] or any(not u.startswith('https://') or not urlsplit(u).hostname or
                                   urlsplit(u).username for u in d['sources']):
            raise ValueError('Missing public evidence '+s)
        if action=='alias':
            if d['primary'] not in records or d['primary']==s:raise ValueError('Unknown primary '+s)
            grouped.setdefault(d['primary'],[]).append(s)
        elif d['primary'] is not None:raise ValueError('Unexpected primary '+s)
        b=records[s]
        if action=='move':
            if (d['lat'],d['lng'],b['status'])!=(b['lat'],b['lon'],'changed'):
                raise ValueError('Unexpected move '+s)
        elif d['lat'] is not None or d['lng'] is not None:raise ValueError('Unreviewed move '+s)
        if action=='keep' and b['status']!='checked':raise ValueError('Uncorroborated location '+s)
        if action in {'alias','classify','hold'} or d['copy_check']:
            blocked.add(s)
    for p in grouped:
        if p in blocked or records[p]['status'] not in ('changed','checked','town'):
            raise ValueError('Blocked, indirect or circular primary '+p)
    return blocked,grouped

def review(rows, decisions):
    counts=Counter(d['group'] for d in decisions)
    if counts!={'second-pass':198,'cross-check':17}:raise ValueError('Incomplete December review')
    blocked,groups=check(rows,decisions)
    return blocked,groups

if __name__=='__main__':
    import sys
    rows=release.prepare(Path(sys.argv[1]))
    decisions=release.read(PATH)
    held,groups=review(rows,decisions)
    selected={r['slug'] for r in release.read(Path(sys.argv[2]))}
    if held & selected:raise ValueError('Blocked entry in selection')
    if not set(groups)<=selected:raise ValueError('Unavailable group primary')
    # Only aliases of included primaries can be indexed. Never rewrite or redirect a page.
    names={r['slug']:r['name'] for r in rows}
    release.write(Path(sys.argv[3]),[dict(slug=p,aliases=[dict(slug=s,name=names[s]) for s in aliases])
                                     for p,aliases in sorted(groups.items()) if p in selected])
    print(len(selected),'eligible for manual review,',len(rows)-len(selected),'withheld,',
          sum(map(len,groups.values())),'alias suggestions')
