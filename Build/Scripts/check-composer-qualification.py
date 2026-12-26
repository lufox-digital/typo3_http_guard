#!/usr/bin/env python3
# SPDX-License-Identifier: GPL-2.0-or-later
# SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
"""Validate supported package ranges and reproducible CI fixture selections."""
import argparse
import ast
import json
from pathlib import Path
import re

ROOT = Path(__file__).resolve().parents[2]
SDK = ('guzzlehttp/guzzle', 'guzzlehttp/promises', 'guzzlehttp/psr7')
CORE = 'typo3/cms-core'
MESSAGE = 'psr/http-message'


def exact_versions(constraint):
    versions = constraint.split('||')
    if any(re.fullmatch(r'\s*\d+\.\d+\.\d+\s*', value) is None for value in versions):
        raise ValueError('runtime constraints must contain exact qualified versions')
    return {value.strip() for value in versions}


def version_tuple(version):
    if re.fullmatch(r'\d+\.\d+\.\d+', version) is None:
        raise ValueError('expected a stable three-component version')
    return tuple(map(int, version.split('.')))


def caret_ranges(constraint):
    # Project manifests use the documented caret notation. This is deliberately
    # not a replacement for Composer's general-purpose constraint parser.
    ranges = []
    for value in constraint.split('||'):
        match = re.fullmatch(r'\s*\^(\d+)\.(\d+)(?:\.(\d+))?\s*', value)
        if match is None:
            raise ValueError('package support must use caret ranges')
        lower = tuple(int(part or 0) for part in match.groups())
        if lower[0] == 0:
            raise ValueError('runtime packages require stable major versions')
        ranges.append((lower, (lower[0] + 1, 0, 0)))
    return ranges


def contains(ranges, version):
    parsed = version_tuple(version)
    return any(lower <= parsed < upper for lower, upper in ranges)


def selected_range(ranges, selection):
    if selection.startswith('^'):
        selected = caret_ranges(selection)
        if len(selected) != 1 or not any(
                lower <= selected[0][0] and selected[0][1] <= upper
                for lower, upper in ranges):
            raise ValueError('CI-selected range is outside package support')
        return selected[0][0]
    if not contains(ranges, selection):
        raise ValueError('CI-selected version is outside package support')
    return version_tuple(selection)


def check_message_rows(root, constraint):
    """Require a unit row for the lowest version of every declared major family of the PSR-7 interfaces."""
    rows = re.search(r'^ +extra-matrix: \|-\n((?: +[\[{].+\n)+)', (root / '.github/workflows/ci.yml').read_text(), re.MULTILINE)
    if rows is None:
        raise ValueError('ci.yml: the matrix rows are not readable')
    selected = {row.get('message') for row in json.loads(rows[1])}
    for lower, _ in caret_ranges(constraint):
        if '.'.join(map(str, lower)) not in selected:
            raise ValueError(f'ci.yml: no row for {MESSAGE} {".".join(map(str, lower))}')


def check_php_rows(root, constraint):
    """Require CI rows for every PHP version from the declared minimum to the newest one that ci.yml lists."""
    ci, verification = ((root / '.github/workflows' / name).read_text() for name in ('ci.yml', 'verification.yml'))
    versions = re.search(r"^ +php-versions: '(.+)'$", ci, re.MULTILINE)
    if versions is None:
        raise ValueError('ci.yml: the list of PHP versions is not readable')
    if re.search(r'^ +matrix-exclude:', ci, re.MULTILINE):
        raise ValueError('ci.yml: an exclusion leaves a declared combination without a row')
    if 'php-version: ${{ matrix.php }}' not in verification:
        raise ValueError('verification.yml: the transport rows do not select their PHP version')
    rows = {'ci.yml': json.loads(versions[1]),
            'verification.yml': re.findall(r"^ +- php: '(.+)'$", verification, re.MULTILINE)}
    (lowest, _), = caret_ranges(constraint)
    newest = max(version_tuple(version + '.0') for version in rows['ci.yml'])
    declared = [f'{lowest[0]}.{minor}' for minor in range(lowest[1], newest[1] + 1)]
    for name, present in rows.items():
        missing = [version for version in declared if version not in present]
        if missing:
            raise ValueError(f'{name}: no row for PHP {", ".join(missing)}')
    return declared


