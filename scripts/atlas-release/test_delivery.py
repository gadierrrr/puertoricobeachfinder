"""Serve a staged release through its actual Nginx location block on loopback.

Run unprivileged with nginx-light installed:
python3 scripts/atlas-release/test_delivery.py --site package/public/3d/pr-20261221-123456789abc
"""
import argparse
from collections import Counter
from contextlib import contextmanager
import gzip
from http.client import HTTPConnection
import json
import os
from pathlib import Path
import re
import shutil
import socket
import subprocess
from tempfile import TemporaryDirectory
import time

CONFIG = Path(__file__).resolve().parents[2]/'deploy/nginx/beach-finder.conf'
HOST = '127.0.0.1'
MIME = {'.html':{'text/html'}, '.js':{'application/javascript','text/javascript'},
        '.json':{'application/json'}, '.css':{'text/css'}, '.svg':{'image/svg+xml'},
        '.bin':{'application/octet-stream'}, '.webp':{'image/webp'}, '.txt':{'text/plain'}}
PUBLIC = {'app.js','catalog.json','detail.js','engine.js','guides.js','index.html',
          'mark.svg','ocean.js','sea.js','style.css','vendor/three.LICENSE.txt',
          'vendor/three.core.min.js','vendor/three.module.min.js'}


def require(ok, message):
    if not ok:
        raise RuntimeError(message)


def assets(site):
    release = site.name
    require(re.fullmatch(r'pr-[0-9]{8}-[a-f0-9]{12}',release), 'Invalid release directory')
    files = set(PUBLIC)
    catalog = json.loads((site/'catalog.json').read_bytes())
    slugs = set()
    for row in catalog:
        slug,packet = row['slug'],row['packet']
        require(re.fullmatch('[a-z0-9-]+',slug) and slug not in slugs, 'Invalid or duplicate slug')
        require(re.fullmatch(r'[a-f0-9]{16}\.bin',packet), 'Invalid scene packet '+slug)
        slugs.add(slug)
        folder = 'scenes/'+slug+'/'
        files.update(folder+k for k in [packet,'scene.json','thumb.webp'])
        if row.get('poster'):
            files.update([folder+'start-wide.webp',folder+'start-tall.webp'])
    require('scenes/mar-chiquita/start-wide.webp' in files, 'Missing Mar Chiquita opening views')
    found = set()
    for path in site.rglob('*'):
        require(not path.is_symlink(), 'Symbolic link in public package: '+str(path))
        if not path.is_dir():
            require(path.is_file(), 'Unexpected file type: '+str(path))
            found.add(path.relative_to(site).as_posix())
    require(found == files, 'Unexpected or missing files in public site: '+str(sorted(found ^ files)))
    return sorted(files)


def locations():
    text = CONFIG.read_text()
    start,end = '# BEGIN APEX','# END APEX'
    require(text.count(start)==text.count(end)==1 and text.index(start)<text.index(end),
            'Need exactly one marked Apex configuration')
    return text.split(start,1)[1].split(end,1)[0]


