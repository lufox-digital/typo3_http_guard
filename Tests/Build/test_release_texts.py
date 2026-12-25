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

    def test_every_command_for_composer_permits_the_releases_with_this_name(self):
        """A caret below 1.0 permits one minor version only, and the releases before 0.3 have another package name."""
        line = '.'.join(map(str, max((0, 3), tuple(map(int, self.line.split('.'))))))
        command = f"composer require {self.manifest['name']}:^{line}"
        for manual in MANUALS:
            page = (manual / 'Installation/Index.rst').read_text()
            with self.subTest(manual=str(manual.relative_to(ROOT))):
                self.assertIn(command, page.partition('.. _installation-composer:')[2].partition('\n.. _')[0])
                self.assertIn(f':literal:`^{line}`', page.partition('.. _installation-update:')[2].partition('\n.. _')[0])
                self.assertIn(command, (manual / 'Installation/Renaming.rst').read_text())
        for page in [*ROOT.glob('*.md'), *(ROOT / 'Documentation').rglob('*.rst')]:
            with self.subTest(page=str(page.relative_to(ROOT))):
                self.assertLessEqual(set(re.findall(rf"{self.manifest['name']}:\^([\d.]+)", page.read_text())), {line})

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


if __name__ == '__main__':
    unittest.main()
