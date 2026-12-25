# SPDX-License-Identifier: GPL-2.0-or-later
# SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
"""Run the real step that installs the dependencies of the native transport jobs."""
import os
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest

sys.path.insert(0, str(Path(__file__).resolve().parent))
import workflow_files  # noqa: E402

LIMITED = ('Failed to download phpstan/phpstan from dist: The "https://codeload.github.com/a/b/legacy.zip/c" '
           'file could not be downloaded (HTTP/2 429 )')
MISSING = 'The "https://codeload.github.com/a/b/legacy.zip/c" file could not be downloaded (HTTP/2 404 )'
# Answers "composer install" with the next line of the file "results": empty for success, else the error.
COMPOSER = '''#!/bin/bash
[[ "$1" == install ]] || exit 0
echo install >> "$RUNNER_TEMP/calls"
result=$(sed -n "$(wc -l < "$RUNNER_TEMP/calls")p" "$RUNNER_TEMP/results")
[[ -z "$result" ]] || { echo "$result" >&2; exit 100; }
'''
SLEEP = '''#!/bin/bash
echo "sleep $1" >> "$RUNNER_TEMP/pauses"
'''


class DependencyInstallTest(unittest.TestCase):
    def install(self, *results):
        """Return the exit code, the number of installations and the pauses between them."""
        with tempfile.TemporaryDirectory() as directory:
            folder = Path(directory)
            for name, script in (('composer', COMPOSER), ('sleep', SLEEP)):
                (folder / name).write_text(script, encoding='utf-8')
                (folder / name).chmod(0o755)
            (folder / 'results').write_text(''.join(f'{result}\n' for result in results), encoding='utf-8')
            environment = {'PATH': f'{folder}:{os.environ["PATH"]}', 'RUNNER_TEMP': directory, 'TEST_CORE': '14.3.14',
                           'TEST_GUZZLE': '8.8.1', 'TEST_PROMISES': '3.2.0', 'TEST_PSR7': '3.6.2'}
            shell = workflow_files.shell('verification.yml', 'Install dependency combination')
            code = subprocess.run(['bash', '-c', shell], env=environment, capture_output=True, timeout=30).returncode
            pauses = folder / 'pauses'
            return (code, len((folder / 'calls').read_text(encoding='utf-8').splitlines()),
                    pauses.read_text(encoding='utf-8').splitlines() if pauses.exists() else [])

    def test_a_working_installation_runs_once(self):
        self.assertEqual((0, 1, []), self.install(''))

    def test_a_limited_download_is_repeated_after_a_pause(self):
        self.assertEqual((0, 2, ['sleep 60']), self.install(LIMITED, ''))
        self.assertEqual((0, 3, ['sleep 60', 'sleep 180']), self.install(LIMITED, LIMITED, ''))

    def test_the_job_fails_when_the_limit_stays(self):
        self.assertEqual((1, 3, ['sleep 60', 'sleep 180']), self.install(LIMITED, LIMITED, LIMITED))

    def test_every_other_error_ends_the_job_at_once(self):
        self.assertEqual((1, 1, []), self.install(MISSING))
        self.assertEqual((1, 2, ['sleep 60']), self.install(LIMITED, MISSING))


if __name__ == '__main__':
    unittest.main()
