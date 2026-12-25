# SPDX-License-Identifier: GPL-2.0-or-later
# SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
"""A list item of the manual ends at a line that is not indented: the rest of a step then stands beside the list."""
from pathlib import Path
import re
import unittest

ROOT = Path(__file__).resolve().parents[2]
ITEM = re.compile(r'( *)(?:\d+\.|[*-]) +\S')


def torn_items(text):
    """The numbers of the lines that begin an item whose next line is not indented."""
    lines = text.splitlines()
    torn = []
    for number, line in enumerate(lines[:-1], 1):
        item, following = ITEM.match(line), lines[number]
        begins_a_block = number == 1 or not lines[number - 2].strip()
        if item and begins_a_block and following.strip() and not following.startswith(item[1] + ' ') and not ITEM.match(following):
            torn.append(number)
    return torn


class ManualListsTest(unittest.TestCase):
    def test_the_text_of_every_item_is_indented(self):
        pages = sorted((ROOT / 'Documentation').rglob('*.rst'))
        self.assertGreater(len(pages), 60)
        self.assertEqual([], [f'{page.relative_to(ROOT)}:{number}' for page in pages for number in torn_items(page.read_text(encoding='utf-8'))])

    def test_a_torn_item_is_found(self):
        self.assertEqual([1, 6], torn_items('8. Rename the key\nin the policy.\n\ntext\n\n    *   One\n    two\n'))
        self.assertEqual([], torn_items('8.  Rename the key\n    in the policy.\n\n*   One\n*   Two\n\nIt was released in\n2025. Then\ncame another.\n'))


if __name__ == '__main__':
    unittest.main()
