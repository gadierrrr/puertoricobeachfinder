"""Compare two private, completed 28-day Google Search Console Web exports.

Run on the private reporting host, outside GitHub Actions. Keep exports and
output outside the checkout or under the ignored data/gsc-reports directory.
Pass by-page.json from scripts/gsc-fetch.php, a Pages.csv export, or a folder
containing either file. Supply the *first data day*, not the snapshot date.
Use equivalent property, search type and filters. Optional totals.json beside
a page slice must be a separate, dimension-free Search Analytics response.
The primary report uses www when available in either window. For a domain
property with both hosts, the bare domain receives a separate comparison.

Example:
  python3 scripts/atlas-seo/measure.py --before ~/private/baseline --before-start 2026-09-01 \
    --after ~/private/test --after-start 2026-10-01
"""
import argparse
import csv
from datetime import date, timedelta
import json
import math
import os
from pathlib import Path
import re
from urllib.parse import urlsplit

CONFIG = Path(__file__).resolve().parents[2]/'config/3d/seo-pilot.json'
ROUTES = {'en':'/beach/', 'es':'/es/playa/'}
DOMAIN = 'puertoricobeachfinder.com'
CANONICAL_HOST = 'www.' + DOMAIN
SLUG = r'[a-z0-9-]+'


def paths(slug):
    if not isinstance(slug,str) or not re.fullmatch(SLUG,slug):
        raise ValueError('Expected a beach slug')
    return [prefix+slug for prefix in ROUTES.values()]


def metric(row):
    clicks, impressions, position = (row[name] for name in ('clicks','impressions','position'))
    if (any(type(v) not in (int,float) or not math.isfinite(v) for v in (clicks,impressions,position))
            or not 0 <= clicks <= impressions or impressions <= 0 or position < 1
            or int(clicks) != clicks or int(impressions) != impressions):
        raise ValueError('Invalid clicks, impressions or position')
    return int(clicks), int(impressions), position


def response(path,start):
    body = json.loads(path.read_bytes())
    if (not isinstance(body,dict) or 'error' in body or not isinstance(body.get('rows'),list)
            or not body['rows'] or any(not isinstance(row,dict) for row in body['rows'])):
        raise ValueError('Expected a successful, nonempty Search Analytics response')
    for field,d in [('startDate',start),('endDate',start+timedelta(days=27))]:
        if field in body and body[field] != d.isoformat():
            raise ValueError('Export date mismatch: '+field)
    return body['rows']


def page_rows(path,start):
    if path.suffix.lower() == '.json':
        for r in response(path,start):
            keys = r.get('keys')
            if not isinstance(keys,list) or len(keys)!=1 or not isinstance(keys[0],str):
                raise ValueError('Use by-page.json, not query or multi-dimension results')
            yield keys[0],metric(r)
    elif path.suffix.lower() == '.csv':
        with path.open(encoding='utf-8-sig',newline='') as stream:
            rows = csv.DictReader(stream)
            for r in rows:
                if 'Top pages' in r or 'Page' in r:
                    url = r.get('Top pages',r.get('Page'))
                    fields = ['Clicks','Impressions','Position']
                else:
                    url = r['Páginas principales']
                    fields = ['Clics','Impresiones','Posición']
                if not url or any(not r.get(k) for k in fields):
                    raise ValueError('Incomplete Pages CSV row')
                clicks, impressions, position = [r[k].strip() for k in fields]
                yield url,metric(dict(clicks=int(clicks),impressions=int(impressions),
                                      position=float(position.replace(',','.'))))
    else:
        raise ValueError('Expected a Pages.csv or by-page.json export')


def read_window(source,start,label,total=None):
    if source.is_dir():
        if total is None and (source/'totals.json').is_file():
            total = source/'totals.json'
        options = [source/name for name in ['by-page.json','Pages.csv','Páginas.csv'] if (source/name).is_file()]
        if len(options)!=1:
            raise ValueError('Expected exactly one page slice in a window folder')
        source = options[0]
    by_host = {}
    count = 0
    for url,data in page_rows(source,start):
        count += 1
        u = urlsplit(url)
        if u.scheme!='https' or u.netloc not in (DOMAIN,CANONICAL_HOST) or u.query or u.fragment:
            continue
        pages = by_host.setdefault(u.netloc,{})
        if u.path in pages:
            raise ValueError('Duplicate page URL on the same host.')
        pages[u.path] = data
    if not by_host:
        raise ValueError('No clean Puerto Rico Beach Finder URLs. Check the property and page dimension.')
    property_total = None
    if total is not None:
        records = response(total,start)
        if len(records)!=1 or records[0].get('keys'):
            raise ValueError('Property totals require a separate response without dimensions')
        property_total = summary([metric(records[0])])
    end = start+timedelta(days=27)
    rows_by_host = {host:len(pages) for host,pages in sorted(by_host.items())}
    meta = dict(label=label,start=start.isoformat(),end=end.isoformat(),rows=count,
                rows_by_host=rows_by_host,skipped_urls=count-sum(rows_by_host.values()),
                property_total=property_total)
    if count >= 1000:
        meta['coverage_warning'] = 'Page export may be truncated. The standard fetch stops at 1,000 rows.'
    if end > date.today()-timedelta(days=3):
        meta['freshness_warning'] = 'This window overlaps the usual three-day reporting lag.'
    return by_host,meta


