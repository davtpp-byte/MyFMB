#!/usr/bin/env python3
"""Isolation of the setup-QR first-render behaviour, native PHP (CI only). Prints counts and worker identities.

Starts the PHP built-in server with the same worker count as the visual job (PHP_CLI_SERVER_WORKERS=4), calls the
router N times per mode, and compares each served output hash with a fresh CLI process rendering the same URI.
Nothing secret is printed: the URIs and secrets stay in memory; output is counts, booleans and worker identities.
"""
import collections
import json
import os
import socket
import subprocess
import sys
import time
import urllib.request

ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), "..", "..", ".."))
HERE = os.path.dirname(os.path.abspath(__file__))
PORT = 8099
N = int(os.environ.get("ISO_N", "60"))


def notice(msg):
    print(f"::notice title=qr-isolation::{msg}", flush=True)


def wait_port(port, timeout=30):
    end = time.time() + timeout
    while time.time() < end:
        with socket.socket() as s:
            if s.connect_ex(("127.0.0.1", port)) == 0:
                return True
        time.sleep(0.2)
    return False


def reference(uri):
    out = subprocess.run(["php", os.path.join(HERE, "reference.php"), uri], capture_output=True, text=True, cwd=ROOT)
    return out.stdout.strip() if out.returncode == 0 else None


def main():
    env = dict(os.environ, PHP_CLI_SERVER_WORKERS="4")
    server = subprocess.Popen(
        ["php", "-S", f"127.0.0.1:{PORT}", os.path.join(HERE, "render.php")],
        cwd=ROOT, env=env, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
    )
    try:
        if not wait_port(PORT):
            notice("server did not start")
            return 1
        notice(f"native PHP {subprocess.run(['php', '-r', 'echo PHP_VERSION;'], capture_output=True, text=True).stdout}; "
               f"built-in server workers=4; {N} requests per mode")
        for mode in ("first", "after-other", "begin-crypto", "db-begin", "db-pending"):
            rows = []
            errors = 0
            seen_refs = globals().setdefault("seen_refs", set())
            for _ in range(N):
                try:
                    with urllib.request.urlopen(f"http://127.0.0.1:{PORT}/?mode={mode}", timeout=30) as r:
                        body = json.loads(r.read().decode("utf-8"))
                except Exception:
                    errors += 1
                    continue
                ref = reference(body["uri"])
                seen_refs.add(ref)
                rows.append({
                    "match": ref is not None and ref == body["outSha"],
                    "pid": body["pid"],
                    "start": body["procStartTicks"],
                    "n": body["requestsInWorker"],
                    "php": body["phpVersion"],
                })
                del body
            mism = [r for r in rows if not r["match"]]
            workers = collections.Counter((r["pid"], r["start"]) for r in rows)
            first_in_worker_bad = sum(1 for r in mism if r["n"] == 1)
            # One notice per mode: GitHub keeps about ten annotations per step, so every mode must fit in one.
            notice(f"mode={mode} requests={len(rows)} errors={errors} matches={len(rows) - len(mism)} "
                   f"mismatches={len(mism)} mismatchRequestNos={dict(collections.Counter(r['n'] for r in mism))} "
                   f"firstInWorkerMismatches={first_in_worker_bad} workers={len(workers)} "
                   f"maxStaticCounterSeenInOneWorker={max((r['n'] for r in rows), default=0)} "
                   f"requestsPerWorker={sorted(workers.values(), reverse=True)[:6]} php={sorted({r['php'] for r in rows})}")
        # Fresh processes only (no server): the reference renders the same way each time.
        fresh = []
        for _ in range(10):
            uri_probe = "otpauth://totp/isolation-fresh:isolation%40example.test?secret=JBSWY3DPEHPK3PXP&issuer=FMB&algorithm=SHA1&digits=6&period=30"
            fresh.append(reference(uri_probe))
        notice(f"fresh CLI processes, same fixed URI: distinct={len(set(fresh))} of {len(fresh)}; "
               f"distinct across modes={len(seen_refs)}")
    finally:
        server.terminate()
        try:
            server.wait(timeout=10)
        except subprocess.TimeoutExpired:
            server.kill()
    return 0


if __name__ == "__main__":
    sys.exit(main())
