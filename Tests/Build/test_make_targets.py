# SPDX-License-Identifier: GPL-2.0-or-later
# SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
"""Run make with the project's targets and the included shared file."""
import os
from pathlib import Path
import re
import subprocess
import unittest

ROOT = Path(__file__).resolve().parents[2]
MAKEFILES = ('Makefile', '.Build/vendor/netresearch/typo3-ci-workflows/Makefile.include')


class MakeTargetsTest(unittest.TestCase):
    def make(self, target):
        return subprocess.run(['make', target], cwd=ROOT, text=True, capture_output=True,
                              env={**os.environ, 'COMPOSER_ALLOW_SUPERUSER': '1'})

    def test_help_lists_every_target_once_and_make_prints_no_warning(self):
        targets = {name for path in MAKEFILES
                   for name in re.findall(r'(?m)^([a-z][a-z-]*):', (ROOT / path).read_text())}
        self.assertLessEqual({'architecture', 'package', 'quality', 'test-unit'}, targets)
        result = self.make('help')
        self.assertEqual((0, ''), (result.returncode, result.stderr))
        listed = [re.sub(r'\x1b\[\d*m', '', line).split()[0] for line in result.stdout.splitlines()]
        self.assertEqual(sorted(targets), sorted(listed))

    def test_targets_that_this_project_refuses_say_why(self):
        for target, reason in (('rector-fix', 'Review the Rector dry-run'),
                               ('phpstan-baseline', 'this project does not generate suppressing baselines')):
            with self.subTest(target=target):
                result = self.make(target)
                self.assertEqual(2, result.returncode)
                self.assertIn(reason, result.stderr)


if __name__ == '__main__':
    unittest.main()