def summary(rows):
    if not rows:
        return None
    clicks = sum(c for c,_,_ in rows)
    views = sum(i for _,i,_ in rows)
    return dict(clicks=clicks,impressions=views,ctr_pct=round(100*clicks/views,4),
                position=round(sum(i*p for _,i,p in rows)/views,3))


def compare(before,after,urls):
    common = sorted(urls & before.keys() & after.keys())
    a,b = [summary([period[path] for path in common]) for period in (before,after)]
    result = dict(expected=len(urls),matched=len(common),before=a,after=b,
                  missing_before=sorted(urls-before.keys()),missing_after=sorted(urls-after.keys()))
    if common:
        result['change'] = dict(clicks=b['clicks']-a['clicks'], impressions=b['impressions']-a['impressions'],
            clicks_pct=round(100*(b['clicks']/a['clicks']-1),3) if a['clicks'] else None,
            ctr_points=round(b['ctr_pct']-a['ctr_pct'],4),position=round(b['position']-a['position'],3))
    return result


def analyze(config,before,after,protect=()):
    groups = {}
    for key in ['pilot','control']:
        slugs = config[key]
        if not isinstance(slugs,list) or len(slugs)!=10 or len(set(slugs))!=10:
            raise ValueError(key+' requires 10 unique beach slugs')
        groups[key] = {url for slug in slugs for url in paths(slug)}
    if groups['pilot'] & groups['control']:
        raise ValueError('Pilot and control overlap')
    # Freeze leaders from the pre-launch window, never the rollout results.
    eligible = [u for u in before if re.fullmatch(r'/(beach|es/playa)/'+SLUG,u)]
    leaders = set(sorted(eligible,key=lambda u:(-before[u][0],u))[:10])
    extra = [*config.get('protected_leaders',[]),*protect]
    for entry in extra:
        if re.fullmatch(r'/[a-z0-9/-]*',entry):
            leaders.add(entry)
        else:
            leaders.update(paths(entry))
    leader_source = 'top 10 beach page paths by baseline clicks'
    if extra:
        leader_source += ' plus explicitly protected paths'
    result = {}
    for locale,prefix in [('both',''),*ROUTES.items()]:
        report = {k:compare(before,after,{u for u in urls if u.startswith(prefix)})
                  for k,urls in groups.items()}
        matched = all(group['matched']==group['expected'] for group in report.values())
        a,b = [g.get('change',{}).get('clicks_pct') for g in report.values()]
        report['pilot_minus_control_click_growth_points'] = (
            round(a-b,3) if matched and a is not None and b is not None else None)
        result[locale] = report
    def breakdown(url):
        return {label:summary([d[url]]) if url in d else None for label,d in [('before',before),('after',after)]}
    return dict(cohorts=result,leader_source=leader_source,
                protected_leaders={u:breakdown(u) for u in sorted(leaders)},
                pages={k:{u:breakdown(u) for u in sorted(urls)} for k,urls in groups.items()})


def analyze_hosts(config,before,after,protect=()):
    # Pick one primary host across both windows. A host change must yield
    # missing comparisons, even if the same path appears on the other host.
    hosts = before.keys() | after.keys()
    primary = CANONICAL_HOST if CANONICAL_HOST in hosts else DOMAIN
    reports = {host:analyze(config,before.get(host,{}),after.get(host,{}),protect)
               for host in sorted(hosts)}
    result = dict(host=primary,**reports.pop(primary))
    if reports:
        result['additional_hosts'] = reports
        result['host_warning'] = (
            'Both www and the bare domain appear in these exports. Compare each host separately. '
            'A path moving between hosts is missing from the original host in the other window.')
    elif primary != CANONICAL_HOST:
        result['host_warning'] = 'Only the bare domain appears. Verify coverage of the canonical www host.'
    return result


def main():
    parser = argparse.ArgumentParser(description=__doc__,formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument('--config',type=Path,default=CONFIG)
    parser.add_argument('--protect',action='append',default=[],
                        help='Add a slug or canonical path to the ten baseline beach leaders')
    for flag in ['before','after']:
        parser.add_argument('--'+flag,required=True,type=Path)
        parser.add_argument('--'+flag+'-start',required=True,type=date.fromisoformat)
        parser.add_argument('--'+flag+'-label',default=flag)
        parser.add_argument('--'+flag+'-total',type=Path)
    args = parser.parse_args()
    if os.environ.get('GITHUB_ACTIONS'):
        parser.error('Private reports are disabled in GitHub Actions. Run on the reporting host.')
    if (args.after_start-args.before_start).days < 28:
        parser.error('Choose two non-overlapping 28-day periods in chronological order.')
    try:
        before,baseline = read_window(args.before,args.before_start,args.before_label,args.before_total)
        after,rollout = read_window(args.after,args.after_start,args.after_label,args.after_total)
        result = analyze_hosts(json.loads(args.config.read_bytes()),before,after,args.protect)
    except (ValueError,KeyError,TypeError,OSError,csv.Error) as exc:
        parser.error(str(exc))
    print(json.dumps(dict(windows=[baseline,rollout],**result,notes=[
        'Dates are supplied by the operator. Standard by-page exports have no embedded dates.',
        'Only matched URLs contribute to cohort totals. Missing rows are unknown, never zero.',
        'CTR uses summed clicks and impressions. Position is impression-weighted. Lower is better.',
        'Growth differences are descriptive. Property totals appear only when supplied separately.'
    ]),indent=2,allow_nan=False))


if __name__=='__main__':
    main()
