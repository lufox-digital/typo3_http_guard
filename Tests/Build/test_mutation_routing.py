# SPDX-License-Identifier: GPL-2.0-or-later
# SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
"""Offline Git/argv controls; the recording tool does not measure an MSI."""
import json
import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[2]
WORKFLOW = ROOT / '.github/workflows/verification.yml'
CONFIGURATION = 'infection.native.json5'
PHP_SNAPSHOT = ROOT / 'Classes/HttpGuard/PolicyException.php'
STEP_NAME = 'Enforce native mutation thresholds for the changed source or full qualification'


def left_out(configuration):
    """Return the classes that a configuration of Infection does not measure."""
    source = json.loads((ROOT / configuration).read_text(encoding='utf-8'))['source']
    return [f'Classes/{name}' for name in source.get('excludes', [])]


def mutation_step():
    # Execute the actual literal shell block. Full YAML syntax is checked by
    # actionlint separately; refuse ambiguity or a non-literal block here.
    lines = WORKFLOW.read_text(encoding='utf-8').splitlines(keepends=True)
    starts = [index for index, line in enumerate(lines)
              if line.strip() == f'- name: {STEP_NAME}']
    if len(starts) != 1:
        raise ValueError('Expected one native mutation workflow step')
    start = starts[0]
    step_indent = len(lines[start]) - len(lines[start].lstrip())
    for index in range(start + 1, len(lines)):
        line = lines[index]
        indent = len(line) - len(line.lstrip())
        if line.strip() and indent <= step_indent:
            break
        if line.strip() == 'run: |':
            content_indent = indent + 2
            content = []
            for child in lines[index + 1:]:
                if child.strip() and len(child) - len(child.lstrip()) < content_indent:
                    break
                content.append(child[content_indent:] if child.strip() else '\n')
            if not content:
                raise ValueError('Native mutation shell block is empty')
            return ''.join(content)
    raise ValueError('Expected a literal native mutation shell block')


