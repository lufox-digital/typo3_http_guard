#!/usr/bin/env python3
# SPDX-License-Identifier: GPL-2.0-or-later
# SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
"""Compare the bundled address registers with those that IANA publishes today.

The rules of the guard come from the bundled copies. A new special-purpose block
counts as public until they contain it, and a newly allocated IPv6 block is
refused. IANA also changes names, dates and references; these do not matter here.
"""
import json
from pathlib import Path
import sys
import urllib.request

from defusedxml import ElementTree

CORPUS = Path(__file__).resolve().parents[2] / 'Resources/Private/HttpGuard/data/security-corpus'
NAMESPACE = '{http://www.iana.org/assignments}'


def blocks(xml):
    """Return the status and the reachability of every address block in a register."""
    found = {}
    for record in ElementTree.fromstring(xml, forbid_dtd=True).iter(NAMESPACE + 'record'):
        values = {name: ' '.join(''.join(node.itertext()).split())
                  for name in ('address', 'prefix', 'status', 'global')
                  if (node := record.find(NAMESPACE + name)) is not None}
        block = values.pop('address', None) or values.pop('prefix', None)
        if not block or not values:
            raise ValueError('a record has no address block or no status')
        found[block] = ', '.join(f'{name}: {value}' for name, value in values.items())
    if not found:
        raise ValueError('no address block found')
    return found


def download(url):
    if not url.startswith('https://www.iana.org/assignments/'):
        raise ValueError(f'not a register of IANA: {url}')
    # Only the fixed HTTPS origin above; the address comes from a committed file.
    # nosemgrep: python.lang.security.audit.dynamic-urllib-use-detected.dynamic-urllib-use-detected
    with urllib.request.urlopen(url, timeout=60) as answer:
        return answer.read()


def differences(old, new):
    """Return one line for every block that was added, removed or changed."""
    lines = []
    for block in sorted(old.keys() | new.keys()):
        if block not in old:
            lines.append(f'added: {block} ({new[block]})')
        elif block not in new:
            lines.append(f'removed: {block} ({old[block]})')
        elif old[block] != new[block]:
            lines.append(f'changed: {block} ({old[block]}; now {new[block]})')
    return lines


def main():
    sources = json.loads((CORPUS / 'sources.json').read_text(encoding='utf-8'))['sources']
    registers = [source for source in sources if source['id'].startswith('iana-')]
    if not registers:
        raise ValueError('sources.json names no register of IANA')
    changed = False
    for register in registers:
        bundled = blocks((CORPUS / register['file']).read_bytes())
        found = differences(bundled, blocks(download(register['url'])))
        changed = changed or bool(found)
        print(f'{register["id"]}: {len(bundled)} blocks bundled, {len(found) or "none"} different')
        for line in found:
            print('  ' + line)
    if changed:
        print(f'Renew the bundled registers as {CORPUS.name}/README.md describes.', file=sys.stderr)
    return int(changed)


if __name__ == '__main__':
    try:
        sys.exit(main())
    except (OSError, ValueError, KeyError, ElementTree.ParseError) as error:
        print(f'The address registers were not compared: {error}', file=sys.stderr)
        sys.exit(2)
