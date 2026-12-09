#!/usr/bin/env python3
"""Reconciles browser-side and server-side POST /session/touch records (CI diagnostics; no secrets are read).

Inputs:
  touch-browser.json  written by capture.mjs: dispatch, response and end times per touch (browser clock, ms)
  touch-server.log    written by the PHP app (TouchTrace): recv / db / done events per request (server clock, ms)
Both run on the same CI machine, so their clocks are compared directly.

Each browser touch is matched to the first unmatched server request whose 'recv' is at or after its dispatch
(minus a small tolerance). Every touch then gets one class:
  COMPLETED           server sent 'done'; the browser finished the request
  BROWSER-LOST-END    server sent 'done'; the browser never recorded the end (page tracker or response delivery)
  SERVER-STALL        server received it; no 'done' was ever written (the handler did not finish)
  NEVER-RECEIVED      no server request matched; the browser never reached the server (queued or aborted)
  BROWSER-FAILED      the browser recorded a failure; the server result is shown alongside
  UNMATCHED-SERVER    a server request matched no browser touch (a touch the browser did not track)

Usage: touch-reconcile.py <touch-browser.json> <touch-server.log>
"""
import collections
import json
import sys

TOLERANCE_MS = 500
MATCH_WINDOW_MS = 60_000


def load_server(path):
    requests = []
    open_by_pid = {}
    try:
        with open(path, encoding="utf-8") as fh:
            events = [json.loads(line) for line in fh if line.strip()]
    except FileNotFoundError:
        return requests
    for e in events:
        pid = e["pid"]
        if e["ev"] == "recv":
            req = {"pid": pid, "recv": e["ms"], "db": None, "done": None, "status": None}
            requests.append(req)
            open_by_pid[pid] = req
        elif pid in open_by_pid:
            req = open_by_pid[pid]
            if e["ev"] == "db":
                req["db"] = e["ms"]
            elif e["ev"] == "done":
                req["done"] = e["ms"]
                req["status"] = e.get("status")
                del open_by_pid[pid]
    return requests


def main(browser_path, server_path):
    with open(browser_path, encoding="utf-8") as fh:
        browser = json.load(fh)
    server = load_server(server_path)
    browser.sort(key=lambda t: t["dispatchMs"])
    used = set()
    pairs = []
    for t in browser:
        match = None
        for i, s in enumerate(server):
            if i in used:
                continue
            if s["recv"] + TOLERANCE_MS < t["dispatchMs"]:
                continue
            if s["recv"] - t["dispatchMs"] > MATCH_WINDOW_MS:
                break
            match = i
            break
        if match is not None:
            used.add(match)
        pairs.append((t, server[match] if match is not None else None))

    counts = collections.Counter()
    lines = []
    for t, s in pairs:
        if t.get("result") and t["result"].startswith("failed"):
            cls = "BROWSER-FAILED"
        elif s is None:
            cls = "NEVER-RECEIVED" if t.get("result") is None else "UNMATCHED-BROWSER-FINISHED"
        elif s["done"] is None:
            cls = "SERVER-STALL"
        elif t.get("result") is None:
            cls = "BROWSER-LOST-END"
        else:
            cls = "COMPLETED"
        counts[cls] += 1
        dispatch_to_recv = None if s is None else round(s["recv"] - t["dispatchMs"])
        recv_to_db = None if s is None or s["db"] is None else round(s["db"] - s["recv"])
        db_to_done = None if s is None or s["done"] is None or s["db"] is None else round(s["done"] - s["db"])
        browser_total = None if t.get("endMs") is None else round(t["endMs"] - t["dispatchMs"])
        lines.append(
            f"{cls}: {t['route']} | browser {t.get('status')} {t.get('result') or 'OPEN'} total={browser_total}ms "
            f"| server status={None if s is None else s['status']} dispatch->recv={dispatch_to_recv}ms "
            f"recv->db={recv_to_db}ms db->done={db_to_done}ms"
        )
    unmatched = [s for i, s in enumerate(server) if i not in used]
    for s in unmatched:
        counts["UNMATCHED-SERVER"] += 1
        lines.append(f"UNMATCHED-SERVER: recv at {s['recv']:.0f} done={'yes' if s['done'] else 'NO'}")

    print(f"touches browser={len(browser)} server={len(server)} server-requests-not-matched={len(unmatched)}")
    for cls in sorted(counts):
        print(f"  {cls}: {counts[cls]}")
    for line in lines:
        print(line)
    return 0


if __name__ == "__main__":
    if len(sys.argv) != 3:
        print(__doc__)
        sys.exit(2)
    sys.exit(main(sys.argv[1], sys.argv[2]))
