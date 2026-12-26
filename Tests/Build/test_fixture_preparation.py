# SPDX-License-Identifier: GPL-2.0-or-later
# SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
"""Prepare the fixtures with a substitute Composer that records its calls."""
import json
import os
from pathlib import Path
import subprocess
import tempfile
import unittest

import workflow_files

ROOT = workflow_files.ROOT
FIXTURES = ('core13g7', 'core13g8', 'core14g7', 'core14g8')
WEEKLY_STEP = ('security.yml', 'Resolve the pinned fixture manifests')
COMPOSER = '''#!/usr/bin/env python3
import json, os, sys
with open(os.environ['COMPOSER_CALLS'], 'a') as calls:
    calls.write(json.dumps(sys.argv[1:]) + '\\n')
if any(argument.endswith('/' + os.environ['COMPOSER_REFUSES']) for argument in sys.argv):
    sys.exit('affected by security advisories ("PKSA-example")')
'''


class FixturePreparationTest(unittest.TestCase):
    def setUp(self):
        temporary = tempfile.TemporaryDirectory(prefix='http-guard-fixtures-')
        self.addCleanup(temporary.cleanup)
        self.root = Path(temporary.name)
        composer = self.root / 'bin/composer'
        composer.parent.mkdir()
        composer.write_text(COMPOSER)
        composer.chmod(0o700)

    def prepare(self, command, refuses='nothing'):
        calls = self.root / 'calls'
        result = subprocess.run(command, cwd=ROOT, text=True, capture_output=True, env={
            'PATH': str(self.root / 'bin') + os.pathsep + os.environ['PATH'], 'RUNNER_TEMP': str(self.root),
            'COMPOSER_CALLS': str(calls), 'COMPOSER_REFUSES': refuses})
        return result, [json.loads(line) for line in calls.read_text().splitlines()]

    def call(self, name, *options):
        return ['update', f'--working-dir={self.root.resolve()}/fixtures/{name}', '--no-interaction',
                '--prefer-dist', *options]

    def test_the_weekly_step_resolves_every_manifest_without_installing(self):
        self.assertIn("github.event_name == 'schedule'", workflow_files.step(*WEEKLY_STEP))
        result, calls = self.prepare(['bash', '-c', workflow_files.shell(*WEEKLY_STEP)])
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual([self.call(name, '--dry-run') for name in FIXTURES], calls)
        for name in FIXTURES:
            manifest = json.loads((ROOT / 'Build/Fixtures' / name / 'composer.json').read_text())
            prepared = json.loads((self.root / 'fixtures' / name / 'composer.json').read_text())
            self.assertEqual(manifest['require'], prepared['require'])
            # Composer refuses versions with advisories unless "audit" says otherwise.
            self.assertEqual(['allow-plugins', 'process-timeout'], sorted(prepared['config']))

    def test_a_refused_manifest_fails_the_weekly_step_with_the_reason(self):
        result, calls = self.prepare(['bash', '-c', workflow_files.shell(*WEEKLY_STEP)], refuses='core14g7')
        self.assertEqual(1, result.returncode)
        self.assertEqual(self.call('core14g7', '--dry-run'), calls[-1])
        self.assertIn('affected by security advisories ("PKSA-example")', result.stderr)

    def test_the_preparation_installs_without_the_option(self):
        result, calls = self.prepare(['python3', 'Build/Fixtures/prepare.py', '--runtime', str(self.root / 'fixtures')])
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual([self.call(name) for name in FIXTURES], calls)


if __name__ == '__main__':
    unittest.main()