def check(root, core=None, sdk=None, message=None):
    requested = json.loads((root / 'composer.json').read_text())['require']
    check_message_rows(root, requested[MESSAGE])
    if message is not None:
        selected_range(caret_ranges(requested[MESSAGE]), message)
    manifests = [root / 'Build/Fixtures' / cell / 'composer.json'
                 for cell in ('core13g7', 'core13g8', 'core14g7', 'core14g8')]
    required = [json.loads(path.read_text())['require'] for path in manifests]
    cores = set().union(*(exact_versions(row[CORE]) for row in required))
    # This immutable SDK fixture remains the separately qualified 7.15.3 tuple;
    # it is not an installed dependency graph or a classic Core support claim.
    legacy = json.loads((root / 'Build/Fixtures/HistoricalSdk/guzzle7ter.json').read_text())['require']
    recorded = {CORE: cores}
    for package in SDK:
        recorded[package] = set().union(*(exact_versions(row[package]) for row in [*required, legacy]))
    floors = {
        CORE: {13: (13, 4, 12), 14: (14, 3, 0)},
        SDK[0]: {7: (7, 15, 2), 8: (8, 2, 0)},
        SDK[1]: {2: (2, 5, 1), 3: (3, 0, 2)},
        SDK[2]: {2: (2, 13, 0), 3: (3, 1, 0)},
    }
    declared = {}
    for package, versions in recorded.items():
        ranges = caret_ranges(requested[package])
        if {lower[0] for lower, _ in ranges} != set(floors[package]):
            raise ValueError(f'{package}: unsupported or missing major family')
        if any(lower < floors[package][lower[0]] for lower, _ in ranges):
            raise ValueError(f'{package}: range includes an unsupported dependency floor')
        if not all(contains(ranges, version) for version in versions):
            raise ValueError(f'{package}: recorded fixtures fall outside package support')
        declared[package] = ranges
    php_versions = check_php_rows(root, requested['php'])
    if core is not None:
        selected_range(declared[CORE], core)
    if sdk is not None:
        selected = [selected_range(declared[package], value)
                    for package, value in zip(SDK, sdk)]
        if tuple(value[0] for value in selected) not in {(7, 2, 2), (8, 3, 3)}:
            raise ValueError('CI-selected SDK major families are incompatible')

    classic = json.loads((root / 'Build/Fixtures/classic-tarballs.json').read_text())
    assignments = [node for node in ast.parse((root / 'Build/Fixtures/prepare-classic.py').read_text()).body
                   if isinstance(node, ast.Assign)
                   and any(isinstance(target, ast.Name) and target.id == 'RELEASES' for target in node.targets)]
    if len(assignments) != 1:
        raise ValueError('classic release declaration is ambiguous')
    release_rows = ast.literal_eval(assignments[0].value)
    releases = {row[0]: row[1] for row in release_rows.values()}
    if set(classic) != cores or set(releases) != cores:
        raise ValueError('classic release versions differ from qualified Core fixtures')
    for version in cores:
        if classic[version]['sha256'] != releases[version] or classic[version]['url'] != f'https://get.typo3.org/{version}/tar.gz':
            raise ValueError('classic release provenance differs from executable fixture')
    return {'status': 'PASS', 'package_ranges_include_recorded_fixtures': True,
            'php_versions_with_rows': php_versions,
            'recorded_core_versions': sorted(cores),
            'recorded_sdk_tuples': len({tuple(row[package] for package in SDK) for row in [*required, legacy]}),
            'selected_runtime_within_supported_ranges': True if core is not None or sdk is not None else None,
            'classic_provenance_matches': True}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--root', type=Path, default=ROOT)
    parser.add_argument('--core')
    parser.add_argument('--sdk', nargs=3, metavar=('GUZZLE', 'PROMISES', 'PSR7'))
    parser.add_argument('--message')
    arguments = parser.parse_args()
    try:
        report = check(arguments.root, arguments.core, arguments.sdk, arguments.message)
    except (OSError, ValueError, KeyError, TypeError, IndexError, AttributeError, SyntaxError) as error:
        raise SystemExit(f'FAIL: Composer qualification consistency: {error}') from None
    print(json.dumps(report, sort_keys=True))


if __name__ == '__main__':
    main()
