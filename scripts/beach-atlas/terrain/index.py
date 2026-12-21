from concurrent.futures import ThreadPoolExecutor
from pathlib import Path
from urllib.parse import quote
from xml.etree import ElementTree
import subprocess, json, re
here=Path(__file__).resolve().parent
base="https://prd-tnm.s3.amazonaws.com/"
def listing(n):
    prefix=f'StagedProducts/Elevation/OPR/Projects/PR_PuertoRicoUSVI_D24/PR_PuertoRicoUSVI_{n}_D24/TIFF/'
    cont=''
    items=[]
    seq=0
    while True:
        url=base+'?list-type=2&prefix='+prefix+cont
        response=here/f'list-{n}-{seq}.xml'
        if not response.exists():
            temp=response.with_suffix('.part')
            subprocess.run(['curl','-sfSL','--max-time','45','--retry','3','-o',str(temp),url],check=True)
            temp.rename(response)
        root=ElementTree.parse(response)
        for elem in root.findall('{*}Contents'):
            key=elem.findtext('{*}Key')
            m=re.search(r'_(\d+)_(\d+)\.tif$',key)
            if not m:continue
            items.append(dict(x=int(m.group(1)),y=int(m.group(2)),tile=key.split('/')[-1][:-4],url=base+key,size=int(elem.findtext('{*}Size')),workunit=n))
        print(n,seq,len(items),flush=True)
        if root.findtext('{*}IsTruncated')=='false':break
        cont='&continuation-token='+quote(root.findtext('{*}NextContinuationToken'),safe='')
        seq+=1
    return items
if __name__=='__main__':
    with ThreadPoolExecutor(max_workers=5) as pool:
        out=sum(pool.map(listing,[1,2,3,4,6]),[])
    (here/'index.json').write_text(json.dumps(out,ensure_ascii=False))
    print('Source index:',len(out))
