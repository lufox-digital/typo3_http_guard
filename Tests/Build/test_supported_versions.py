# SPDX-License-Identifier: GPL-2.0-or-later
# SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
"""composer.json and ext_emconf.php have to name the same versions, namespaces and conflicts.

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

    def test_both_files_name_the_same_version_and_the_same_php(self):
        manifest = json.loads((ROOT / 'composer.json').read_text())
        classic = (ROOT / 'ext_emconf.php').read_text()
        self.assertIn(f"'version' => '{manifest['extra']['typo3/cms']['version']}'", classic)
        self.assertIn(f"'php' => '{manifest['require']['php'].removeprefix('^')}.0-", classic)

    def test_both_files_load_the_same_namespaces(self):
        """TYPO3 13 without Composer takes the list of ext_emconf.php in place of the one of composer.json."""
        classic = re.search(r"'psr-4' => \[(.*?)\]", (ROOT / 'ext_emconf.php').read_text(), re.S)
        self.assertIsNotNone(classic)
        entries = re.findall(r"'([^']+)' => '([^']+)'", classic.group(1))
        self.assertEqual(
            json.loads((ROOT / 'composer.json').read_text())['autoload']['psr-4'],
            {name.replace('\\\\', '\\'): path for name, path in entries},
        )

    def test_both_exclude_the_extension_under_its_former_name(self):
        conflicts = json.loads((ROOT / 'composer.json').read_text())['conflict']
        self.assertEqual({'netresearch/nr-http-guard': '*'}, conflicts)  # the former name
        self.assertIn("'conflicts' => ['nr_http_guard' => '']", (ROOT / 'ext_emconf.php').read_text())  # the former name


if __name__ == '__main__':
    unittest.main()
