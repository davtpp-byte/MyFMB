#!/usr/bin/env python3
"""Summarise the CI-only QR encoder probe (php/app/src/Fmb/QrProbe.php).

Reads the JSON-lines log written by the PHP app during the visual-parity job. The log holds keyed fingerprints,
lengths, labels, process ids and runtime settings; never the secret, the URI or the image.

Verdicts, for every input fingerprint that was rendered more than once:
  * the first stage that differs: matrix, version/mask, or output (only the last one is the SVG writer).
  * whether the differing renders came from the begin path, the pending path, or both.
Also prints the runtime settings seen on each path, so begin and pending can be compared directly.

Usage: qr-probe-summary.py <calls.jsonl> [--notices]
"""
import collections
import json
import sys


def load(path):
    rows = []
    with open(path, encoding="utf-8") as fh:
        for line in fh:
            line = line.strip()
            if line:
                rows.append(json.loads(line))
    return rows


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


def report(rows):
    lines = []
    lines.append(f"calls={len(rows)} processes={len({r['pid'] for r in rows})} php={sorted({r['phpVersion'] for r in rows})}")
    worker = {}
    for r in rows:
        worker.setdefault(r["pid"], len(worker) + 1)
    for n, r in enumerate(rows, 1):
        lines.append(
            f"call {n}: {r['site']}/{r['origin']} worker={worker[r['pid']]} seq={r['seq']} inLen={r['inLen']} "
            f"inFp={r['inFp'][:8]} v={r['version']} m={r['mask']} matrixFp={str(r.get('matrixFp'))[:8]} "
            f"outFp={r['outFp'][:8]}"
        )

    by_input = collections.defaultdict(list)
    for r in rows:
        by_input[r["inFp"]].append(r)
    for inp, group in sorted(by_input.items(), key=lambda kv: kv[0]):
        if len(group) < 2:
            continue
        sites = sorted({f"{g['site']}/{g['origin']}" for g in group})
        matrices = {g.get("matrixFp") for g in group}
        versions = {(g["version"], g["mask"]) for g in group}
        outs = {g["outFp"] for g in group}
        if len(outs) == 1:
            verdict = "identical output"
        elif len(matrices) > 1:
            verdict = f"DIFFERS AT MATRIX (matrix values {len(matrices)}, version/mask {sorted(map(str, versions))})"
        elif len(versions) > 1:
            verdict = f"DIFFERS AT VERSION/MASK {sorted(map(str, versions))}"
        else:
            verdict = "DIFFERS AT OUTPUT (same matrix, version and mask)"
        lines.append(f"input {inp[:8]} n={len(group)} sites={sites}: {verdict}")

    for origin in ("begin", "pending"):
        group = [r for r in rows if r["origin"] == origin]
        if not group:
            continue
        # memoryUsed changes on every call; it is left out of the comparison key (it stays in the log).
        envs = collections.Counter(json.dumps({k: v for k, v in r["env"].items() if k != "memoryUsed"}, sort_keys=True) for r in group)
        lines.append(f"runtime settings on {origin} renders ({len(group)} calls, {len(envs)} distinct):")
        for env, count in envs.most_common(3):
            lines.append(f"  x{count}: {env[:400]}")
    return lines


def main(argv):
    if len(argv) < 2:
        print(__doc__)
        return 2
    try:
        rows = load(argv[1])
    except FileNotFoundError:
        print("no probe log written (the probe was not active or no QR was rendered)")
        return 0
    lines = report(rows)
    if "--notices" in argv:
        for chunk in notices(lines):
            print(f"::notice title=qr-probe::{chunk}")
    else:
        print("\n".join(lines))
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv))
