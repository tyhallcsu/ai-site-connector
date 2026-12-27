#!/usr/bin/env python3
"""Bounded private live-data backup over the existing pinned SSH connection."""
import argparse
import datetime
import gzip
import hashlib
import json
import os
from pathlib import Path
import shlex
import shutil
import selectors
import sys
import subprocess
import tarfile

p=argparse.ArgumentParser(description=__doc__)
p.add_argument('--config', required=True, type=Path)
p.add_argument('--destination', required=True, type=Path)
a=p.parse_args()
a.destination.mkdir(parents=True,exist_ok=True)
os.chmod(a.destination,0o700)
c=json.loads(a.config.read_text())
scopes=['data/user/0','data/user_de/0','data/system','data/misc','data/vendor','data/adb']
reserve=2*1024**3
# App data measured below 300 MiB; installed APK files excluded to preserve space.
limit=1024**3
if shutil.disk_usage(a.destination).free < limit+reserve:
    raise SystemExit('Need at least 3 GiB free for a bounded 1 GiB source and 2 GiB reserve')
archive=a.destination/'app-state-live.tar.gz'
partial=a.destination/'app-state-live.tar.gz.partial'
if any((a.destination/name).exists() for name in ('app-state-live.tar.gz', 'app-state-live.tar.gz.partial', 'app-state-live.incomplete.tar.gz', 'manifest.json', 'manifest.json.partial', 'archive-stderr.txt')): raise SystemExit('Refusing to overwrite prior backup output')
command=shlex.join(['su','0','sh','-c',shlex.join(['/system/bin/tar','-c','-f','-','-C','/']+scopes)])
args=['ssh','-p',str(c['port']),'-i',c['identity'],'-o','IdentitiesOnly=yes','-o','BatchMode=yes','-o','StrictHostKeyChecking=yes','-o','ServerAliveInterval=15','-o','ServerAliveCountMax=3','-o','UserKnownHostsFile='+c['known_hosts'],c['user']+'@'+c['host'],command]
# Enumerate sockets without following symlinks. They carry no persistent file data.
probe = shlex.join(['su','0','sh','-c',shlex.join(['/system/bin/find'] + ['/' + x for x in scopes] + ['-type','s'])])
socket_result = subprocess.run(args[:-1] + [probe], capture_output=True, check=True)
sockets = socket_result.stdout.decode().splitlines()
if any('\n' in name or not name.startswith('/data/') for name in sockets):
    raise SystemExit('Unexpected socket path')
exclusions = []
for name in sockets: exclusions += ['--exclude', name.lstrip('/')]
command = shlex.join(['su','0','sh','-c',shlex.join(['/system/bin/tar','-c','-f','-','-C','/'] + exclusions + scopes)])
args[-1] = command
err=a.destination/'archive-stderr.txt'
count=0
stderr_bytes=0
try:
    with err.open('xb') as ef, partial.open('xb') as raw:
        os.chmod(err,0o600);os.chmod(partial,0o600)
        child=subprocess.Popen(args,stdout=subprocess.PIPE,stderr=subprocess.PIPE)
        streams=selectors.DefaultSelector()
        streams.register(child.stdout, selectors.EVENT_READ, 'out')
        streams.register(child.stderr, selectors.EVENT_READ, 'err')
        try:
            with gzip.GzipFile(fileobj=raw,mode='wb',compresslevel=3,mtime=0) as out:
                while streams.get_map():
                    if shutil.disk_usage(a.destination).free < reserve + 64*1024**2:
                        raise RuntimeError('Backup stopped to preserve storage reserve and flush headroom')
                    for key, _ in streams.select(timeout=1):
                        block=os.read(key.fileobj.fileno(), 1024*1024)
                        if not block:
                            streams.unregister(key.fileobj); continue
                        if key.data == 'err':
                            stderr_bytes += len(block)
                            if stderr_bytes > 10*1024**2: raise RuntimeError('Excessive archive errors')
                            ef.write(block)
                        else:
                            count += len(block)
                            if count > limit: raise RuntimeError('Archive exceeded measured-source budget')
                            out.write(block)
            rc=child.wait()
        except BaseException:
            child.terminate();child.wait();raise
        finally:
            streams.close()
        raw.flush();os.fsync(raw.fileno())
    # Read the complete gzip stream (CRC) and every tar payload before finalizing.
    entries=0;payload=0
    with tarfile.open(partial,'r|gz') as t:
        for member in t:
            entries+=1
            if member.isfile():
                f=t.extractfile(member)
                while True:
                    b=f.read(1024*1024)
                    if not b:break
                    payload+=len(b)
    with gzip.open(partial,'rb') as f:
        while f.read(1024*1024):pass
    digest=hashlib.sha256()
    with partial.open('rb') as f:
        for b in iter(lambda:f.read(1024*1024),b''):digest.update(b)
    if rc != 0: archive = a.destination/'app-state-live.incomplete.tar.gz'
    manifest=dict(created_utc=datetime.datetime.now(datetime.timezone.utc).isoformat(),archive=archive.name,archive_bytes=partial.stat().st_size,sha256=digest.hexdigest(),tar_stream_bytes=count,file_payload_bytes=payload,entries=entries,remote_tar_exit=rc,scopes=scopes,excluded_socket_paths=sockets,consistency='live filesystem; applications were not stopped; not an atomic or tested-restorable snapshot',excluded='installed APKs, shared media (separate earlier backup), system partitions, virtual filesystems, external SD',status='verified archive; inspect stderr for coverage warnings' if rc==0 else 'archive readable; remote tar reported issues; coverage incomplete')
    manifest['archive_bytes'] = partial.stat().st_size
    m=a.destination/'manifest.json.partial'
    with m.open('x') as f:
        os.chmod(m,0o600);f.write(json.dumps(manifest,indent=2)+'\n');f.flush();os.fsync(f.fileno())
    partial.rename(archive)
    m.rename(a.destination/'manifest.json')
    print(json.dumps({k:v for k,v in manifest.items() if k != "excluded_socket_paths"},indent=2))
    if rc: raise SystemExit(rc)
except BaseException:
    print('Backup stopped; inspect destination manifest and retained files before treating any output as complete', file=sys.stderr)
    raise
