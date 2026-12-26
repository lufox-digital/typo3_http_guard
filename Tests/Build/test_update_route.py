# SPDX-License-Identifier: GPL-2.0-or-later
# SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
"""Offline controls of the update route; the update itself needs genuine Core sites."""
import json
import os
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile
import unittest

SOURCE = Path(__file__).resolve().parents[2]


class UpdateRouteTest(unittest.TestCase):
    def setUp(self):
        temporary = tempfile.TemporaryDirectory(prefix='http-guard-update-')
        self.addCleanup(temporary.cleanup)
        base = Path(temporary.name).resolve()
        self.root = base / 'project'
        (self.root / 'Build/Scripts').mkdir(parents=True)
        shutil.copyfile(SOURCE / 'Build/Scripts/runTests.sh', self.root / 'Build/Scripts/runTests.sh')
        self.trace = base / 'python.trace'
        double = base / 'bin/python3'
        double.parent.mkdir()
        double.write_text('#!/usr/bin/env bash\nprintf \'%s\\n\' "$*" >> "$UPDATE_TRACE"\n')
        double.chmod(0o755)
        self.env = {name: value for name, value in os.environ.items() if not name.startswith('GIT_')}
        self.env.update(GIT_CONFIG_GLOBAL=os.devnull, GIT_CONFIG_NOSYSTEM='1', UPDATE_TRACE=str(self.trace),
                        PATH=f'{double.parent}{os.pathsep}{os.environ["PATH"]}')
        self.git('init', '--quiet')
        self.release = self.tag('v0.3.0', 'lf_http_guard')

    def git(self, *arguments):
        return subprocess.run(['git', '-c', 'user.name=Test', '-c', 'user.email=test@example.invalid', *arguments],
                              cwd=self.root, env=self.env, check=True, capture_output=True, text=True).stdout.strip()

    def commit(self):
        self.git('commit', '--quiet', '--allow-empty', '--message', 'state')

    def tag(self, name, key):
        package = {'extra': {'typo3/cms': {'extension-key': key}}}
        (self.root / 'composer.json').write_text(json.dumps(package, indent=2))
        self.git('add', 'composer.json')
        self.commit()
        self.git('tag', name)
        return self.git('rev-parse', 'HEAD')

    def route(self, *arguments):
        return subprocess.run(['bash', 'Build/Scripts/runTests.sh', '-s', 'update', *arguments],
                              cwd=self.root, env=self.env, capture_output=True, text=True, check=False)

    def test_last_tag_is_installed_and_then_updated_to_the_working_tree(self):
        self.commit()
        result = self.route()
        self.assertEqual(0, result.returncode, result.stderr)
        previous, new, prepare, update = self.trace.read_text().splitlines()
        self.assertTrue(previous.endswith(f'/previous.zip --source-revision {self.release}'), previous)
        self.assertTrue(new.endswith('/new.zip'), new)
        self.assertRegex(prepare, r'prepare-classic\.py .*--archive \S+/previous\.zip$')
        self.assertRegex(update, r'run-matrix\.py --classic .*--previous \S+/previous\.zip --update \S+/new\.zip$')

    def test_a_release_is_not_updated_to_itself(self):
        result = self.route()
        self.assertEqual(2, result.returncode)
        self.assertIn('HEAD is v0.3.0 itself', result.stderr)
        self.assertFalse(self.trace.exists())

    def test_a_release_with_the_former_extension_key_is_refused(self):
        self.tag('v0.2.0', 'nr_http_guard')
        self.commit()
        for arguments in ([], ['--', 'v0.2.0']):
            with self.subTest(arguments=arguments):
                result = self.route(*arguments)
                self.assertEqual(2, result.returncode)
                self.assertIn('v0.2.0 has another extension key', result.stderr)
                self.assertFalse(self.trace.exists())

    def test_a_failed_update_leaves_no_summary_of_an_earlier_run(self):
        evidence = self.root / 'evidence'
        evidence.mkdir()
        (evidence / 'update-summary.json').write_text('{"status": "PASS"}')
        result = subprocess.run([sys.executable, str(SOURCE / 'Build/Fixtures/run-matrix.py'), '--classic',
                                 '--runtime', str(self.root / 'no-sites'), '--evidence', str(evidence),
                                 '--previous', 'previous.zip', '--update', 'new.zip'],
                                env=self.env, capture_output=True, text=True, check=False)
        self.assertNotEqual(0, result.returncode)
        self.assertEqual([], list(evidence.iterdir()))

    def test_unsupported_arguments_are_refused(self):
        self.commit()
        for arguments in (['-p', '8.5'], ['-t', '14'], ['--', 'v9.9.9'], ['--', 'v0.3.0', 'more']):
            with self.subTest(arguments=arguments):
                self.assertEqual(2, self.route(*arguments).returncode)
                self.assertFalse(self.trace.exists())


if __name__ == '__main__':
    unittest.main()
