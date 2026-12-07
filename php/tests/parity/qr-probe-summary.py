#!/usr/bin/env python3
"""Summarise the CI-only QR encoder probe (php/app/src/Fmb/QrProbe.php).

Reads the JSON-lines log written by the PHP app during the visual-parity job and prints one line per finding.
The log holds keyed fingerprints, lengths, call-site labels and process ids only: no secret, URI or image.
Verdicts:
  * INPUT DIFFERS  - the same site produced different input fingerprints (input construction differs).
  * SAME INPUT, OUTPUT DIFFERS - one input fingerprint produced more than one output fingerprint
    (the encoder or the runtime is not deterministic for that input).
Usage: qr-probe-summary.py <calls.jsonl>
"""
import collections
import json
import sys


def notices(lines, limit=450):
    """Joins lines into annotation-sized chunks (GitHub shows about 500 characters per annotation)."""
    out, cur = [], ""
    for line in lines:
        if cur and len(cur) + 3 + len(line) > limit:
            out.append(cur)
            cur = line
        else:
            cur = f"{cur} | {line}" if cur else line
    if cur:
        out.append(cur)
    return out


def main(path):
    rows = []
    try:
        with open(path, encoding="utf-8") as fh:
            for line in fh:
                line = line.strip()
                if line:
                    rows.append(json.loads(line))
    except FileNotFoundError:
        print("no probe log written (the probe was not active or no QR was rendered)")
        return 0

    print(f"calls={len(rows)} pids={len({r['pid'] for r in rows})} php={sorted({r['phpVersion'] for r in rows})}")
    by_site = collections.defaultdict(list)
    for r in rows:
        by_site[(r["site"], r["origin"])].append(r)
    for (site, origin), group in sorted(by_site.items()):
        ins = sorted({r["inFp"] for r in group})
        outs = sorted({r["outFp"] for r in group})
        lens = sorted({r["inLen"] for r in group})
        opts = sorted({r["optFp"] for r in group})
        print(
            f"site={site} origin={origin} n={len(group)} inputs={len(ins)} outputs={len(outs)} "
            f"inLen={lens} optFp={opts} inFp={ins[:4]}"
        )

    # One line per call, in log order. Workers are numbered by first appearance (process ids are not printed).
    worker = {}
    for r in rows:
        worker.setdefault(r["pid"], len(worker) + 1)
    for n, r in enumerate(rows, 1):
        print(
            f"call {n}: {r['site']}/{r['origin']} worker={worker[r['pid']]} seq={r['seq']} prevLen={r['prevLen']} "
            f"inLen={r['inLen']} inFp={r['inFp'][:8]} outLen={r['outLen']} outFp={r['outFp'][:8]}"
        )

    outs_by_in = collections.defaultdict(set)
    sites_by_in = collections.defaultdict(set)
    for r in rows:
        outs_by_in[r["inFp"]].add(r["outFp"])
        sites_by_in[r["inFp"]].add(f"{r['site']}/{r['origin']}")
    same_in_diff_out = [k for k, v in outs_by_in.items() if len(v) > 1]
    if same_in_diff_out:
        for k in same_in_diff_out:
            print(f"SAME INPUT, OUTPUT DIFFERS: inFp={k} outputs={len(outs_by_in[k])} sites={sorted(sites_by_in[k])}")
    else:
        print("SAME INPUT, OUTPUT DIFFERS: none (every input fingerprint maps to one output fingerprint)")

    distinct_in = len(outs_by_in)
    if distinct_in > 1:
        print(f"INPUT DIFFERS: {distinct_in} distinct input fingerprints across calls (see site lines above)")
    else:
        print("INPUT DIFFERS: none (one input fingerprint for all calls)")
    return 0


if __name__ == "__main__":
    if len(sys.argv) > 2 and sys.argv[2] == "--notices":
        import io
        buf = io.StringIO()
        real = sys.stdout
        sys.stdout = buf
        try:
            main(sys.argv[1])
        finally:
            sys.stdout = real
        for chunk in notices(buf.getvalue().splitlines()):
            print(f"::notice title=qr-probe::{chunk}")
        sys.exit(0)
    sys.exit(main(sys.argv[1]))
