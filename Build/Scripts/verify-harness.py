#!/usr/bin/env python3
# SPDX-License-Identifier: GPL-2.0-or-later
# SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
"""Validate project-specific agent pointers and real local/CI entry points."""
import ast
import json
import os
from pathlib import Path
import re
import shlex
import shutil
import subprocess
import sys

ROOT = Path(__file__).resolve().parents[2]
COMMAND_DOCUMENTS = ('AGENTS.md', 'CONTRIBUTING.md', 'CONTRIBUTING.de.md', 'README.md', 'README.de.md',
                     'Build/Fixtures/README.md',
                     'Documentation/Development/Index.rst',
                     'Documentation/Localization.de_DE/Development/Index.rst')
COMPOSER_BUILT_IN = {'install', 'require'}
ENTRY_POINT = re.compile(r'(?:composer|make) [a-z]|(?:python3 |bash )?(?:Build|Tests)/\S+\.(?:py|sh)\b')
# Ends a script as soon as its own parser has accepted the documented arguments.
# "--help" would end it before a missing required option is noticed.
PARSE_ONLY = '''
import argparse, runpy, sys
accept = argparse.ArgumentParser.parse_args

def parse_args(self, *arguments, **options):
    accept(self, *arguments, **options)
    raise SystemExit(0)

argparse.ArgumentParser.parse_args = parse_args
del sys.argv[0]
runpy.run_path(sys.argv[0], run_name='__main__')
'''


def require(condition, label):
    if not condition:
        raise ValueError(label)


def run_commands(workflow):
    """Read run scalars only; workflow YAML syntax is separately actionlint-gated."""
    lines = workflow.splitlines()
    commands = []
    for position, line in enumerate(lines):
        match = re.fullmatch(r'(\s+)(?:-\s+)?run:\s*(.*)', line)
        if match is None:
            continue
        indent, value = match.groups()
        if value in {'|', '|-', '|+', '>', '>-', '>+'}:
            block = []
            for candidate in lines[position + 1:]:
                if candidate.strip() and len(candidate) - len(candidate.lstrip()) <= len(indent):
                    break
                block.append(candidate.strip())
            commands.append('\n'.join(block))
        else:
            commands.append(value.strip('"\''))
    return commands


def composer_commands(document):
    """Read closed inline commands without overlapping regex repetitions."""
    snippets = re.findall(r'`composer ([a-zA-Z0-9:_-][^`]*)`', document)
    return [re.match(r'[a-zA-Z0-9:_-]+', snippet).group() for snippet in snippets]


def documented_commands(document):
    """Return the commands in shell blocks and inline code that call an entry point of this repository."""
    text = re.sub(r'\\\n\s*', ' ', document)
    blocks = re.findall(r'(?ms)^```(?:bash|sh)\n(.*?)^```', text)
    blocks += [block for _, block in re.findall(r'(?m)^( *)\.\. code-block:: bash\n((?:(?:\1 +\S.*)?\n)+)', text)]
    commands = [line.strip() for block in blocks for line in block.splitlines()]
    commands += re.findall(r'`([^`\n]+)`', re.sub(r'(?ms)^```.*?^```', '', text))
    return [command for command in commands if ENTRY_POINT.match(command)]


def run_probe(command, call):
    """Run a harmless form of a documented command and return its output."""
    result = subprocess.run(call, cwd=ROOT, text=True, capture_output=True, timeout=30)
    reason = (result.stderr.strip().splitlines() or [f'exit {result.returncode}'])[-1]
    require(result.returncode == 0, f'Documented command does not start: {command}: {reason}')
    return result.stdout


def require_start(command, scripts):
    """Require that a command exists and accepts its arguments, without letting it do its work."""
    program, *arguments = shlex.split(command, comments=True)
    if program == 'composer':
        follow_composer(arguments[0], scripts)
    elif program == 'make':
        for line in run_probe(command, ['make', '--dry-run', *arguments]).splitlines():
            follow_command(line, scripts)
    else:
        script, options = (program, arguments) if '/' in program else (arguments[0], arguments[1:])
        require((ROOT / script).is_file(), f'Documented script is missing: {script}')
        if script.endswith('.sh'):
            require(program == 'bash' or os.access(ROOT / script, os.X_OK), f'Documented script is not executable: {script}')
            require_shell_options(command, script, options)
        else:
            require_python_options(command, program, script, options)


def follow_composer(name, scripts):
    if name in COMPOSER_BUILT_IN:
        return
    require(name in scripts, f'Undeclared Composer command: {name}')
    entries = scripts[name]
    for entry in [entries] if isinstance(entries, str) else entries:
        # "@name" calls another script of composer.json.
        follow_command('composer ' + entry[1:] if entry[1:] in scripts else entry, scripts)


def require_shell_options(command, script, options):
    run_probe(command, ['bash', '-n', script])
    if 'getopts' not in (ROOT / script).read_text(encoding='utf-8'):
        return
    options = options[:options.index('--')] if '--' in options else options
    usage = run_probe(command, ['bash', script, *options, '-h'])
    require('-s' not in options or options[options.index('-s') + 1] in re.split(r'[\s|]+', usage),
            f'Documented suite does not exist: {command}')


def require_python_options(command, program, script, options):
    source = ast.parse((ROOT / script).read_text(encoding='utf-8'), script)
    imported = {alias.name for node in source.body if isinstance(node, ast.Import) for alias in node.names}
    # Without a parser a script would do its work here, and this one would call itself.
    if program == 'python3' and 'argparse' in imported:
        run_probe(command, [sys.executable, '-c', PARSE_ONLY, script, *options])
    else:
        require(not options, f'Documented script takes no arguments: {command}')


