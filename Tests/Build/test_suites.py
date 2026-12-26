# SPDX-License-Identifier: GPL-2.0-or-later
# SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
"""A test file outside the directories of the suites runs nowhere, and nothing else says so."""
from pathlib import Path
import unittest

from defusedxml import ElementTree

ROOT = Path(__file__).resolve().parents[2]
# The configurations that CI uses. The other ones repeat a part of phpunit.xml for the mutation measurement.
CONFIGURATIONS = ('phpunit.xml', 'Tests/Fuzz/phpunit.xml', 'Build/phpunit-backend.xml')


class SuitesTest(unittest.TestCase):
    def test_every_test_file_belongs_to_a_suite(self):
        found = set()
        for name in CONFIGURATIONS:
            configuration = ROOT / name
            if not configuration.is_file():
                continue  # Its tests, if there are any, are then in no suite and stand in the list below.
            suites = ElementTree.parse(configuration).getroot().find('testsuites')
            for entry in suites.iter():
                if entry.tag in ('directory', 'file'):
                    path = (configuration.parent / entry.text).resolve()
                    self.assertTrue(path.exists(), f'{name}: {entry.text}')
                    found.update(path.rglob('*Test.php') if path.is_dir() else [path])
        self.assertEqual([], sorted(str(path.relative_to(ROOT)) for path in set((ROOT / 'Tests').rglob('*Test.php')) - found))


if __name__ == '__main__':
    unittest.main()
