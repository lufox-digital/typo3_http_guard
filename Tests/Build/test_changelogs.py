# SPDX-License-Identifier: GPL-2.0-or-later
# SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
"""Compare the changelog of the repository with the pages of both manuals."""
from pathlib import Path
import re
import unittest

ROOT = Path(__file__).resolve().parents[2]
PAGE_RELEASE = r'^Version (\d+\.\d+\.\d+) \((\d{4}-\d{2}-\d{2})\)\n=+$'
CHANGELOGS = {
    'CHANGELOG.md': (r'^## \[Unreleased\]$', r'^## \[(\d+\.\d+\.\d+)\] - (\d{4}-\d{2}-\d{2})$'),
    'Documentation/Changelog.rst': (r'^Unreleased\n=+$', PAGE_RELEASE),
    'Documentation/Localization.de_DE/Changelog.rst': (r'^Unveröffentlicht\n=+$', PAGE_RELEASE),
}


class ChangelogsTest(unittest.TestCase):
    def setUp(self):
        self.releases, self.unreleased = {}, {}
        for name, (heading, release) in CHANGELOGS.items():
            text = (ROOT / name).read_text(encoding='utf-8')
            self.releases[name] = re.findall(release, text, flags=re.MULTILINE)
            # Labels of the manual pages are no entries.
            above = re.split(release, re.sub(r'(?m)^\.\. _[\w-]+:$', '', text), maxsplit=1, flags=re.MULTILINE)[0]
            sections = re.split(heading, above, flags=re.MULTILINE)
            self.assertEqual(len(re.findall(heading, text, flags=re.MULTILINE)), len(sections) - 1,
                             f'{name}: unreleased changes below a release')
            # A pull request for a release turns this section into the one of the release.
            self.unreleased[name] = sections[1:]

    def test_the_three_files_list_the_same_releases_newest_first(self):
        expected = self.releases['CHANGELOG.md']
        self.assertGreaterEqual(len(expected), 6)
        self.assertEqual({name: expected for name in CHANGELOGS}, self.releases)
        versions = [tuple(map(int, version.split('.'))) for version, _ in expected]
        self.assertEqual(sorted(set(versions), reverse=True), versions)

    def test_the_newest_release_is_the_version_of_the_extension(self):
        version = re.search(r"'version' => '([^']+)'", (ROOT / 'ext_emconf.php').read_text()).group(1)
        self.assertEqual(version, self.releases['CHANGELOG.md'][0][0])

    def test_an_unreleased_change_is_in_all_three_files(self):
        self.assertEqual(1, len({tuple(bool(text.strip()) for text in sections) for sections in self.unreleased.values()}),
                         'Add the entry to all three files: ' + ', '.join(CHANGELOGS))


if __name__ == '__main__':
    unittest.main()