def follow_command(command, scripts):
    if ENTRY_POINT.match(command):
        require_start(command, scripts)


def check():
    agents = ROOT / 'AGENTS.md'
    require(agents.is_file(), 'AGENTS.md missing')
    text = agents.read_text(encoding='utf-8')
    require(0 < len(text.splitlines()) < 150, 'AGENTS.md must stay below 150 lines')
    for heading in ('Overview', 'Setup', 'Commands', 'Architecture', 'Testing', 'Boundaries'):
        require(f'## {heading}\n' in text, f'Missing agent section: {heading}')
    require(re.search(r'\{\{[A-Z_]+\}\}', text) is None, 'Unresolved agent placeholder')
    for relative in ('AGENTS.md', '.github/copilot-instructions.md'):
        document = ROOT / relative
        for link in re.findall(r'\]\(([^)]+)\)', document.read_text(encoding='utf-8')):
            if link.startswith(('https://', 'http://', '#')):
                continue
            target = (document.parent / link.split('#', 1)[0]).resolve()
            require(target.is_relative_to(ROOT.resolve()) and target.exists(), f'Broken agent pointer: {relative}')
    manifest = json.loads((ROOT / 'composer.json').read_text())
    scripts = manifest.get('scripts', {})
    for command in composer_commands(text):
        require(command in {'install'} or command in scripts, f'Undeclared Composer command: {command}')
    require(manifest.get('config', {}).get('process-timeout') == 0,
            'Composer ends a script after 300 seconds unless "process-timeout" is 0; the mutation measurement takes longer')
    documented = set()
    for relative in COMMAND_DOCUMENTS:
        commands = documented_commands((ROOT / relative).read_text(encoding='utf-8'))
        require(commands, f'No command found in {relative}')
        documented.update(commands)
    if shutil.which('make') is None:
        print('make is not installed: its targets were not checked.')
        documented = {command for command in documented if not command.startswith('make ')}
    require((ROOT / '.Build/vendor/netresearch/typo3-ci-workflows/Makefile.include').is_file(),
            'Install the development dependencies first; the Makefile includes one of their files')
    for command in sorted(documented):
        require_start(command, scripts)
    expected = {
        'check:harness': 'python3 Build/Scripts/verify-harness.py',
        'check:secrets': 'python3 Build/Scripts/check-staged-secrets.py',
        'check:local': 'bash Build/Scripts/check-local-quality.sh',
    }
    for name, command in expected.items():
        entry = scripts.get(name)
        require(entry == command or entry == [command], f'Composer hook command drift: {name}')
    hook_config = manifest.get('extra', {}).get('captainhook', {}).get('config')
    require(hook_config == 'Build/captainhook.json', 'Declare the canonical Build/ hook configuration')
    hooks = json.loads((ROOT / hook_config).read_text())
    require(hooks.get('config', {}).get('bootstrap') == '../.Build/vendor/autoload.php',
            'CaptainHook bootstrap must match the Composer vendor directory')
    require(manifest.get('config', {}).get('allow-plugins', {}).get('captainhook/hook-installer') is True,
            'CaptainHook installer must be explicitly enabled')
    precommit = hooks.get('pre-commit', {})
    require(precommit.get('enabled') is True, 'Pre-commit quality hook disabled')
    actions = {action.get('action') for action in precommit.get('actions', [])}
    require({'composer check:secrets', 'composer check:local'} <= actions, 'Pre-commit checks missing')
    commit = hooks.get('commit-msg', {})
    require(commit.get('enabled') is True and len(commit.get('actions', [])) >= 2,
            'Commit-message and sign-off checks missing')
    require(hooks.get('pre-push', {}).get('enabled') is True, 'Pre-push tests disabled')
    require('composer ci:test:php:unit' in {action.get('action') for action in hooks['pre-push'].get('actions', [])},
            'Pre-push Unit tests missing')
    workflow = (ROOT / '.github/workflows/ci.yml').read_text()
    require(any(re.search(r'(^|\n)composer check:harness(?:\s|$)', command) for command in run_commands(workflow)),
            'CI must execute the same harness check in a real run step')
    # The unit suite alone stays green when the guard is never installed or a template is broken.
    require(re.search(r'(?m)^ +phpunit-cmd: composer ci:test:php:unit && composer ci:test:php:backend$', workflow) is not None,
            'CI must run the suite that boots TYPO3 after the unit suite')
    require((ROOT / 'Documentation/Development/Index.rst').is_file()
            and (ROOT / 'Documentation/Adr/ADR-0015-SingleExtension.rst').is_file(), 'Manual architecture pointers missing')
    require(not (ROOT / 'docs').exists(), 'Use the canonical Documentation/ tree')
    for name, scope in (('php', 'Classes/**/*.php'), ('tests', 'Tests/**/*.php')):
        instruction = ROOT / f'.github/instructions/{name}.instructions.md'
        require(instruction.is_file() and scope in instruction.read_text(), f'Scoped instruction missing: {name}')
    owners = (ROOT / '.github/CODEOWNERS').read_text()
    require(re.search(r'(?m)^\* @\w[\w-]*\s*$', owners) is not None, 'Default routing owner missing')
    print('Harness pointers, Composer commands, hooks and CI entry point are consistent.')


if __name__ == '__main__':
    try:
        check()
    except (OSError, ValueError, TypeError, KeyError, SyntaxError, subprocess.SubprocessError) as error:
        print(f'Harness verification failed: {error}', file=sys.stderr)
        sys.exit(1)