class MutationRoutingTest(unittest.TestCase):
    def setUp(self):
        self.temporary = tempfile.TemporaryDirectory(prefix='http-guard-mutation-route-')
        self.addCleanup(self.temporary.cleanup)
        self.root = Path(self.temporary.name)
        self.step = mutation_step()
        self.env = os.environ.copy()
        for name in tuple(self.env):
            if name.startswith('GIT_') or name in ('BASH_ENV', 'ENV'):
                del self.env[name]
        self.env.update(GIT_CONFIG_NOSYSTEM='1', GIT_CONFIG_GLOBAL=os.devnull,
                        MUTATION_EVENT='pull_request', RECORDING_EXIT='0')
        self.git('init', '--quiet', '--initial-branch=fixture')
        self.git('config', 'user.name', 'Local QA fixture')
        self.git('config', 'user.email', 'qa-fixture@invalid')
        self.git('config', 'core.fileMode', 'true')
        for name in ('Classes/Direct.php', 'Classes/Nested/Contract.php', 'README.md'):
            path = self.root / name
            path.parent.mkdir(parents=True, exist_ok=True)
            if path.suffix == '.php':
                # Immutable byte copy; this test never executes the copied source.
                shutil.copyfile(PHP_SNAPSHOT, path)
                path.chmod(0o644)
            else:
                path.write_text('fixture baseline\n')
        shutil.copyfile(ROOT / CONFIGURATION, self.root / CONFIGURATION)
        scripts = self.root / 'Build/Scripts'
        scripts.mkdir(parents=True)
        for name in ('changed-code.php', 'require-mutation-report.py'):
            shutil.copyfile(ROOT / 'Build/Scripts' / name, scripts / name)
        self.git('add', '.')
        self.git('commit', '--quiet', '-m', 'fixture baseline')
        self.base = self.git('rev-parse', 'HEAD').stdout.strip()
        self.env['MUTATION_DIFF_BASE'] = self.base
        self.trace = self.root / 'infection.trace'
        self.env['RECORDING_TRACE'] = str(self.trace)
        self.env['TMPDIR'] = str(self.root / 'owned-temporary')
        Path(self.env['TMPDIR']).mkdir()
        self.env['RUNNER_TEMP'] = str(self.root / 'runner-temporary')
        self.coverage({'Classes/Direct.php': 3, 'Classes/Nested/Contract.php': 0})
        self.report = self.root / '.Build/reports/infection-native-summary.json'
        self.env['RECORDING_REPORT'] = str(self.report)
        runner = self.root / '.Build/vendor/bin/infection'
        runner.parent.mkdir(parents=True)
        runner.write_text("""#!/usr/bin/env bash
set -euo pipefail
printf '%s\\0' "$@" > "$RECORDING_TRACE"
if [[ -n "$RECORDING_REPORT" ]]; then
  mkdir -p "${RECORDING_REPORT%/*}"
  printf '{}' > "$RECORDING_REPORT"
fi
exit "$RECORDING_EXIT"
""")
        runner.chmod(0o755)

    def coverage(self, statements):
        """Write the report of the step before, which names every class with the number of its statements."""
        report = Path(self.env['RUNNER_TEMP']) / 'coverage/full-clover.xml'
        report.parent.mkdir(parents=True, exist_ok=True)
        report.write_text('<coverage><project>' + ''.join(
            f'<file name="{name}"><metrics statements="{count}" coveredstatements="0"/></file>'
            for name, count in statements.items()) + '</project></coverage>')

    def git(self, *args):
        return subprocess.run(['git', *args], cwd=self.root, env=self.env,
                              capture_output=True, text=True, check=True, timeout=10)

    def change(self, name):
        self.edit_file(name)
        self.git('add', name)
        self.git('commit', '--quiet', '-m', 'fixture change')

    def edit_file(self, name):
        with (self.root / name).open('a') as output:
            output.write(';\n' if name.endswith('.php') else 'changed fixture\n')

    def run_step(self):
        result = subprocess.run(['bash', '-c', self.step], cwd=self.root, env=self.env,
                                capture_output=True, text=True, check=False, timeout=10)
        self.assertEqual([], list(Path(self.env['TMPDIR']).iterdir()),
                         'The owned changed-file list must be removed on every exit')
        return result

    def arguments(self):
        values = self.trace.read_bytes().split(b'\0')
        self.assertEqual(b'', values.pop(), 'Recorder output must be NUL terminated')
        return [value.decode() for value in values]

    def assert_common_scope(self):
        args = self.arguments()
        for flag in ('--with-uncovered', '--with-timeouts', '--only-covering-test-cases',
                     '--threads=1', '--ignore-msi-with-no-mutations'):
            self.assertIn(flag, args)
        self.assertEqual(['--configuration', CONFIGURATION], args[:2])
        self.assertFalse(any(value.startswith(('--min-msi', '--min-covered-msi', '--ignore',
                                               '--exclude', '--filter=', '--git-diff'))
                             for value in args if value != '--ignore-msi-with-no-mutations'))
        self.assertEqual(1, args.count('--'))

    def selected_paths(self):
        args = self.arguments()
        return args[args.index('--') + 1:]

    def test_invalid_comparison_rejected_without_measurement(self):
        self.env['MUTATION_DIFF_BASE'] = 'invalid-base'
        result = self.run_step()
        self.assertEqual(2, result.returncode, result.stderr)
        self.assertFalse(self.trace.exists())

    def test_missing_comparison_object_rejected_without_measurement(self):
        self.env['MUTATION_DIFF_BASE'] = 'e' * 40
        result = self.run_step()
        self.assertNotEqual(0, result.returncode)
        self.assertFalse(self.trace.exists())

    def test_documentation_only_skips_without_score_claim(self):
        self.change('README.md')
        result = self.run_step()
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertIn('skipped', result.stdout)
        self.assertNotIn('90', result.stdout)
        self.assertFalse(self.trace.exists())

    def test_direct_production_php_is_measured(self):
        self.change('Classes/Direct.php')
        result = self.run_step()
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertTrue(self.trace.exists(), result.stdout)
        self.assert_common_scope()
        self.assertEqual(['Classes/Direct.php'], self.selected_paths())

    def test_nested_production_php_is_measured(self):
        self.change('Classes/Nested/Contract.php')
        result = self.run_step()
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertTrue(self.trace.exists(), result.stdout)
        self.assert_common_scope()
        self.assertEqual(['Classes/Nested/Contract.php'], self.selected_paths())

    def test_a_class_with_another_comment_or_layout_only_is_not_measured(self):
        path = self.root / 'Classes/Direct.php'
        path.write_text(path.read_text().replace('final class', '/** @internal */\nfinal  class') + '// The end\n')
        path.chmod(0o755)
        self.git('commit', '--quiet', '-am', 'fixture comment')
        result = self.run_step()
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertIn('skipped', result.stdout)
        self.assertNotIn('90', result.stdout)
        self.assertFalse(self.trace.exists())
        self.change('Classes/Nested/Contract.php')
        self.assertEqual(0, self.run_step().returncode)
        self.assertEqual(['Classes/Nested/Contract.php'], self.selected_paths())

    def compare(self, before, after):
        nested = self.root / 'Classes/Nested/Contract.php'
        for code in (before, after):
            self.env['MUTATION_DIFF_BASE'] = self.git('rev-parse', 'HEAD').stdout.strip()
            nested.write_text(f'<?php\n{code}\n')
            self.git('commit', '--quiet', '-am', 'fixture class')
        result = self.run_step()
        self.assertEqual(0, result.returncode, result.stderr)
        return result

    def test_a_class_that_only_lost_the_former_namespaces_is_not_measured(self):
        after = 'namespace Lufox\\HttpGuard\\B;\nuse Lufox\\LfHttpGuard\\C;\nfinal class A { use \\Lufox\\HttpGuard\\D; }'
        before = after.replace('Lufox\\HttpGuard', 'Netresearch\\HttpGuard').replace('Lufox\\LfHttpGuard', 'Netresearch\\NrHttpGuard')
        self.assertEqual(3, before.count('Netresearch'))
        self.assertIn('skipped', self.compare(before, after).stdout)
        self.assertFalse(self.trace.exists())

    def test_another_import_namespace_or_declaration_is_measured(self):
        for before, after in (
                # Another import can change the meaning of a name in the code below it.
                ('namespace B;\nuse C\\D;\nfinal class A {}', 'namespace B;\nuse C\\E as D;\nfinal class A {}'),
                ('namespace B;\nfinal class A {}', 'namespace C;\nfinal class A {}'),
                ('namespace Lufox\\HttpGuard;\nfinal class A {}', 'namespace Netresearch\\HttpGuard;\nfinal class A {}'),
                ('final class A { use First; }', 'final class A { use Second; }'),
                ('final class A {}', 'abstract class A {}')):
            with self.subTest(after=after):
                self.compare(before, after)
                self.assertTrue(self.trace.exists())
                self.assertEqual(['Classes/Nested/Contract.php'], self.selected_paths())
                self.trace.unlink()

    def test_a_failing_comparison_of_the_code_is_propagated_without_measurement(self):
        self.change('Classes/Direct.php')
        (self.root / 'Build/Scripts/changed-code.php').write_text('<?php exit(77);')
        result = self.run_step()
        self.assertEqual(77, result.returncode, result.stderr)
        self.assertFalse(self.trace.exists())

    def test_deleted_only_source_skips_without_score_claim(self):
        self.git('rm', 'Classes/Direct.php')
        self.git('commit', '--quiet', '-m', 'fixture deletion')
        result = self.run_step()
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertIn('skipped', result.stdout)
        self.assertNotIn('90', result.stdout)
        self.assertFalse(self.trace.exists())

    def test_merge_group_measures_the_changed_source(self):
        self.env['MUTATION_EVENT'] = 'merge_group'
        self.change('Classes/Nested/Contract.php')
        result = self.run_step()
        self.assertEqual(0, result.returncode, result.stderr)
        self.assert_common_scope()
        self.assertEqual(['Classes/Nested/Contract.php'], self.selected_paths())

    def test_merge_group_without_comparison_commit_is_rejected(self):
        self.env['MUTATION_EVENT'] = 'merge_group'
        self.env['MUTATION_DIFF_BASE'] = ''
        self.change('Classes/Direct.php')
        result = self.run_step()
        self.assertEqual(2, result.returncode, result.stderr)
        self.assertFalse(self.trace.exists())

    def test_non_pr_events_preserve_full_scope(self):
        for event in ('push', 'schedule', 'workflow_dispatch'):
            with self.subTest(event=event):
                self.env['MUTATION_EVENT'] = event
                self.env['MUTATION_DIFF_BASE'] = 'not-used'
                result = self.run_step()
                self.assertEqual(0, result.returncode, result.stderr)
                self.assert_common_scope()
                self.assertEqual([], self.selected_paths())

    def test_renamed_and_modified_production_php_is_measured(self):
        self.git('mv', 'Classes/Nested/Contract.php', 'Classes/Renamed.php')
        self.edit_file('Classes/Renamed.php')
        self.git('add', 'Classes')
        self.git('commit', '--quiet', '-m', 'fixture rename and edit')
        status = self.git('diff', '--name-status', self.base, 'HEAD').stdout
        self.assertTrue(status.startswith('R'), status)
        result = self.run_step()
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertTrue(self.trace.exists(), result.stdout)
        self.assert_common_scope()
        self.assertEqual(['Classes/Renamed.php'], self.selected_paths())

    def test_literal_unusual_names_remain_separate_argv_values(self):
        names = ['Classes/Space name.php', 'Classes/Comma,name.php',
                 'Classes/Literal$(touch SHOULD_NOT_EXIST).php',
                 'Classes/-Leading.php', 'Classes/Nested/Line\nbreak.php']
        for name in names:
            path = self.root / name
            path.parent.mkdir(parents=True, exist_ok=True)
            shutil.copyfile(PHP_SNAPSHOT, path)
        self.git('add', 'Classes')
        self.git('commit', '--quiet', '-m', 'literal path fixtures')
        result = self.run_step()
        self.assertEqual(0, result.returncode, result.stderr)
        self.assert_common_scope()
        self.assertCountEqual(names, self.selected_paths())
        self.assertFalse((self.root / 'SHOULD_NOT_EXIST').exists())

    def test_symlink_source_is_rejected_without_measurement(self):
        (self.root / 'Classes/Linked.php').symlink_to('Direct.php')
        self.git('add', 'Classes')
        self.git('commit', '--quiet', '-m', 'symlink fixture')
        result = self.run_step()
        self.assertEqual(2, result.returncode, result.stderr)
        self.assertFalse(self.trace.exists())

    def test_git_diff_failure_is_propagated_without_measurement(self):
        self.change('Classes/Direct.php')
        actual_git = shutil.which('git')
        self.assertIsNotNone(actual_git)
        tools = self.root / 'recording-tools'
        tools.mkdir()
        stub = tools / 'git'
        stub.write_text('#!/usr/bin/env bash\nset -euo pipefail\n'
                        'if [[ "$1" == diff ]]; then exit 76; fi\n'
                        'exec "$ACTUAL_GIT" "$@"\n')
        stub.chmod(0o755)
        self.env['ACTUAL_GIT'] = actual_git
        self.env['PATH'] = str(tools) + os.pathsep + self.env['PATH']
        result = self.run_step()
        self.assertEqual(76, result.returncode, result.stderr)
        self.assertFalse(self.trace.exists())

    def test_a_measurement_without_a_report_fails_when_a_changed_class_has_code(self):
        """Infection ends successfully and writes nothing when no test runs any of the named classes."""
        self.report.parent.mkdir(parents=True)
        self.report.write_text('{"of": "an earlier run"}')
        self.env['RECORDING_REPORT'] = ''
        self.change('Classes/Direct.php')
        self.change('Classes/Nested/Contract.php')
        result = self.run_step()
        self.assertEqual(1, result.returncode, result.stderr)
        self.assertIn('Classes/Direct.php', result.stderr)
        self.assertNotIn('Classes/Nested/Contract.php', result.stderr)

    def test_a_measurement_without_a_report_fails_when_the_coverage_does_not_know_the_class(self):
        self.env['RECORDING_REPORT'] = ''
        self.coverage({'Classes/Nested/Contract.php': 0})
        self.change('Classes/Direct.php')
        result = self.run_step()
        self.assertEqual(1, result.returncode, result.stderr)
        self.assertIn('Classes/Direct.php', result.stderr)

    def test_a_changed_interface_alone_needs_no_report(self):
        self.env['RECORDING_REPORT'] = ''
        self.change('Classes/Nested/Contract.php')
        result = self.run_step()
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertIn('nothing to measure', result.stdout)
        self.assertEqual(['Classes/Nested/Contract.php'], self.selected_paths())

    def test_the_complete_measurement_always_needs_a_report(self):
        self.env.update(MUTATION_EVENT='push', RECORDING_REPORT='')
        result = self.run_step()
        self.assertEqual(1, result.returncode, result.stderr)
        self.assertIn('no report', result.stderr)

    def test_a_class_that_the_configuration_leaves_out_is_not_selected(self):
        name = left_out(CONFIGURATION)[0]
        path = self.root / name
        path.parent.mkdir(parents=True)
        shutil.copyfile(PHP_SNAPSHOT, path)
        self.git('add', 'Classes')
        self.git('commit', '--quiet', '-m', 'class outside the measurement')
        result = self.run_step()
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertIn('skipped', result.stdout)
        self.assertFalse(self.trace.exists())
        self.change('Classes/Direct.php')
        self.assertEqual(0, self.run_step().returncode)
        self.assertEqual(['Classes/Direct.php'], self.selected_paths())

    def test_both_configurations_leave_out_the_same_existing_classes(self):
        self.assertEqual(left_out(CONFIGURATION), left_out('infection.json5'))
        for name in left_out(CONFIGURATION):
            with self.subTest(name=name):
                self.assertRegex(name, r'^Classes/[\w/]+\.php$')
                self.assertTrue((ROOT / name).is_file())

    def test_recorded_measurement_failure_cannot_turn_green(self):
        self.change('Classes/Nested/Contract.php')
        self.env['RECORDING_EXIT'] = '79'
        result = self.run_step()
        self.assertEqual(79, result.returncode, result.stderr)

if __name__ == '__main__':
    unittest.main()
