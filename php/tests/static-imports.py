#!/usr/bin/env python3
"""Static check for PHP under php/app/src: every `Name::` reference in code (comments ignored) must resolve to a
`use` import, a class declared in the same file, a built-in, or a class file in the same namespace directory.
Parse-only lint does not catch a missing import, which fails only at runtime (for example Fmb\\Qr in AuthController).
Exit 1 on any finding. Usage: python3 php/tests/static-imports.py
"""
import glob
import os
import re
import sys

ROOT = os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', 'app')
BUILTIN = {'self', 'static', 'parent', 'Exception', 'Throwable', 'DateTimeImmutable', 'DateTimeZone', 'DateTime', 'PDO',
           'PDOException', 'RuntimeException', 'LogicException', 'InvalidArgumentException', 'Closure', 'ArrayObject',
           'JsonException', 'Error', 'ErrorException', 'Stringable', 'stdClass', 'DateInterval', 'Traversable', 'Countable',
           'Generator', 'UnexpectedValueException'}


def strip_comments(src):
    src = re.sub(r'/\*.*?\*/', '', src, flags=re.S)
    return re.sub(r'(?m)^\s*//.*$', '', src)


findings = []
for f in sorted(glob.glob(os.path.join(ROOT, 'src', '**', '*.php'), recursive=True)):
    raw = open(f, encoding='utf8').read()
    code = strip_comments(raw)
    m0 = re.search(r'^namespace\s+([\w\\]+);', raw, re.M)
    ns = m0.group(1) if m0 else ''
    imports = {(m.group(2) or m.group(1).split('\\')[-1]) for m in re.finditer(r'^use\s+([\w\\]+?)(?:\s+as\s+(\w+))?;', raw, re.M)}
    declared = set(re.findall(r'^(?:final |abstract )?(?:class|interface|trait|enum)\s+(\w+)', code, re.M))
    nsdir = os.path.join(ROOT, 'src', *ns.split('\\')) if ns.startswith('Fmb') else None
    for name in sorted(set(re.findall(r'(?<![\\\w$>:])([A-Z]\w*)::', code))):
        if name in imports or name in declared or name in BUILTIN:
            continue
        if nsdir and os.path.isfile(os.path.join(nsdir, name + '.php')):
            continue
        findings.append(f'{os.path.relpath(f, ROOT)} (namespace {ns}): {name}::')

for line in findings:
    print('UNIMPORTED ' + line)
print(f'checked {len(glob.glob(os.path.join(ROOT, "src", "**", "*.php"), recursive=True))} files; findings {len(findings)}')
sys.exit(1 if findings else 0)
