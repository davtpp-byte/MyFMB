#!/usr/bin/env python3
"""Helpers for the install simulation (CI service only). Subcommands:

  manifest <increment.zip> <tree-root>   copies each SHA256SUMS entry from the ZIP to its cPanel destination under
                                         tree-root (fmb-app/... and public_html/fmb.com/...), then checks every copied
                                         file's SHA-256 against the ZIP's SHA256SUMS.txt. Prints the copied paths.
  changed <backup-root> <tree-root>      prints the relative paths that differ between the two trees (added, removed or
                                         content-changed), one per line.
  check-manifest <increment.zip> <changed-list> <before-fmb-app> <before-public> <identical-ok-list>
                                         fails unless the changed paths are exactly the manifest entries whose content
                                         differed BEFORE the install. A manifest entry that was already byte-identical
                                         before the install is allowed only if it is listed in <identical-ok-list>
                                         (the notifications-only files that the baseline already carries).
"""
import hashlib, os, shutil, sys, zipfile

def sha(data: bytes) -> str:
    return hashlib.sha256(data).hexdigest()

def dest_for(entry: str, root: str) -> tuple[str, str]:
    """Maps a SHA256SUMS destination (~/fmb-app/... or ~/public_html/fmb.com/...) to (zip member, path under root)."""
    if entry.startswith('~/fmb-app/'):
        rel = entry[len('~/fmb-app/'):]
        return 'fmb-app/' + rel, os.path.join(root, 'fmb-app', rel)
    if entry.startswith('~/public_html/fmb.com/'):
        rel = entry[len('~/public_html/fmb.com/'):]
        return 'fmb.com/' + rel, os.path.join(root, 'public_html', 'fmb.com', rel)
    raise SystemExit(f'unexpected destination {entry}')

def manifest(zip_path: str, root: str) -> int:
    z = zipfile.ZipFile(zip_path)
    lines = [l for l in z.read('SHA256SUMS.txt').decode().splitlines() if l.strip()]
    for line in lines:
        expected, entry = line.split(None, 1)
        member, dest = dest_for(entry.strip(), root)
        data = z.read(member)
        if sha(data) != expected:
            raise SystemExit(f'ZIP member {member} does not match its SHA256SUMS entry')
        os.makedirs(os.path.dirname(dest), exist_ok=True)
        with open(dest, 'wb') as fh:
            fh.write(data)
        with open(dest, 'rb') as fh:
            if sha(fh.read()) != expected:
                raise SystemExit(f'installed file {dest} differs from the manifest')
        print('installed', entry.strip())
    print(f'manifest entries installed and verified: {len(lines)}')
    return len(lines)

def tree(root: str) -> dict:
    out = {}
    for base, _, files in os.walk(root):
        for f in files:
            full = os.path.join(base, f)
            rel = os.path.relpath(full, root)
            with open(full, 'rb') as fh:
                out[rel] = sha(fh.read())
    return out

def changed(backup: str, current: str) -> list:
    a, b = tree(backup), tree(current)
    names = sorted(set(a) | set(b))
    return [n for n in names if a.get(n) != b.get(n)]

def check_manifest(zip_path: str, changed_list: list, before_fmb: str, before_public: str, identical_ok: list) -> None:
    z = zipfile.ZipFile(zip_path)
    before_tree = {}
    for rel, digest in tree(before_fmb).items():
        before_tree['fmb-app/' + rel] = digest
    for rel, digest in tree(before_public).items():
        before_tree['public_html/fmb.com/' + rel] = digest
    manifest_hash = {}
    for line in z.read('SHA256SUMS.txt').decode().splitlines():
        if not line.strip():
            continue
        digest, entry = line.split(None, 1)
        entry = entry.strip()
        if entry.startswith('~/fmb-app/'):
            key = 'fmb-app/' + entry[len('~/fmb-app/'):]
        else:
            key = 'public_html/fmb.com/' + entry[len('~/public_html/fmb.com/'):]
        manifest_hash[key] = digest
    # Entries that were already byte-identical before the install are not "changed" by it.
    already = sorted(k for k, d in manifest_hash.items() if before_tree.get(k) == d)
    expected = set(manifest_hash) - set(already)
    got = set(changed_list)
    extra, missing = sorted(got - expected), sorted(expected - got)
    if extra or missing:
        raise SystemExit(f'changed files outside the manifest: {extra}; manifest files not changed: {missing}')
    unexpected_identical = sorted(set(already) - set(identical_ok))
    if unexpected_identical:
        raise SystemExit(f'manifest files already identical before the install (not allowed): {unexpected_identical}')
    print(f'changed files match the manifest exactly: {len(got)}; already identical before install: {already}')

if __name__ == '__main__':
    cmd = sys.argv[1]
    if cmd == 'manifest':
        manifest(sys.argv[2], sys.argv[3])
    elif cmd == 'changed':
        for name in changed(sys.argv[2], sys.argv[3]):
            print(name)
    elif cmd == 'check-manifest':
        with open(sys.argv[3]) as fh:
            changed_list = [l.strip() for l in fh if l.strip()]
        identical_ok = [x for x in (sys.argv[6] if len(sys.argv) > 6 else "").split() if x]
        check_manifest(sys.argv[2], changed_list, sys.argv[4], sys.argv[5], identical_ok)
    else:
        raise SystemExit('unknown command')
