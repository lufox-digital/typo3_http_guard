# SPDX-License-Identifier: GPL-2.0-or-later
# SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
"""A change of Infection can make a child process of a test run forever.

Infection ends only the process that it started. Each process that stays behind takes a whole CPU core, until the
mutation job of a large pull request exceeds its time limit or loses its runner.
"""
import os
from pathlib import Path
import re
import subprocess
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[2]
CHILD = '$command = escapeshellarg(PHP_BINARY) . " -r " . escapeshellarg("echo posix_getrlimit()[\'hard cpu\'];");'


class MutationLimitsTest(unittest.TestCase):
    def cpu_seconds_of_a_child(self, **environment):
        inherited = {name: value for name, value in os.environ.items() if name not in ('INFECTION', 'TEST_TOKEN')}
        with tempfile.NamedTemporaryFile(suffix='.php') as autoload:
            autoload.write(b'<?php\n')
            autoload.flush()
            result = subprocess.run(
                ['php', '-r', f'require $argv[1]; {CHILD} passthru($command);', str(ROOT / 'Tests/bootstrap.php')],
                env={**inherited, **environment, 'HTTP_GUARD_TEST_AUTOLOAD': autoload.name},
                check=True, capture_output=True, text=True, timeout=30,
            )
        return result.stdout

    def test_a_child_process_of_a_changed_run_ends_after_the_change_was_judged(self):
        limit = self.cpu_seconds_of_a_child(INFECTION='1', TEST_TOKEN='0')
        self.assertEqual('30', limit)
        for name in ('infection.json5', 'infection.native.json5'):
            timeout = re.search(r'"timeout": (\d+),', (ROOT / name).read_text(encoding='utf-8'))
            self.assertIsNotNone(timeout, name)
            self.assertLess(int(timeout.group(1)), int(limit), name)

    def test_every_other_run_keeps_its_limit(self):
        limit = self.cpu_seconds_of_a_child()
        self.assertNotEqual('30', limit)
        self.assertEqual(limit, self.cpu_seconds_of_a_child(INFECTION='1'))
        self.assertEqual(limit, self.cpu_seconds_of_a_child(TEST_TOKEN='0'))


if __name__ == '__main__':
    unittest.main()
