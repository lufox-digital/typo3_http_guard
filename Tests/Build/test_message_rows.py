# SPDX-License-Identifier: GPL-2.0-or-later
# SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
"""composer.json allows two major families of the PSR-7 interfaces; the unit matrix has to run with both."""
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[2]
SCRIPT = 'Build/Scripts/check-composer-qualification.py'


class MessageRowsTest(unittest.TestCase):
    def setUp(self):
        temporary = tempfile.TemporaryDirectory(prefix='http-guard-message-')
        self.addCleanup(temporary.cleanup)
        self.root = Path(temporary.name)
        shutil.copytree(ROOT / 'Build/Fixtures', self.root / 'Build/Fixtures')
        shutil.copytree(ROOT / '.github/workflows', self.root / '.github/workflows')
        shutil.copyfile(ROOT / 'composer.json', self.root / 'composer.json')

    def replace(self, name, old, new):
        path = self.root / name
        text = path.read_text()
        self.assertIn(old, text)
        path.write_text(text.replace(old, new))

    def assert_refused(self, message, *arguments):
        result = self.run_check(*arguments)
        self.assertEqual(1, result.returncode, result.stdout)
        self.assertEqual(f'FAIL: Composer qualification consistency: {message}\n', result.stderr)

    def run_check(self, *arguments):
        return subprocess.run(['python3', SCRIPT, '--root', str(self.root), *arguments], cwd=ROOT, text=True, capture_output=True)

    def test_accepts_the_rows_of_this_repository(self):
        for arguments in ([], ['--message', '1.1.0'], ['--message', '2.0.0']):
            with self.subTest(arguments):
                result = self.run_check(*arguments)
                self.assertEqual(0, result.returncode, result.stderr)

    def test_refuses_a_missing_row(self):
        self.replace('.github/workflows/ci.yml', '"message":"1.1.0"', '"message":"2.0.0"')
        self.assert_refused('ci.yml: no row for psr/http-message 1.1.0')

    def test_refuses_an_unreadable_matrix(self):
        self.replace('.github/workflows/ci.yml', 'extra-matrix: |-', 'extra-rows: |-')
        self.assert_refused('ci.yml: the matrix rows are not readable')

    def test_refuses_a_version_that_the_package_does_not_allow(self):
        # "composer require" in the workflow replaces the range of the package, so Composer does not notice it.
        self.replace('composer.json', '"psr/http-message": "^1.1 || ^2.0"', '"psr/http-message": "^2.0"')
        self.assert_refused('CI-selected version is outside package support', '--message', '1.1.0')


if __name__ == '__main__':
    unittest.main()
