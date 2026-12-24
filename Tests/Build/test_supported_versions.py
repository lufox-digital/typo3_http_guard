# SPDX-License-Identifier: GPL-2.0-or-later
# SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
"""composer.json and ext_emconf.php have to name the same TYPO3 versions.

RequestFactoryCompatibilityTest compares ext_emconf.php with the guard. It must not read composer.json, because CI
requires one exact TYPO3 version there before it starts the unit suite.
"""
import json
from pathlib import Path
import re
import unittest

ROOT = Path(__file__).resolve().parents[2]


class SupportedVersionsTest(unittest.TestCase):
    def test_composer_and_the_classic_metadata_name_the_same_versions(self):
        required = json.loads((ROOT / 'composer.json').read_text())['require']['typo3/cms-core']
        composer = re.fullmatch(r'\^(\d+\.\d+\.\d+) \|\| \^(\d+\.\d+)', required)
        classic = re.search(r"'typo3' => '(\d+\.\d+\.\d+)-(\d+\.\d+)\.99'", (ROOT / 'ext_emconf.php').read_text())
        self.assertIsNotNone(composer, required)
        self.assertIsNotNone(classic)
        self.assertEqual(composer.groups(), classic.groups())


if __name__ == '__main__':
    unittest.main()
