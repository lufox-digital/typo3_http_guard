# SPDX-License-Identifier: GPL-2.0-or-later
# SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
"""Change the CI matrices and let the real consistency check judge them."""
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[2]
SCRIPT = 'Build/Scripts/check-composer-qualification.py'
CI, VERIFICATION = '.github/workflows/ci.yml', '.github/workflows/verification.yml'


class PhpRowsTest(unittest.TestCase):
    def setUp(self):
        temporary = tempfile.TemporaryDirectory(prefix='http-guard-qualification-')
        self.addCleanup(temporary.cleanup)
        self.root = Path(temporary.name)
        shutil.copytree(ROOT / 'Build/Fixtures', self.root / 'Build/Fixtures')
        shutil.copytree(ROOT / '.github/workflows', self.root / '.github/workflows')
        shutil.copyfile(ROOT / 'composer.json', self.root / 'composer.json')

    def assert_refused(self, name, old, new, message):
        path = self.root / name
        text = path.read_text()
        self.assertEqual(1, text.count(old), old)
        path.write_text(text.replace(old, new))
        result = self.run_check()
        self.assertEqual(1, result.returncode, result.stdout)
        self.assertEqual(f'FAIL: Composer qualification consistency: {message}\n', result.stderr)

    def run_check(self):
        return subprocess.run(['python3', SCRIPT, '--root', str(self.root)], cwd=ROOT, text=True, capture_output=True)

    def test_accepts_the_matrices_of_this_repository(self):
        result = self.run_check()
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertIn('"php_versions_with_rows": ["8.2", "8.3", "8.4", "8.5", "8.6"]', result.stdout)

    def test_refuses_an_exclusion(self):
        exclusion = """      matrix-exclude: '[{"php":"8.2","extra":{"core":"14.3.14"}}]'\n"""
        self.assert_refused(CI, '      extra-matrix: |-\n', exclusion + '      extra-matrix: |-\n',
                            'ci.yml: an exclusion leaves a declared combination without a row')

    def test_refuses_a_php_version_without_unit_row(self):
        self.assert_refused(CI, '"8.3", "8.4", ', '"8.4", ', 'ci.yml: no row for PHP 8.3')

    def test_refuses_the_lowest_php_version_without_row(self):
        self.assert_refused('composer.json', '"php": "^8.2"', '"php": "^8.1"', 'ci.yml: no row for PHP 8.1')

    def test_refuses_a_php_version_without_transport_row(self):
        self.assert_refused(VERIFICATION, "- php: '8.6'\n", "- php: '8.5'\n",
                            'verification.yml: no row for PHP 8.6')

    def test_refuses_transport_rows_that_ignore_their_php_version(self):
        self.assert_refused(VERIFICATION, 'php-version: ${{ matrix.php }}', "php-version: '8.5'",
                            'verification.yml: the transport rows do not select their PHP version')

    def test_refuses_an_unreadable_list(self):
        self.assert_refused(CI, 'php-versions:', 'php-version-list:', 'ci.yml: the list of PHP versions is not readable')


if __name__ == '__main__':
    unittest.main()
