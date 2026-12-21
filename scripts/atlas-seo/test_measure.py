"""Only generated fixture data. No API, credentials, network or site database."""
from contextlib import redirect_stderr, redirect_stdout
from datetime import date
from io import StringIO
import json
import os
from pathlib import Path
from tempfile import TemporaryDirectory
import unittest
from unittest.mock import patch

import measure


class PrivateExportTests(unittest.TestCase):
    def setUp(self):
        self.config = {k:[k+'-'+str(i) for i in range(10)] for k in ['pilot','control']}
        self.before = {p:(10,100,4) for group in self.config.values() for s in group for p in measure.paths(s)}
        self.after = {p:(15 if 'pilot-' in p else 11,100,3) for p in self.before}
        tmp = TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.dir = Path(tmp.name)

    def test_growth_and_locales(self):
        report = measure.analyze(self.config,self.before,self.after,['/beaches-near-san-juan','pilot-0'])
        both = report['cohorts']['both']
        self.assertEqual(both['pilot']['matched'],20)
        self.assertEqual(both['control']['change']['clicks_pct'],10)
        self.assertEqual(both['pilot_minus_control_click_growth_points'],40)
        self.assertEqual(report['cohorts']['es']['pilot']['change']['clicks'],50)
        self.assertEqual(report['cohorts']['en']['pilot']['change']['ctr_points'],5)
        self.assertEqual(len(report['protected_leaders']),13)

    def test_extra_leaders_preserve_and_deduplicate_baseline(self):
        self.before['/beach/leader'] = (55,120,3)
        self.after['/beach/rollout-winner'] = (70,100,1)
        baseline = measure.analyze(self.config,self.before,self.after)['protected_leaders']
        self.assertEqual(len(baseline),10)
        self.config['protected_leaders'] = ['/beach/leader','/guides/']
        report = measure.analyze(self.config,self.before,self.after,['/guides/','extra'])
        self.assertEqual(set(report['protected_leaders']),
                         set(baseline) | {'/guides/','/beach/extra','/es/playa/extra'})
        self.assertIn('/beach/leader',report['protected_leaders'])
        self.assertNotIn('/beach/rollout-winner',report['protected_leaders'])
        self.assertIn('plus explicitly protected paths',report['leader_source'])

    def test_missing_leader_and_zero_baseline(self):
        self.before['/beach/leader'] = (55,120,3)
        del self.after['/es/playa/pilot-1']
        report = measure.analyze(self.config,self.before,self.after)
        self.assertIsNone(report['protected_leaders']['/beach/leader']['after'])
        self.assertEqual(report['cohorts']['es']['pilot']['before']['clicks'],90)
        self.assertIsNone(report['cohorts']['both']['pilot_minus_control_click_growth_points'])
        self.assertEqual(report['cohorts']['en']['pilot_minus_control_click_growth_points'],40)
        self.assertIsNone(measure.compare({'u':(0,20,7)},{'u':(2,30,9)},{'u'})['change']['clicks_pct'])

    def test_weights_and_independent_groups(self):
        self.assertEqual(measure.summary([(1,10,2),(2,90,8)]),
                         dict(clicks=3,impressions=100,ctr_pct=3,position=7.4))
        self.config['control'][0]='pilot-1'
        with self.assertRaisesRegex(ValueError,'overlap'):
            measure.analyze(self.config,self.before,self.after)

    def test_page_json_and_separate_totals(self):
        record = dict(clicks=3,impressions=60,position=7.5)
        path = self.dir/'by-page.json'
        path.write_text(json.dumps({'rows':[dict(record,keys=['https://www.'+measure.DOMAIN+'/beach/fixture'])]}))
        totals = self.dir/'totals.json'
        totals.write_text(json.dumps({'rows':[dict(clicks=400,impressions=23000,position=10)]}))
        rows,meta = measure.read_window(self.dir,date(2025,3,1),'before')
        self.assertEqual(rows[measure.CANONICAL_HOST]['/beach/fixture'],(3,60,7.5))
        self.assertEqual(meta['rows_by_host'],{measure.CANONICAL_HOST:1})
        self.assertEqual(meta['property_total']['clicks'],400)
        self.assertEqual(meta['end'],'2025-03-28')
        with self.assertRaisesRegex(ValueError,'without dimensions'):
            measure.read_window(path,date(2025,3,1),'before',path)
        for bad in [{'error':'synthetic','rows':[]}, {'endDate':'2024-01-02','rows':[record]},
                    {'rows':[None]}, {'rows':{'wrong':'shape'}},
                    {'rows':[dict(record,keys=['query','page'])]}]:
            path.write_text(json.dumps(bad))
            with self.assertRaises(ValueError):
                measure.read_window(path,date(2025,3,1),'before')

    def test_mixed_domain_exports_keep_the_same_path_separate(self):
        path = self.dir/'by-page.json'
        www,apex = measure.CANONICAL_HOST,measure.DOMAIN
        rows = [dict(keys=['https://'+host+'/beach/pilot-1'],clicks=clicks,
                     impressions=100,position=4) for host,clicks in [(www,10),(apex,35)]]
        path.write_text(json.dumps({'rows':rows}))
        before,meta = measure.read_window(path,date(2025,1,1),'before')
        self.assertEqual(meta['rows_by_host'],{www:1,apex:1})
        self.assertEqual(meta['skipped_urls'],0)
        after = {www:{'/beach/pilot-1':(12,100,3)},apex:{'/beach/pilot-1':(28,100,5)}}
        report = measure.analyze_hosts(self.config,before,after)
        self.assertEqual(report['host'],www)
        self.assertIn('host_warning',report)
        self.assertEqual(report['cohorts']['en']['pilot']['change']['clicks'],2)
        other = report['additional_hosts'][apex]
        self.assertEqual(other['cohorts']['en']['pilot']['change']['clicks'],-7)
        path.write_text(json.dumps({'rows':[rows[0],rows[0]]}))
        with self.assertRaisesRegex(ValueError,'Duplicate page URL'):
            measure.read_window(path,date(2025,1,1),'before')

    def test_switched_hosts_never_match_even_with_all_paths(self):
        www,apex = measure.CANONICAL_HOST,measure.DOMAIN
        for first,second in [(www,apex),(apex,www)]:
            report = measure.analyze_hosts(self.config,{first:self.before},{second:self.after})
            self.assertEqual(report['host'],www)
            self.assertIn('host_warning',report)
            for data in [report,report['additional_hosts'][apex]]:
                cohort = data['cohorts']['both']
                self.assertEqual(cohort['pilot']['matched'],0)
                self.assertIsNone(cohort['pilot_minus_control_click_growth_points'])
        only = measure.analyze_hosts(self.config,{apex:self.before},{apex:self.after})
        self.assertEqual(only['host'],apex)
        self.assertIn('host_warning',only)
        self.assertEqual(only['cohorts']['both']['pilot']['matched'],20)

    def test_short_csv_row(self):
        path = self.dir/'Pages.csv'
        path.write_text('Top pages,Clicks,Impressions,Position\n'
                        'https://www.puertoricobeachfinder.com/beach/pilot-1,1,100\n')
        with self.assertRaisesRegex(ValueError,'Incomplete Pages CSV row'):
            measure.read_window(path,date(2025,1,1),'before')

    def test_csv_variants_and_private_cli(self):
        first,second,conf = [self.dir/k for k in ['Pages.csv','Páginas.csv','cohorts.json']]
        first.write_text('Top pages,Clicks,Impressions,CTR,Position\n'
                         'https://www.puertoricobeachfinder.com/beach/pilot-1,4,80,5%,2.5\n'
                         'https://www.puertoricobeachfinder.com/beach/pilot-1?ref=redacted,2,80,2.5%,3\n'
                         'https://unrelated.example/beach/pilot-1,2,80,2.5%,3\n')
        second.write_text('Páginas principales,Clics,Impresiones,CTR,Posición\n'
                          'https://www.puertoricobeachfinder.com/beach/pilot-1,6,80,"7,5%","2,3"\n')
        conf.write_text(json.dumps(self.config))
        flags = ['measure.py','--before',str(first),'--after',str(second),'--config',str(conf),
                 '--before-label','baseline','--before-start','2025-01-01','--after-start','2025-01-29']
        with patch.dict(os.environ,{},clear=True),patch('sys.argv',flags),redirect_stdout(StringIO()) as output:
            measure.main()
            self.assertNotIn('redacted',output.getvalue())
            report = json.loads(output.getvalue())
            self.assertEqual(report['host'],measure.CANONICAL_HOST)
            self.assertNotIn('host_warning',report)
            self.assertEqual(report['windows'][0]['skipped_urls'],2)
            self.assertEqual(report['windows'][0]['label'],'baseline')
            self.assertIsNone(report['windows'][0]['property_total'])
            self.assertEqual(report['cohorts']['en']['pilot']['change']['position'],-.2)
            with redirect_stderr(StringIO()), self.assertRaises(SystemExit):
                with patch.dict(os.environ,{'GITHUB_ACTIONS':'true'}):
                    measure.main()
            flags[-1]='2025-01-28'
            with redirect_stderr(StringIO()), self.assertRaises(SystemExit):
                measure.main()

    def test_truncation_and_reporting_lag_are_visible(self):
        export = self.dir/'by-page.json'
        export.write_text(json.dumps({'rows':[
            dict(keys=[f'https://www.{measure.DOMAIN}/beach/fixture-{n}'],
                 clicks=1,impressions=10,position=2) for n in range(1000)]}))
        _,meta = measure.read_window(export,date.today(),'fixture')
        self.assertIn('coverage_warning',meta)
        self.assertIn('freshness_warning',meta)


if __name__ == '__main__':
    unittest.main()
