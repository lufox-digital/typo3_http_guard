# SPDX-License-Identifier: GPL-2.0-or-later
# SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
"""The list of unnoticed mutants, written by the literal shell block of its step."""
import json
import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest

import workflow_files

WORKFLOW = 'verification.yml'
STEP = 'List the mutants that no test noticed'
MEASUREMENT = 'Enforce native mutation thresholds for the changed source or full qualification'
CHANGED = '#### On lines that this change adds or modifies'
OTHER = '#### On other lines of the same files'


class MutationSummaryTest(unittest.TestCase):
    def setUp(self):
        temporary = tempfile.TemporaryDirectory(prefix='http-guard-mutation-summary-')
        self.addCleanup(temporary.cleanup)
        self.root = Path(temporary.name).resolve()
        self.summary = self.root / 'summary.md'
        self.env = {name: value for name, value in os.environ.items()
                    if not name.startswith('GIT_') and name not in ('BASH_ENV', 'ENV')}
        self.env.update(GIT_CONFIG_NOSYSTEM='1', GIT_CONFIG_GLOBAL=os.devnull, GITHUB_STEP_SUMMARY=str(self.summary))
        script = self.root / 'Build/Scripts/mutation-summary.py'
        script.parent.mkdir(parents=True)
        shutil.copyfile(workflow_files.ROOT / 'Build/Scripts/mutation-summary.py', script)
        self.git('init', '--quiet', '--initial-branch=fixture')
        self.git('config', 'user.name', 'Local QA fixture')
        self.git('config', 'user.email', 'qa-fixture@invalid')
        self.source('Classes/Before.php', [f'line {number}' for number in range(1, 31)])
        self.env['CHANGE_BASE'] = self.git('rev-parse', 'HEAD').strip()
        # The change renames the file, rewrites line 5 and adds lines 21 to 34.
        self.git('mv', 'Classes/Before.php', 'Classes/After.php')
        self.source('Classes/After.php', [f'line {number}' for number in range(1, 5)] + ['line five']
                    + [f'line {number}' for number in range(6, 21)] + [f'added {number}' for number in range(21, 35)]
                    + [f'line {number}' for number in range(21, 31)])

    def git(self, *arguments):
        return subprocess.run(['git', *arguments], cwd=self.root, env=self.env, capture_output=True,
                              text=True, check=True, timeout=10).stdout

    def source(self, name, lines):
        path = self.root / name
        path.parent.mkdir(exist_ok=True)
        path.write_text('\n'.join(lines) + '\n', encoding='utf-8')
        self.git('add', 'Classes')
        self.git('commit', '--quiet', '-m', 'fixture')

    def mutant(self, line, mutator, diff='-old\n+new', file='Classes/After.php'):
        return {'id': 'fixture', 'diff': f'\n{diff}\n', 'processOutput': '',
                'mutator': {'mutatorName': mutator, 'originalFilePath': str(self.root / file), 'originalStartLine': line,
                            'originalSourceCode': '', 'mutatedSourceCode': ''}}

    def run_step(self, **results):
        """Write a report like that of Infection, then run the shell block of the workflow."""
        if results:
            results = {'escaped': [], 'timeouted': [], 'uncovered': [], 'killed': []} | results
            report = self.root / '.Build/reports/infection-native.json'
            report.parent.mkdir(parents=True, exist_ok=True)
            report.write_text(json.dumps({'stats': {'totalMutantsCount': sum(map(len, results.values()))}} | results))
        run = subprocess.run(['bash', '-c', workflow_files.shell(WORKFLOW, STEP)], cwd=self.root, env=self.env,
                             capture_output=True, text=True, check=False, timeout=30)
        self.assertEqual((0, ''), (run.returncode, run.stderr))
        return run.stdout.splitlines(), self.summary.read_text(encoding='utf-8') if self.summary.exists() else ''

    def run_refused(self, reason, **results):
        """Run the step with a value that it has to refuse before git sees it."""
        with self.assertRaises(AssertionError) as refusal:
            self.run_step(**results)
        self.assertIn(f'ValueError: {reason}', str(refusal.exception))
        self.assertFalse(self.summary.exists())

    def test_unnoticed_mutants_on_changed_lines_come_first(self):
        log, summary = self.run_step(escaped=[self.mutant(4, 'OldLine'), self.mutant(21, 'AddedLine')],
                                     uncovered=[self.mutant(5, 'RewrittenLine')], timeouted=[self.mutant(35, 'MovedLine')],
                                     killed=[self.mutant(22, 'NoticedLine')])
        self.assertIn('### Mutants that no test noticed: 4 of 5\n\n2 escaped, 1 timed out, 1 not covered by a test.', summary)
        changed, other = summary.split(CHANGED)[1].split(OTHER)
        self.assertTrue(changed.startswith(': 2\n') and other.startswith(': 2\n'), summary)
        for text, expected in ((changed, ['After.php:5</code> RewrittenLine, not covered by a test', 'After.php:21</code> AddedLine, escaped']),
                               (other, ['After.php:4</code> OldLine, escaped', 'After.php:35</code> MovedLine, timed out'])):
            for entry in expected:
                self.assertIn(entry, text)
        self.assertNotIn('NoticedLine', summary)
        self.assertEqual(['::warning file=Classes/After.php,line=5,title=No test notices this mutant::'
                          'RewrittenLine, not covered by a test%0A-old%0A+new',
                          '::warning file=Classes/After.php,line=21,title=No test notices this mutant::AddedLine, escaped%0A-old%0A+new'], log[:2])
        self.assertIn('4 mutants were not noticed by a test, 2 of them on lines that this change adds or modifies', log[2])

    def test_ten_lines_are_annotated_once_and_the_list_stays_complete(self):
        log, summary = self.run_step(escaped=[self.mutant(line, name) for line in range(21, 33) for name in ('First', 'Second')])
        self.assertEqual([f'::warning file=Classes/After.php,line={line},title=No test notices this mutant::First, escaped%0A-old%0A+new'
                          for line in range(21, 31)], log[:-1])
        self.assertEqual(24, summary.count('<details>'))

    def test_complete_measurement_lists_every_file_without_annotations(self):
        self.env['CHANGE_BASE'] = ''
        log, summary = self.run_step(escaped=[self.mutant(21, 'AddedLine')])
        self.assertEqual([], log)
        self.assertIn('#### All files: 1\n', summary)

    def test_skipped_measurement_is_not_reported_as_a_result(self):
        log, summary = self.run_step()
        self.assertEqual((['No mutation report: nothing was measured.'], ''), (log, summary))

    def test_source_text_ends_neither_its_block_nor_the_command(self):
        diff = '-```\n+</details>\n::error::100% of `````'
        log, summary = self.run_step(escaped=[self.mutant(21, 'Mutator', diff)])
        self.assertIn(f'\n\n``````diff\n{diff}\n``````\n\n</details>\n', summary)
        self.assertEqual(2, len(log))
        self.assertTrue(log[0].endswith('%0A-```%0A+</details>%0A::error::100%25 of `````'), log[0])

    def test_long_list_stays_below_the_limit_of_github(self):
        long = '+' + 'ä' * 40_000
        _, summary = self.run_step(escaped=[self.mutant(line, 'Added', long) for line in range(21, 35)],
                                   uncovered=[self.mutant(4, 'Old', long)])
        self.assertLess(len(summary.encode()), 1024 * 1024)
        self.assertEqual(11, summary.count('<details>'))
        for omitted in (3, 1):
            self.assertIn(f'\nNot shown: {omitted}. The artifact `native-mutation-results` has the complete report.\n', summary)

    def test_only_a_commit_id_and_a_measured_file_reach_git(self):
        self.run_refused('Not a measured file: Tests/After.php', escaped=[self.mutant(21, 'Mutator', file='Tests/After.php')])
        self.run_refused('Not a measured file: Classes/../After.php', escaped=[self.mutant(21, 'Mutator', file='Classes/../After.php')])
        for base in ('--output=summary.md', 'HEAD', self.env['CHANGE_BASE'][:39], self.env['CHANGE_BASE'] + '\n'):
            self.env['CHANGE_BASE'] = base
            self.run_refused('CHANGE_BASE is no commit ID', escaped=[self.mutant(21, 'Mutator')])

    def test_step_follows_every_measurement_and_decides_nothing(self):
        step = workflow_files.step(WORKFLOW, STEP)
        condition = "matrix.coverage-id == 'fixed-core14-g8'"
        self.assertIn(f'\n        if: ${{{{ !cancelled() && {condition} }}}}\n        continue-on-error: true\n', step)
        self.assertIn(f'\n        if: {condition}\n', workflow_files.step(WORKFLOW, MEASUREMENT))
        self.assertIn(' --logger-github=false ', workflow_files.shell(WORKFLOW, MEASUREMENT))
        text = workflow_files.text(WORKFLOW)
        self.assertLess(text.index(MEASUREMENT), text.index(STEP))
        self.assertIn('\n          name: native-mutation-results\n', text)


if __name__ == '__main__':
    unittest.main()
