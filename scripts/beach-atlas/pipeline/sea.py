import os
import numpy as np
from scipy.ndimage import gaussian_filter
from PIL import Image
rng=np.random.default_rng(5)
def noise(rx,ry):
 a=gaussian_filter(rng.standard_normal((512,512)),[ry,rx],mode='wrap')
 return a/np.std(a)
f=sum(noise(i,i)*i**.42 for i in [0.6,1.5,3,6,12,24,48])
w=1.4*noise(6,2)+1.75*noise(11,3)+noise(3,1.6)+3*noise(24,7)
dy,dx=np.gradient(w)
v=np.stack([dx/dx.std(),dy/dy.std(),f/f.std(),noise(.75,.75)],axis=2)
Image.fromarray(np.uint8(np.clip(127+v*39,0,255))).save(os.path.join(os.environ['OUTPUT'],'sea.webp'),lossless=True,quality=100,method=6,exact=True)
