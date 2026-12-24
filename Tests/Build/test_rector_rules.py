# SPDX-License-Identifier: GPL-2.0-or-later
# SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
"""Run the real rector.php on planted code; a set without rules passes everything."""
import json
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[2]
CURRENT = '''<?php

declare(strict_types=1);

final readonly class Planted
{
    public function __construct(private string $text) {}

    public function matches(string $part): bool
    {
        return str_contains($this->text, $part);
    }
}
'''
OLD_STYLE = '''<?php

declare(strict_types=1);

final class Planted
{
    const LIMIT = 10;

    private readonly string $text;

    public function __construct(string $text)
    {
        $this->text = $text;
    }

    public function matches(string $part): bool
    {
        if (strpos($this->text, $part) !== false) {
            return true;
        }

        return false;
    }

    private function unused(): int
    {
        return self::LIMIT;
    }
}
'''


class RectorRulesTest(unittest.TestCase):
    def rules(self, source):
        """Return the exit code and the names of the rules that want a change."""
        with tempfile.TemporaryDirectory(prefix='http-guard-rector-') as temporary:
            root = Path(temporary)
            # rector.php names these directories relative to its own.
            (root / 'Classes').mkdir()
            (root / 'Configuration').mkdir()
            shutil.copyfile(ROOT / 'rector.php', root / 'rector.php')
            (root / 'Classes/Planted.php').write_text(source)
            result = subprocess.run(
                ['php', str(ROOT / '.Build/vendor/bin/rector'), 'process', '--config=rector.php', '--dry-run',
                 '--no-progress-bar', '--output-format=json'],
                cwd=root, capture_output=True, text=True, check=False, timeout=120)
            start = result.stdout.find('{')
            self.assertNotEqual(-1, start, result.stdout + result.stderr)
            report = json.loads(result.stdout[start:])
            self.assertEqual(0, report['totals']['errors'], result.stdout)
            return result.returncode, {rule.rsplit('\\', 1)[-1] for difference in report.get('file_diffs', [])
                                       for rule in difference['applied_rectors']}

    def test_each_configured_set_reports_old_code(self):
        code, rules = self.rules(OLD_STYLE)
        self.assertEqual(2, code)
        for origin, rule in (('PHP 8.0', 'StrContainsRector'), ('PHP 8.2', 'ReadOnlyClassRector'),
                             ('code quality', 'SimplifyIfReturnBoolRector'),
                             ('dead code', 'RemoveUnusedPrivateMethodRector')):
            with self.subTest(origin=origin):
                self.assertIn(rule, rules)
        # The extension supports PHP 8.2, which has no typed class constants.
        self.assertNotIn('AddTypeToConstRector', rules)

    def test_current_code_passes(self):
        self.assertEqual((0, set()), self.rules(CURRENT))


if __name__ == '__main__':
    unittest.main()
