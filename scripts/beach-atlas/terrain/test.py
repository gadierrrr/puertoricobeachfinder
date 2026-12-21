"""Verify area integration at arbitrary center offsets and source tile seams."""
import unittest, numpy as np
from crop import overlap
class Coverage(unittest.TestCase):
    def test_area_average(self):
        rng=np.random.default_rng(403)
        # One metre averages two native pixel widths. Each tile is 2000 native
        # pixels. Compare exact overlaps independently for both adjacent tiles.
        data=rng.normal(size=4000)
        for origin in [0,0.125,1,1.95,1588.1,1999.1,1999.999999,2000,2000.25,2079.8]:
            count=960
            vector=np.zeros(count)
            weight=np.zeros(count)
            for tile in (0,2000):
                src=data[tile:tile+2000]
                for dst,sub,w in overlap(origin-tile,count):
                    vector[dst]+=src[sub]*w; weight[dst]+=w
            np.testing.assert_allclose(weight,1,atol=1e-6)
            for i in [0,1,2,205,206,207,958,959]:
                start=origin+2*i;end=start+2
                idx=np.arange(4000)
                overlap_weights=np.maximum(0,np.minimum(idx+1,end)-np.maximum(idx,start))*.5
                self.assertAlmostEqual(vector[i],np.dot(data,overlap_weights),places=6)
if __name__=='__main__':unittest.main()
