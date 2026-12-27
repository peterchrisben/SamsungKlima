#!/usr/bin/env python3
"""Checks the locale.json of every module: each English text has a German translation (and nothing else).

Texts come from Translate(…) and BoolDisplay(…) in module.php, from caption/confirm in form.json and – where they
are used – from the constants of the catalogue, PUSH_MESSAGES and the traits. Call: python3 tests/check_locale.py
"""
import json
import re
import sys
from pathlib import Path

root = Path(__file__).resolve().parent.parent
catalog = (root / 'libs' / 'SamsungKlimaCatalog.php').read_text(encoding='utf-8')
STR = r"'((?:[^'\\]|\\.)*)'"


def const(name):
    return re.search(r'const ' + name + r'\s*=\s*\[(.*?)\];', catalog, re.S).group(1)


def texts_of(php):
    texts = set()
    for m in re.finditer(r'->Translate\(', php):        # everything quoted up to the closing bracket
        depth, i = 1, m.end()
        while depth:
            if php[i] == "'":
                i = re.compile(STR).match(php, i).end()
                continue
            depth += {'(': 1, ')': -1}.get(php[i], 0)
            i += 1
        inner = php[m.end():i - 1]
        if '[' not in inner:
            texts.update(re.findall(STR, inner))
    for m in re.finditer(r'BoolDisplay\(' + STR + r',\s*' + STR + r'\)', php):
        texts.update(m.groups())
    if 'SamsungKlimaCatalog::MODES' in php:
        texts.update(re.findall(STR, const('MODES')))
    for name in ('CONNECTIONS', 'STATES', 'OFF_TIMES'):
        if 'SamsungKlimaCatalog::' + name in php:
            texts.update(re.findall(STR, const(name)))
    if 'SamsungKlimaCatalog::FANS' in php:
        texts.update(re.findall(STR, const('FANS')) + re.findall(STR, const('SWINGS')))
        texts.update(re.findall(r"const GROUP_\w+\s*=\s*" + STR, catalog))
        texts.update(m for m in re.findall(r"self::GROUP_\w+, " + STR, catalog))
        texts.update(['Room %s', 'Target %s'])
    return {t.replace("\\'", "'") for t in texts}


def walk(node, texts):
    if isinstance(node, dict):
        for key in ('caption', 'confirm', 'closeCaption'):
            if isinstance(node.get(key), str) and node[key]:
                texts.add(node[key])
        for value in node.values():
            walk(value, texts)
    elif isinstance(node, list):
        for value in node:
            walk(value, texts)


errors, total = [], 0
for module in sorted(p.parent for p in root.glob('*/module.json')):
    php = (module / 'module.php').read_text(encoding='utf-8')
    texts = texts_of(php)
    for trait in re.findall(r'^    use (SamsungKlima\w+);', php, re.M):
        texts |= texts_of((root / 'libs' / (trait + '.php')).read_text(encoding='utf-8'))
    push = re.search(r'const PUSH_MESSAGES\s*=\s*\[(.*?)\n    \];', php, re.S)
    if push:  # every string of an entry, without the names of the messages
        texts.update(t for t, arrow in re.findall(STR + r'(\s*=>)?', push.group(1)) if not arrow)
    walk(json.loads((module / 'form.json').read_text(encoding='utf-8')), texts)
    total += len(texts)
    tr = json.loads((module / 'locale.json').read_text(encoding='utf-8')).get('translations', {})
    if set(tr) != {'de'}:
        errors.append(f"{module.name}: locale.json darf nur 'de' enthalten")
    de = tr.get('de', {})
    errors += [f'{module.name}: fehlt in de: {t!r}' for t in sorted(texts) if t not in de]
    errors += [f'{module.name}: Umlaut im englischen Text: {t!r}' for t in sorted(texts) if re.search('[äöüÄÖÜß]', t.replace('Samsung Klima Gerät', '').replace('{Gerät}', ''))]
    errors += [f'{module.name}: überzählig in de: {t!r}' for t in sorted(set(de) - texts)]
    errors += [f'{module.name}: Platzhalter verschieden: {t!r}' for t, g in de.items() if re.findall('%[sd%]', t) != re.findall('%[sd%]', g)]

for e in errors:
    print('FEHLER:', e)
print(f'{total} Texte geprüft, {len(errors)} Fehler')
sys.exit(1 if errors else 0)
