#!/usr/bin/env python3
"""Authenticated local SuperBOX control; private SSH settings stay outside git."""
import argparse
import json
import os
from pathlib import Path
import shlex
import subprocess
import sys
import struct
import zlib


def valid_png(path):
    """Validate Android screencap's 8-bit RGB/RGBA PNG and decoded scanlines."""
    data = path.read_bytes()
    if data[:8] != b'\x89PNG\r\n\x1a\n': return False
    offset = 8
    kinds = []
    image = bytearray()
    expected = None
    row = None
    while offset + 12 <= len(data):
        size = struct.unpack('>I', data[offset:offset + 4])[0]
        end = offset + 12 + size
        if end > len(data): return False
        kind = data[offset + 4:offset + 8]
        payload = data[offset + 8:offset + 8 + size]
        crc = struct.unpack('>I', data[offset + 8 + size:end])[0]
        if zlib.crc32(kind + payload) & 0xffffffff != crc: return False
        if not kinds and kind != b'IHDR': return False
        if kind == b'IHDR':
            if kinds or size != 13: return False
            w, h, depth, color, compression, filtering, interlace = struct.unpack('>IIBBBBB', payload)
            if not w or not h or w*h > 32*1024**2: return False
            if depth != 8 or color not in (2, 6) or compression or filtering or interlace: return False
            row = 1 + w * (3 if color == 2 else 4)
            expected = row * h
        elif kind == b'IDAT':
            image.extend(payload)
        elif kind == b'IEND':
            if size or end != len(data) or expected is None or not image: return False
            try:
                decoder = zlib.decompressobj()
                decoded = decoder.decompress(image, expected + 1)
            except zlib.error:
                return False
            return (len(decoded) == expected and decoder.eof and not decoder.unused_data
                    and not decoder.unconsumed_tail and all(decoded[i] <= 4 for i in range(0, expected, row)))
        elif kind[0] & 32 == 0:
            return False  # Unknown critical chunk.
        kinds.append(kind)
        offset = end
    return False


def connect(config, command, root=False, **kwargs):
    c = json.loads(Path(config).expanduser().read_text())
    args = ['ssh', '-p', str(c['port']), '-i', str(Path(c['identity']).expanduser()),
            '-o', 'IdentitiesOnly=yes', '-o', 'BatchMode=yes',
            '-o', 'StrictHostKeyChecking=yes', '-o', 'ConnectTimeout=10',
            '-o', 'UserKnownHostsFile=' + str(Path(c['known_hosts']).expanduser()),
            c['user'] + '@' + c['host']]
    if root:
        command = shlex.join(['su', '0', 'sh', '-c', command])
    return subprocess.run(args + [command], **kwargs)


def main():
    p = argparse.ArgumentParser(description=__doc__)
    p.add_argument('--config', default=os.environ.get('SUPERBOX_CONFIG', '~/.config/superbox/access.json'))
    sub = p.add_subparsers(dest='action', required=True)
    sub.add_parser('status')
    shot = sub.add_parser('screenshot'); shot.add_argument('output', type=Path)
    key = sub.add_parser('key'); key.add_argument('code', type=int)
    tap = sub.add_parser('tap'); tap.add_argument('x', type=int); tap.add_argument('y', type=int)
    text = sub.add_parser('text'); text.add_argument('value', help='ASCII input; use key for navigation')
    shell = sub.add_parser('shell'); shell.add_argument('--root', action='store_true'); shell.add_argument('command')
    a = p.parse_args()
    if a.action == 'status':
        return connect(a.config, 'id; su 0 id; df -h /data; getprop ro.product.model').returncode
    if a.action == 'screenshot':
        a.output.parent.mkdir(parents=True, exist_ok=True)
        with a.output.open('xb') as f:
            os.chmod(a.output, 0o600)
            r = connect(a.config, '/system/bin/screencap -p', root=True, stdout=f)
        if r.returncode or not valid_png(a.output):
            a.output.unlink(); raise SystemExit('Screenshot failed')
        print(a.output)
        return 0
    if a.action == 'shell':
        return connect(a.config, a.command, root=a.root).returncode
    if a.action == 'key':
        cmd = ['/system/bin/input', 'keyevent', str(a.code)]
    elif a.action == 'tap':
        if min(a.x, a.y) < 0: p.error('Coordinates must be nonnegative')
        cmd = ['/system/bin/input', 'tap', str(a.x), str(a.y)]
    else:
        if '%s' in a.value: p.error('Android input text cannot preserve literal %s')
        if not a.value.isascii() or any(ord(c) < 32 for c in a.value):
            p.error('Use printable ASCII text')
        cmd = ['/system/bin/input', 'text', a.value.replace(' ', '%s')]
    return connect(a.config, shlex.join(cmd), root=True).returncode


if __name__ == '__main__':
    sys.exit(main())
