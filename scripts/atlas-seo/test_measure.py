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
        self.assertEqual(len(report['protected_leaders']),3)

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
        self.assertEqual(rows['/beach/fixture'],(3,60,7.5))
        self.assertEqual(meta['property_total']['clicks'],400)
        self.assertEqual(meta['end'],'2025-03-28')
        with self.assertRaisesRegex(ValueError,'without dimensions'):
            measure.read_window(path,date(2025,3,1),'before',path)
        for bad in [{'error':'synthetic','rows':[]}, {'endDate':'2024-01-02','rows':[record]},
                    {'rows':[dict(record,keys=['query','page'])]}]:
            path.write_text(json.dumps(bad))
            with self.assertRaises(ValueError):
                measure.read_window(path,date(2025,3,1),'before')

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
