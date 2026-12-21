import unittest
from review_gate import check,review

class Gate(unittest.TestCase):
    def setUp(self):
        self.rows=[dict(slug=s,id=s+'-id',status='checked',lat=18.,lon=-66.) for s in ('one','two','three')]
        self.alias=dict(slug='one',id='one-id',lat=None,lng=None,primary='two',kind='beach',
                        action='alias',copy_check=None,reason='Matched',sources=['https://example.org/'])
    def test_direct(self):
        self.assertEqual(check(self.rows,[self.alias]),({'one'},{'two':['one']}))
        self.assertEqual(check(self.rows,[dict(self.alias,action='keep',primary=None,copy_check='Confirm')])[0],{'one'})
    def test_guardrails(self):
        for broken in [dict(primary='one'),dict(primary='absent'),dict(id='stale'),dict(sources=[]),
                       dict(sources=['file:///x']),dict(lat=18.1),dict(action='other')]:
            with self.assertRaises(ValueError):check(self.rows,[dict(self.alias,**broken)])
        with self.assertRaises(ValueError):check(self.rows,[self.alias,self.alias])
        with self.assertRaises(ValueError):review(self.rows,[])
        for primary in ('three','one'):
            with self.assertRaises(ValueError):
                check(self.rows,[self.alias,dict(self.alias,slug='two',id='two-id',primary=primary)])
