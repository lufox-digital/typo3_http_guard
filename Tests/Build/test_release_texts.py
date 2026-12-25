# SPDX-License-Identifier: GPL-2.0-or-later
# SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
"""What a release changes by hand in several files has to agree with composer.json."""
import json
from pathlib import Path
import re
import unittest

ROOT = Path(__file__).resolve().parents[2]
MANUALS = (ROOT / 'Documentation', ROOT / 'Documentation/Localization.de_DE')


class ReleaseTextsTest(unittest.TestCase):
    def setUp(self):
        self.manifest = json.loads((ROOT / 'composer.json').read_text())
        self.version = self.manifest['extra']['typo3/cms']['version']
        self.line = self.version.rpartition('.')[0]

    def test_an_installed_project_learns_which_constraint_it_needs(self):
        """A caret below 1.0 permits one minor version only: with ^0.1, Composer never installs 0.2.0."""
        command = f"composer require {self.manifest['name']}:^{self.line}"
        for manual in MANUALS:
            page = (manual / 'Installation/Index.rst').read_text()
            with self.subTest(manual=str(manual.relative_to(ROOT))):
                self.assertIn(command, page.partition('.. _installation-composer:')[2].partition('\n.. _')[0])
                self.assertIn(command, page.partition('.. _installation-update:')[2].partition('\n.. _')[0])

    def test_the_section_about_updates_names_the_option_that_blocks_the_way_back(self):
        """A version without connection profiles rejects the key, and then not even cache:flush works."""
        for manual in MANUALS:
            page = (manual / 'Installation/Index.rst').read_text()
            with self.subTest(manual=str(manual.relative_to(ROOT))):
                self.assertIn(':literal:`connections`', page.partition('.. _installation-update:')[2].partition('\n.. _')[0])

    def test_the_comment_for_the_extension_repository_names_the_breaking_changes(self):
        """The release workflow uploads the first 1900 characters of the section, and they cannot be corrected later."""
        section = (ROOT / 'CHANGELOG.md').read_text().partition(f'\n## [{self.version}] - ')[2].partition('\n## [')[0]
        self.assertTrue(section, self.version)
        introduction = section.partition('\n')[2].partition('\n### ')[0]
        self.assertLess(len(introduction), 1900)
        self.assertEqual('**Breaking:**' in section, 'Breaking changes' in introduction)

    def test_the_client_for_foreign_urls_names_the_release_line(self):
        client = (ROOT / 'Classes/HttpGuard/Client/PublicFetchClient.php').read_text()
        self.assertIn(f"'HTTP-Guard-PublicFetch/{self.line}'", client)

    def test_the_links_of_the_manual_lead_to_the_repository(self):
        for manual in MANUALS:
            guides = (manual / 'guides.xml').read_text()
            with self.subTest(manual=str(manual.relative_to(ROOT))):
                repository = re.search(r'project-repository="https://github\.com/([^"]+)"', guides)
                self.assertIsNotNone(repository)
                self.assertIn(f'edit-on-github="{repository.group(1)}"', guides)
                changelog = (manual / 'Changelog.rst').read_text()
                self.assertIn(f'<https://github.com/{repository.group(1)}/blob/main/CHANGELOG.md>', changelog)

    def test_the_release_waits_longer_than_the_longest_required_job(self):
        workflows = ROOT / '.github/workflows'
        gate = (workflows / 'release.yml').read_text().partition('\n  required-checks:\n')[2].partition('\n  release:\n')[0]
        names = re.search(r'required-workflows: (.+)', gate)
        self.assertIsNotNone(names)
        limits = [int(value)
                  for name in names.group(1).split()
                  for line in re.findall(r'timeout-minutes: (.+)', (workflows / name).read_text())
                  for value in re.findall(r'\b\d+\b', line)]
        self.assertGreater(int(re.search(r'timeout-minutes: (\d+)', gate).group(1)), max(limits))


if __name__ == '__main__':
    unittest.main()
