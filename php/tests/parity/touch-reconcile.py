#!/usr/bin/env python3
"""Reconciles browser-side and server-side POST /session/touch records by request id (CI diagnostics; no secrets read).

Inputs:
  touch-browser.json  written by capture.mjs. One record per touch, keyed by the X-Request-Id the page sent, with
                      the stages the page itself observed: dispatch, response headers, body read, JSON parse, and the
                      id the server echoed back.
  touch-server.log    written by the PHP app (TouchTrace): 'recv', 'db' and 'done' events per request, each with 'rid'.

Matching is by request id only. Each browser touch gets one class:
  COMPLETED           server wrote 'done'; the page read the body, parsed the JSON, and the echoed id and status agree
  NEVER-RECEIVED      the server never logged 'recv' for this id (the request did not reach PHP)
  SERVER-STALL        the server logged 'recv' and 'done' is missing (the handler did not finish)
  BROWSER-FAILED      the page's fetch rejected (error recorded) and the server did write 'done'
  NO-HEADERS          server 'done' exists; the page's fetch never resolved (response headers not seen by the page)
  BODY-OPEN           headers arrived; the body was never read to the end in the page
  BAD-JSON            body read; it is not the JSON the server wrote, or 'ok' disagrees with the server
  ECHO-MISMATCH       the response's X-Request-Id is not the id that was sent (wrong response read)
  UNINSTRUMENTED      the server logged a request id that the page never reported (not a page touch)
  BROWSER-UNWRAPPED   the page sent a touch without the wrapper's id; the server can only match it by time and referrer
  SERVER-NO-ID        the server received a touch with no id (listed with its referring path and browser family)
A SERVER-NO-ID request with 'done' written is not a stall: the server completed it.

Usage: touch-reconcile.py <touch-browser.json> <touch-server.log>
"""
import collections
import json
import sys


def load_server(path):
    server = {}
    order = []
    try:
        with open(path, encoding="utf-8") as fh:
            events = [json.loads(line) for line in fh if line.strip()]
    except FileNotFoundError:
        return server, order
    for e in events:
        rid = e.get("rid") or ""
        if e["ev"] == "recv":
            rec = server.setdefault(rid, {"recv": None, "db": None, "done": None, "status": None, "n": 0})
            rec["recv"] = e["ms"]
            rec["n"] += 1
            order.append(rid)
        elif rid in server:
            if e["ev"] == "db":
                server[rid]["db"] = e["ms"]
            elif e["ev"] == "done":
                server[rid]["done"] = e["ms"]
                server[rid]["status"] = e.get("status")
    return server, order


def classify(t, s):
    if s is None:
        return "NEVER-RECEIVED"
    if s["done"] is None:
        return "SERVER-STALL"
    if t.get("error"):
        return "BROWSER-FAILED"
    if t.get("headersMs") is None:
        return "NO-HEADERS"
    if t.get("bodyMs") is None:
        return "BODY-OPEN"
    if t.get("echoRid") != t["rid"]:
        return "ECHO-MISMATCH"
    if not t.get("jsonOk"):
        return "BAD-JSON"
    if t.get("status") != s["status"]:
        return "BAD-JSON"
    return "COMPLETED"


def main(browser_path, server_path):
    with open(browser_path, encoding="utf-8") as fh:
        browser = json.load(fh)
    server, order = load_server(server_path)
    counts = collections.Counter()
    lines = []
    seen = set()
    tracked = [t for t in browser if t.get("rid")]
    unwrapped = [t for t in browser if not t.get("rid")]
    for t in sorted(tracked, key=lambda x: x.get("dispatchMs") or 0):
        rid = t["rid"]
        s = server.get(rid)
        if s is not None:
            seen.add(rid)
        cls = classify(t, s)
        counts[cls] += 1
        if s and s["recv"] is not None and t.get("dispatchMs") is not None:
            lines.append(f"{cls}: {t.get('route')} dispatch->recv {round(s['recv'] - t['dispatchMs'])}ms "
                         f"recv->done {None if s['done'] is None else round(s['done'] - s['recv'])}ms "
                         f"status browser={t.get('status')} server={s['status']} "
                         f"body={t.get('bytes')}B")
        else:
            lines.append(f"{cls}: {t.get('route')} (no server record)")
    # Requests the server received without any id. Attributed by time to the browser's id-less touches, if any.
    no_id = [rid for rid in order if rid == ""]
    server_no_id = []
    for i, rid in enumerate(order):
        if rid == "":
            server_no_id.append(i)
    for u in unwrapped:
        counts["BROWSER-UNWRAPPED"] += 1
    for n_idx, idx in enumerate(server_no_id):
        counts["SERVER-NO-ID"] += 1
    for rid in order:
        if rid and rid not in seen:
            counts["UNINSTRUMENTED"] += 1
            lines.append(f"UNINSTRUMENTED: server request id not reported by any page touch")
    print(f"touches tracked={len(tracked)} server-requests={len(order)} matched={len(seen)} "
          f"(ids are compared exactly); browser-unwrapped={len(unwrapped)} server-no-id={len(no_id)}")
    for cls in sorted(counts):
        print(f"  {cls}: {counts[cls]}")
    for line in lines:
        print(line)
    # Attribution of the id-less requests: the server's own record (path of the referring page, browser family,
    # time and the processing outcome) beside the browser's id-less touch (route and dispatch time).
    for u in unwrapped:
        print(f"BROWSER-UNWRAPPED: route={u.get('route')} dispatch={u.get('dispatchMs')}")
    server_events = load_server_events(server_path)
    for ev in server_events:
        if ev.get("rid") == "":
            print(f"SERVER-NO-ID: ref={ev.get('ref')!r} ua={ev.get('ua')!r} recv={ev['ms']:.0f} "
                  f"done={'yes' if ev.get('done') else 'NO'}")


def load_server_events(path):
    """Per request without an id: the referring path and browser family as the server logged them, and whether 'done' followed."""
    out = []
    try:
        with open(path, encoding="utf-8") as fh:
            events = [json.loads(line) for line in fh if line.strip()]
    except FileNotFoundError:
        return out
    open_by_pid = {}
    for e in events:
        if e["ev"] == "recv":
            rec = {"ms": e["ms"], "rid": e.get("rid") or "", "ref": e.get("ref"), "ua": e.get("ua"), "done": False}
            out.append(rec)
            open_by_pid[e["pid"]] = rec
        elif e["ev"] == "done" and e["pid"] in open_by_pid:
            open_by_pid[e["pid"]]["done"] = True
            del open_by_pid[e["pid"]]
    return out


if __name__ == "__main__":
    if len(sys.argv) != 3:
        print(__doc__)
        sys.exit(2)
    main(sys.argv[1], sys.argv[2])
