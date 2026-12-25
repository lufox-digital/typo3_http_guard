#!/usr/bin/env python3
# SPDX-License-Identifier: GPL-2.0-or-later
# SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
"""Fail when Infection measured nothing although the named classes contain code.

When no test runs any of the named classes, Infection ends successfully and
writes no report. The coverage of the same tests tells such a class from an
interface, which contains nothing that a test could run.

Name the Clover report and the classes. Without a class the measurement covered
all of Classes/, and a report is always required.
"""
import argparse
from pathlib import Path
from defusedxml import ElementTree

REPORT = Path(__file__).resolve().parents[2] / '.Build/reports/infection-native-summary.json'


def with_code(coverage, classes):
    """Return the classes with statements, and those that the coverage does not know."""
    entries = ElementTree.parse(coverage, forbid_dtd=True).iterfind('.//file')
    statements = {entry.get('name'): int(entry.find('metrics').get('statements')) for entry in entries}
    return [name for name in classes if statements.get(name) != 0]


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('coverage', type=Path)
    parser.add_argument('classes', nargs='*')
    arguments = parser.parse_args()
    if REPORT.is_file():
        return
    if not arguments.classes:
        raise SystemExit('Infection wrote no report of the complete measurement.')
    if untested := with_code(arguments.coverage, arguments.classes):
        raise SystemExit('No test runs any of the changed classes, so nothing was measured: ' + ', '.join(untested))
    print('The changed classes contain nothing that a test could run; there is nothing to measure.')


if __name__ == '__main__':
    main()
