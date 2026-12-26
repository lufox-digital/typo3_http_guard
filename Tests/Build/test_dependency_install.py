# SPDX-License-Identifier: GPL-2.0-or-later
# SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
"""Run the script with which the workflows install packages, and look for a workflow that does without it."""
import os
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest

sys.path.insert(0, str(Path(__file__).resolve().parent))
import workflow_files  # noqa: E402

SCRIPT = workflow_files.ROOT / 'Build/Scripts/run-composer.sh'
LIMITED = ('Failed to download phpstan/phpstan from dist: The "https://codeload.github.com/a/b/legacy.zip/c" '
           'file could not be downloaded (HTTP/2 429 )')
MISSING = 'The "https://codeload.github.com/a/b/legacy.zip/c" file could not be downloaded (HTTP/2 404 )'
# Answers every call with the next line of the file "results": empty for success, else the error.
COMPOSER = '''#!/bin/bash
echo "$*" >> "$FOLDER/calls"
result=$(sed -n "$(wc -l < "$FOLDER/calls")p" "$FOLDER/results")
[[ -z "$result" ]] || { echo "$result" >&2; exit 100; }
'''
SLEEP = '''#!/bin/bash
echo "$1" >> "$FOLDER/pauses"
'''


class DependencyInstallTest(unittest.TestCase):
    def install(self, *results):
        """Return the exit code, the calls of Composer and the pauses between them."""
        with tempfile.TemporaryDirectory() as directory:
            folder = Path(directory)
            for name, script in (('composer', COMPOSER), ('sleep', SLEEP)):
                (folder / name).write_text(script, encoding='utf-8')
                (folder / name).chmod(0o755)
            for name, lines in (('calls', ()), ('pauses', ()), ('results', results)):
                (folder / name).write_text(''.join(f'{line}\n' for line in lines), encoding='utf-8')
            environment = {'PATH': f'{folder}:{os.environ["PATH"]}', 'FOLDER': directory}
            code = subprocess.run(['bash', str(SCRIPT), 'install', '--prefer-dist'], env=environment,
                                  capture_output=True, timeout=30).returncode
            calls, pauses = ((folder / name).read_text(encoding='utf-8').splitlines() for name in ('calls', 'pauses'))
            self.assertEqual({'install --prefer-dist'}, set(calls))
            return code, len(calls), pauses

    def test_a_working_installation_runs_once(self):
        self.assertEqual((0, 1, []), self.install(''))

    def test_a_limited_download_is_repeated_after_a_pause(self):
        self.assertEqual((0, 2, ['60']), self.install(LIMITED, ''))
        self.assertEqual((0, 3, ['60', '180']), self.install(LIMITED, LIMITED, ''))

    def test_the_job_fails_when_the_limit_stays(self):
        self.assertEqual((1, 3, ['60', '180']), self.install(LIMITED, LIMITED, LIMITED))

    def test_every_other_error_ends_the_job_at_once(self):
        self.assertEqual((1, 1, []), self.install(MISSING))
        self.assertEqual((1, 2, ['60']), self.install(LIMITED, MISSING))

    def test_every_workflow_installs_packages_with_the_script(self):
        with_script = 0
        for workflow in sorted(workflow_files.WORKFLOWS.glob('*.yml')):
            text = workflow.read_text(encoding='utf-8')
            with self.subTest(workflow=workflow.name):
                self.assertNotRegex(text, r'\bcomposer (?:install|update)\b')
            with_script += text.count(f'{SCRIPT.name} install ') + text.count(f'{SCRIPT.name}" update ')
        self.assertEqual(4, with_script)


if __name__ == '__main__':
    unittest.main()
