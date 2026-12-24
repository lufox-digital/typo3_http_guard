# SPDX-License-Identifier: GPL-2.0-or-later
# SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
"""Read the workflow files for tests without a YAML library.

actionlint checks the syntax in a job of its own. These functions rely on the
uniform indentation of the files and raise an error when they do not find it.
"""
from pathlib import Path
import re

ROOT = Path(__file__).resolve().parents[2]
WORKFLOWS = ROOT / '.github/workflows'


def text(name):
    return (WORKFLOWS / name).read_text(encoding='utf-8')


def jobs(name):
    """Return the text of every job by its ID, in the order of the file."""
    parts = re.split(r'^jobs:\n', text(name), flags=re.MULTILINE)
    if len(parts) != 2 or re.search(r'^[^\s#]', parts[1], flags=re.MULTILINE):
        raise ValueError(f'{name}: expected "jobs:" as the last top-level key')
    blocks = re.split(r'^  ([A-Za-z_][\w-]*):\n', parts[1], flags=re.MULTILINE)
    if len(blocks) < 3 or re.search(r'^\s*[^\s#]', blocks[0], flags=re.MULTILINE):
        raise ValueError(f'{name}: no job found')
    return dict(zip(blocks[1::2], blocks[2::2]))


def needs(job):
    """Return the job IDs that a job waits for."""
    match = re.search(r'^    needs:(.*)\n((?:      - .*\n)*)', job, flags=re.MULTILINE)
    if match is None:
        return []
    inline, block = match.groups()
    found = re.findall(r'[\w-]+', inline) + re.findall(r'^      - ([\w-]+)$', block, flags=re.MULTILINE)
    if not found:
        raise ValueError('A job has an empty or unreadable "needs"')
    return found


def step(name, title):
    """Return the text of the only step with this title."""
    lines = text(name).splitlines(keepends=True)
    starts = [index for index, line in enumerate(lines) if line.strip() == f'- name: {title}']
    if len(starts) != 1:
        raise ValueError(f'{name}: expected one step "{title}", found {len(starts)}')
    indent = _indent(lines[starts[0]])
    block = [lines[starts[0]]]
    for line in lines[starts[0] + 1:]:
        if line.strip() and _indent(line) <= indent:
            break
        block.append(line)
    return ''.join(block)


def shell(name, title):
    """Return the literal shell block of a step as GitHub would run it."""
    lines = step(name, title).splitlines(keepends=True)
    starts = [index for index, line in enumerate(lines) if line.strip() == 'run: |']
    if len(starts) != 1:
        raise ValueError(f'{name}: step "{title}" has no literal shell block')
    indent = _indent(lines[starts[0]]) + 2
    content = []
    for line in lines[starts[0] + 1:]:
        if line.strip() and _indent(line) < indent:
            break
        content.append(line[indent:] if line.strip() else '\n')
    if not ''.join(content).strip():
        raise ValueError(f'{name}: step "{title}" has an empty shell block')
    return ''.join(content)


def required_workflows():
    """Return the workflows that must have succeeded before a release."""
    listed = re.search(r'^WORKFLOWS=\(([^)]+)\)$', shell('release-gate.yml', RELEASE_GATE_STEP), flags=re.MULTILINE)
    if listed is None:
        raise ValueError('release-gate.yml: the list of required workflows is missing')
    return listed.group(1).split()


RELEASE_GATE_STEP = 'Require a commit of main with successful push runs'


def _indent(line):
    return len(line) - len(line.lstrip())
