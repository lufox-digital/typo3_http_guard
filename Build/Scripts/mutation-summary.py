#!/usr/bin/env python3
# SPDX-License-Identifier: GPL-2.0-or-later
# SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
"""List the mutants that no test noticed, those on changed lines first.

The list informs, the thresholds of Infection decide. GitHub keeps ten warnings
per step. Infection's own annotations fill them in the order of the files, so
that they can miss the lines that a pull request changes.
"""
import argparse
from collections import Counter
import html
import json
from pathlib import Path
import re
import subprocess

RESULTS = {'escaped': 'escaped', 'timeouted': 'timed out', 'uncovered': 'not covered by a test'}
ANNOTATIONS = 10
MAXIMUM_BYTES = 900_000  # GitHub refuses a summary of more than 1 MiB.


def survivors(report, root):
    """Return the unnoticed mutants as (file, line, mutator, result, diff)."""
    found = []
    for key, result in RESULTS.items():
        for entry in report[key]:
            mutator = entry['mutator']
            file = Path(mutator['originalFilePath']).resolve().relative_to(root).as_posix()
            found.append((file, int(mutator['originalStartLine']), mutator['mutatorName'], result, entry['diff'].strip('\n')))
    return sorted(found)


def changed_lines(base, file, root):
    """Return the lines of a file that are newer than the base commit."""
    blame = subprocess.run(['git', 'blame', '--line-porcelain', f'{base}..HEAD', '--', file],
                           cwd=root, capture_output=True, encoding='utf-8', errors='replace', check=True, timeout=60)
    changed, line, old = set(), 0, False
    for entry in blame.stdout.split('\n'):
        if entry.startswith('\t'):
            if not old:
                changed.add(line)
        elif header := re.match(r'[0-9a-f]{40,64} \d+ (\d+)', entry):
            line, old = int(header.group(1)), False
        elif entry == 'boundary':
            old = True
    return changed


def annotation(mutant):
    """Return a warning that GitHub shows at the line in the pull request."""
    file, line, mutator, result, diff = mutant
    message = escape(f'{mutator}, {result}\n{diff}')
    return f'::warning file={escape(file, ":,")},line={line},title=No test notices this mutant::{message}'


def escape(value, also=''):
    """Escape what would end the value or the workflow command."""
    return ''.join(f'%{ord(character):02X}' if character in '%\r\n' + also else character for character in value)


def section(title, mutants, room):
    """Return the Markdown of one list, shortened to the given number of bytes."""
    text = f'\n#### {title}: {len(mutants)}\n'
    size = len(text)
    for index, (file, line, mutator, result, diff) in enumerate(mutants):
        fence = '`' * max(3, 1 + max(map(len, re.findall('`+', diff)), default=0))
        place = html.escape(f'{" ".join(file.split())}:{line}')
        entry = (f'\n<details><summary><code>{place}</code> {html.escape(mutator)}, {result}</summary>\n\n'
                 f'{fence}diff\n{diff}\n{fence}\n\n</details>\n')
        size += len(entry.encode())
        if size > room:
            return f'{text}\nNot shown: {len(mutants) - index}. The artifact `native-mutation-results` has the complete report.\n'
        text += entry
    return text


def main():
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument('--report', type=Path, default=Path('.Build/reports/infection-native.json'))
    parser.add_argument('--base', default='', help='commit to compare with; empty for a complete measurement')
    parser.add_argument('--output', type=Path, required=True, help='file that receives the Markdown')
    parser.add_argument('--root', type=Path, default=Path(__file__).resolve().parents[2])
    arguments = parser.parse_args()
    root = arguments.root.resolve(strict=True)
    path = root / arguments.report
    if not path.is_file():
        print('No mutation report: nothing was measured.')
        return
    report = json.loads(path.read_text(encoding='utf-8'))
    mutants = survivors(report, root)
    count = Counter(mutant[3] for mutant in mutants)
    text = (f'### Mutants that no test noticed: {len(mutants)} of {report["stats"]["totalMutantsCount"]}\n\n'
            f'{", ".join(f"{count[result]} {result}" for result in RESULTS.values())}. '
            'A mutant is listed at the line where its expression starts. This list decides nothing; '
            'the thresholds of the measurement do.\n')
    if arguments.base:
        changed = {file: changed_lines(arguments.base, file, root) for file in {mutant[0] for mutant in mutants}}
        new = [mutant for mutant in mutants if mutant[1] in changed[mutant[0]]]
        rest = [mutant for mutant in mutants if mutant[1] not in changed[mutant[0]]]
        first_of_line = {}
        for mutant in new:
            first_of_line.setdefault(mutant[:2], mutant)
        for mutant in list(first_of_line.values())[:ANNOTATIONS]:
            print(annotation(mutant))
        print(f'::notice title=Mutation measurement::{len(mutants)} mutants were not noticed by a test, '
              f'{len(new)} of them on lines that this change adds or modifies. The job summary lists them.')
        text += section('On lines that this change adds or modifies', new, MAXIMUM_BYTES)
        text += section('On other lines of the same files', rest, MAXIMUM_BYTES - len(text.encode()))
    else:
        text += section('All files', mutants, MAXIMUM_BYTES)
    with arguments.output.open('a', encoding='utf-8') as output:
        output.write(text)


if __name__ == '__main__':
    main()
