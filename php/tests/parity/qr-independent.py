#!/usr/bin/env python3
"""Independent QR decode for the visual-parity job (a third decoder, outside the JavaScript harness).

Reads the secret-bearing files that capture.mjs writes to PARITY_SECRET_DIR (never the uploaded results folder):
  qr-<seq>.svg          the exact SVG source of one QR read
  qr-<seq>-<scale>x.png the harness's canvas rendering of that read
  qr-<seq>-key.json     the label and the displayed key of that read
For every read it prints only booleans and the read's label: whether OpenCV decodes the rasterised SVG and the
PNG renders, and whether the decoded secret equals the displayed key. No secret, URI or SVG text is printed.
Exits 0 always; the harness decides pass or fail. Missing tools are reported, not hidden.
"""
import glob
import json
import os
import re
import sys
import urllib.parse

import numpy as np

secret_dir = sys.argv[1] if len(sys.argv) > 1 else ''
if not secret_dir or not os.path.isdir(secret_dir):
    print('qr-independent: no secret directory; nothing to decode')
    sys.exit(0)

try:
    import cv2
except Exception as error:  # reported, not hidden
    print(f'qr-independent: OpenCV unavailable ({type(error).__name__}); no decode performed')
    sys.exit(0)

try:
    import zxingcpp
    from PIL import Image
    import io
    zxing_ok = True
except Exception as error:
    zxing_ok = False
    print(f'qr-independent: zxing-cpp unavailable ({type(error).__name__}); only OpenCV decodes')

try:
    import cairosvg
    svg_ok = True
except Exception as error:
    svg_ok = False
    print(f'qr-independent: SVG rasteriser unavailable ({type(error).__name__}); SVG sources not decoded')

detector = cv2.QRCodeDetector()


def decode_bgr(img):
    """Returns (engine, text) for the first engine that reads the image as a QR code; text is None if none does."""
    if img is None:
        return None
    text, _, _ = detector.detectAndDecode(img)
    if text:
        return 'opencv', text
    return None


ENGINES = ('opencv', 'zxing-cpp')


def engines_text(hits):
    return ', '.join(f'{e} decoded={e in hits}' for e in ENGINES if zxing_ok or e == 'opencv')


def secret_of(text):
    if not text:
        return None
    parsed = urllib.parse.urlparse(text)
    query = urllib.parse.parse_qs(parsed.query)
    return (query.get('secret') or [None])[0]


def decode_png_bytes(data):
    """Decodes PNG bytes with OpenCV, then zxing-cpp. Returns {engine: text} for every engine that reads a QR code."""
    found = {}
    arr = np.frombuffer(data, dtype=np.uint8)
    hit = decode_bgr(cv2.imdecode(arr, cv2.IMREAD_COLOR))
    if hit:
        found[hit[0]] = hit[1]
    if zxing_ok:
        try:
            barcodes = zxingcpp.read_barcodes(Image.open(io.BytesIO(data)))
            qr = [b.text for b in barcodes if 'QR' in b.format.name and b.text]
            if qr:
                found['zxing-cpp'] = qr[0]
        except Exception:
            pass
    return found


seqs = sorted({re.search(r'qr-(\d+)-key\.json$', f).group(1) for f in glob.glob(os.path.join(secret_dir, 'qr-*-key.json'))}, key=int)
if not seqs:
    print('qr-independent: no QR reads recorded')
for seq in seqs:
    with open(os.path.join(secret_dir, f'qr-{seq}-key.json'), encoding='utf-8') as fh:
        meta = json.load(fh)
    displayed = meta.get('key') or ''
    label = meta.get('label', '?')
    parts = []
    decoded_secrets = set()

    svg_paths = sorted(glob.glob(os.path.join(secret_dir, f'qr-{seq}.svg'))) + sorted(glob.glob(os.path.join(secret_dir, f'qr-{seq}-fresh*.svg')))
    for svg_path in svg_paths:
        tag = os.path.basename(svg_path)[len(f'qr-{seq}'):-len('.svg')] or 'read'
        if not svg_ok:
            break
        with open(svg_path, 'rb') as fh:
            svg = fh.read()
        if not svg.lstrip().startswith(b'<'):
            continue  # the original app's QR is a PNG; its renders are decoded below
        for scale in (2, 4):
            try:
                png = cairosvg.svg2png(bytestring=svg, scale=scale)
            except Exception as error:
                parts.append(f'{tag} svg {scale}x raster error ({type(error).__name__})')
                continue
            hits = decode_png_bytes(png)
            parts.append(f'{tag} svg {scale}x ' + engines_text(hits))
            decoded_secrets.update(secret_of(t) for t in hits.values())

    for png_path in sorted(glob.glob(os.path.join(secret_dir, f'qr-{seq}-*x.png'))):
        with open(png_path, 'rb') as fh:
            hits = decode_png_bytes(fh.read())
        scale = re.search(r'-(\d+)x\.png$', png_path).group(1)
        parts.append(f'render {scale}x ' + engines_text(hits))
        decoded_secrets.update(secret_of(t) for t in hits.values())

    decoded_secrets.discard(None)
    if decoded_secrets:
        matches = displayed in decoded_secrets
        parts.append(f'decoded secret equals displayed key={matches}')
    else:
        parts.append('no decoded secret')
    print(f'qr read {seq} [{label}]: ' + '; '.join(parts))