@contextmanager
def local_server(site):
    binary = os.environ.get('NGINX_BINARY') or shutil.which('nginx') or '/usr/sbin/nginx'
    with TemporaryDirectory(prefix='apex-nginx-') as directory:
        prefix = Path(directory)
        public = prefix/'www/3d'
        public.mkdir(parents=True)
        (public/site.name).symlink_to(site,target_is_directory=True)
        shutil.copyfile(os.environ.get('NGINX_MIME_TYPES','/etc/nginx/mime.types'),prefix/'mime.types')
        with socket.socket() as reserve:
            reserve.bind((HOST,0))
            port = reserve.getsockname()[1]
        require(port>1023, 'Expected unprivileged ephemeral port')
        # No system nginx.conf, TLS, PHP, upstream, service or production path.
        (prefix/'nginx.conf').write_text(f"""
daemon off;
master_process off;
pid nginx.pid;
error_log stderr warn;
events {{ worker_connections 64; }}
http {{
    include mime.types;
    default_type application/octet-stream;
    access_log off;
    client_body_temp_path body;
    proxy_temp_path proxy;
    fastcgi_temp_path fastcgi;
    uwsgi_temp_path uwsgi;
    scgi_temp_path scgi;
    server {{
        listen {HOST}:{port};
        root www;
        {locations()}
        location / {{ return 404; }}
    }}
}}
""")
        cmd = [binary,'-p',str(prefix)+'/', '-c','nginx.conf','-e','stderr']
        subprocess.run([*cmd,'-t'], check=True, timeout=10)
        process = subprocess.Popen(cmd, cwd=prefix)
        client = HTTPConnection(HOST,port,timeout=15)
        try:
            deadline = time.monotonic()+10
            while process.poll() is None:
                try:
                    client.connect()
                    break
                except ConnectionRefusedError:
                    require(time.monotonic()<deadline, 'Nginx startup timed out')
                    time.sleep(.04)
            require(process.poll() is None, 'Nginx exited during startup')
            yield client
        finally:
            client.close()
            if process.poll() is None:
                process.terminate()
                try:
                    process.wait(timeout=5)
                except subprocess.TimeoutExpired:
                    process.kill()
                    process.wait()


def check(client, site, files):
    prefix = '/3d/'+site.name+'/'
    counts = Counter()

    def fetch(name, suffix='', encoding='gzip'):
        path = site/name
        url = prefix+name+suffix
        client.request('GET',url,headers={'Accept-Encoding':encoding})
        reply = client.getresponse()
        body = reply.read()
        require(reply.status==200, f'{url} returned {reply.status}')
        cache = {v.strip().lower() for v in reply.getheader('Cache-Control','').split(',')}
        require(cache=={'public','max-age=31536000','immutable'}, 'Cache policy mismatch '+url)
        require(reply.getheader('X-Content-Type-Options')=='nosniff', 'Missing nosniff '+url)
        require(reply.getheader('X-Robots-Tag')=='noindex', 'Missing viewer noindex '+url)
        require(reply.getheader('X-Frame-Options')=='SAMEORIGIN', 'Unexpected frame policy '+url)
        mime = reply.getheader('Content-Type','').split(';')[0]
        require(mime in MIME[path.suffix], 'Incorrect MIME '+mime+' for '+url)
        coding = reply.getheader('Content-Encoding')
        if encoding=='gzip' and path.suffix in {'.html','.js','.css','.json','.svg'} and path.stat().st_size>=1024:
            require(coding=='gzip', 'Missing text compression '+url)
            require('accept-encoding' in reply.getheader('Vary','').lower(), 'Missing Vary '+url)
            body = gzip.decompress(body)
            counts['gzip'] += 1
        else:
            require(coding is None, 'Unexpected content encoding '+url)
        require(body==path.read_bytes(), 'Wrong asset bytes '+url)
        counts[path.suffix] += 1

    for name in files:
        fetch(name)
    fetch('index.html','?beach=mar-chiquita&lang=en')
    fetch('index.html','?beach=mar-chiquita&lang=es','identity')
    for url in [prefix+'missing.js',prefix+'unknown',prefix+'scenes/unknown/scene.json',
                prefix+'scenes/mar-chiquita/missing.bin',prefix+'private.php',prefix+'.env',
                prefix+site.name+'-pins.json','/config/3d/'+site.name+'.json',
                '/config/3d/'+site.name+'-pins.json','/metadata/report.json','/SHA256SUMS']:
        client.request('GET',url)
        reply = client.getresponse()
        reply.read()
        require(reply.status==404, f'{url} returned {reply.status}, expected 404')
        require('immutable' not in reply.getheader('Cache-Control','').lower(), 'Cacheable error '+url)
        counts['404'] += 1
    print(json.dumps(dict(release=site.name, files=len(files), checks=counts), sort_keys=True))


if __name__=='__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--site',type=Path,required=True)
    site = parser.parse_args().site.resolve(strict=True)
    inventory = assets(site)
    with local_server(site) as client:
        check(client,site,inventory)
