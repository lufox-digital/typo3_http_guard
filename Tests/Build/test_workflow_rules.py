# SPDX-License-Identifier: GPL-2.0-or-later
# SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
"""Rules that hold for several workflow files at once."""
from pathlib import Path
import re
import sys
import unittest

sys.path.insert(0, str(Path(__file__).resolve().parent))
import workflow_files  # noqa: E402


class ConcurrencyTest(unittest.TestCase):
    # GitHub cancels the running run of a group and also drops a waiting one.
    # Only a group of its own keeps a run on main safe from the next push.
    KEY = "${{ github.ref == 'refs/heads/main' && github.run_id || github.ref }}"

    @staticmethod
    def concurrency(name):
        return re.findall(r'^concurrency:\n((?:  .*\n)+)', workflow_files.text(name), flags=re.MULTILINE)

    def test_new_commit_replaces_the_checks_of_a_pull_request(self):
        prefixes = set()
        for name in ('ci.yml', 'verification.yml', 'security.yml'):
            with self.subTest(workflow=name):
                block, = self.concurrency(name)
                self.assertIn('  cancel-in-progress: true\n', block)
                group = re.search(r'^  group: (.+)$', block, flags=re.MULTILINE).group(1)
                self.assertTrue(group.endswith(self.KEY), group)
                prefixes.add(group.removesuffix(self.KEY))
        # Groups are shared by the whole repository.
        self.assertEqual(3, len(prefixes))

    def test_runs_on_main_that_a_release_needs_are_never_cancelled(self):
        for name in workflow_files.required_workflows():
            with self.subTest(workflow=name):
                for block in self.concurrency(name):
                    self.assertIn(self.KEY, block)
                self.assertNotRegex(workflow_files.text(name), r'(?m)^    concurrency:')


if __name__ == '__main__':
    unittest.main()
