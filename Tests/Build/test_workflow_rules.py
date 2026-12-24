# SPDX-License-Identifier: GPL-2.0-or-later
# SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
"""Rules that hold for several workflow files at once."""
import json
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


class ReleaseRequirementsTest(unittest.TestCase):
    """The release gate reads the result of a whole run, not of its gate job.

    A job outside that gate job does not hold up a pull request, but its failure
    would stop the next release. Every such job must be named here, and what it
    does with other services must not fail the run.
    """

    OPTIONAL = {'verification.yml': ['coverage-upload']}

    def test_every_job_is_needed_by_the_gate_or_named_as_optional(self):
        for name in workflow_files.required_workflows():
            with self.subTest(workflow=name):
                jobs = workflow_files.jobs(name)
                optional = self.OPTIONAL.get(name, [])
                if 'gate' in jobs:
                    self.assertCountEqual([job for job in jobs if job != 'gate' and job not in optional],
                                          workflow_files.needs(jobs['gate']))
                else:
                    self.assertEqual(1, len(jobs), 'Several jobs need a gate job that waits for all of them')

    def test_failed_coverage_upload_does_not_fail_the_run(self):
        step = workflow_files.step('verification.yml', 'Upload measured Unit and transport coverage')
        self.assertIn('\n        continue-on-error: true\n', step)
        limit = re.search(r'^        timeout-minutes: (\d+)$', step, flags=re.MULTILINE)
        job = workflow_files.jobs('verification.yml')['coverage-upload']
        self.assertIn(step, job)
        # GitHub cancels a job that reaches its limit; the step has to end first.
        self.assertLess(int(limit.group(1)), int(re.search(r'^    timeout-minutes: (\d+)$', job, flags=re.MULTILINE).group(1)))

    def test_coverage_upload_still_checks_the_signature_of_its_program(self):
        # Version 7.1.1 continues after a failed signature check without it.
        self.assertIn('\n          fail_ci_if_error: true\n',
                      workflow_files.step('verification.yml', 'Upload measured Unit and transport coverage'))


class ActionPinsTest(unittest.TestCase):
    def test_every_pinned_action_names_its_version(self):
        # Renovate reads the version from the comment. It ignores a commit
        # without one, so such an action would never be updated.
        comments = {}
        for path in sorted(workflow_files.WORKFLOWS.glob('*.y*ml')):
            for number, line in enumerate(path.read_text(encoding='utf-8').splitlines(), 1):
                used = re.match(r'\s*(?:- )?uses:\s*(\S+)(.*)$', line)
                # Own workflows have no version. The shared ones of the
                # organisation follow main, as .github/zizmor.yml states.
                if used is None or re.match(r'\./|lufox-digital/[^@]+@main$', used.group(1)):
                    continue
                with self.subTest(line=f'{path.name}:{number}'):
                    self.assertRegex(used.group(1), r'^[\w.-]+/[\w./-]+@[0-9a-f]{40}$')
                    self.assertRegex(used.group(2), r'^ # v?\d+(\.\d+)*$')
                comments.setdefault(used.group(1), set()).add(used.group(2))
        self.assertGreater(len(comments), 10)
        self.assertEqual({}, {action: found for action, found in comments.items() if len(found) > 1},
                         'One commit cannot be two versions')


class PinnedVersionsTest(unittest.TestCase):
    """The exact TYPO3 and Guzzle versions that three workflows install."""

    PACKAGES = {'core': 'typo3/cms-core', 'guzzle': 'guzzlehttp/guzzle',
                'promises': 'guzzlehttp/promises', 'psr7': 'guzzlehttp/psr7'}

    @classmethod
    def setUpClass(cls):
        ci, verification, security = (workflow_files.text(name) for name in ('ci.yml', 'verification.yml', 'security.yml'))
        rows = json.loads(re.search(r'^      extra-matrix: \|-\n((?: {8}.+\n)+)', ci, re.MULTILINE)[1])
        exact = r"'(\d+\.\d+\.\d+)'\n"
        cls.ci = [tuple(row[name] for name in cls.PACKAGES) for row in rows]
        cls.transport = re.findall(r'\s+'.join(f'{name}: {exact}' for name in cls.PACKAGES), verification)
        cls.audited = re.findall(r'^ +- (\d+\.\d+\.\d+)$', security, re.MULTILINE)

    def test_the_three_workflows_install_the_same_versions(self):
        cores, sdks = {row[0] for row in self.ci}, {row[1:] for row in self.ci}
        self.assertEqual({(core, *sdk) for core in cores for sdk in sdks}, set(self.ci))
        self.assertEqual({(max(cores), *sdk) for sdk in sdks}, set(self.transport))
        self.assertEqual(cores, set(self.audited))

    def test_renovate_finds_every_version(self):
        managers = json.loads((workflow_files.ROOT / 'renovate.json').read_text())['customManagers']
        transport = [version for row in self.transport for version in zip(self.PACKAGES.values(), row)]
        expected = {'ci.yml': [version for row in self.ci for version in zip(self.PACKAGES.values(), row)],
                    'verification.yml': transport,
                    'security.yml': [('typo3/cms-core', version) for version in self.audited]}
        for name, versions in expected.items():
            found = [(manager['depNameTemplate'].replace('{{{depName}}}', match.groupdict().get('depName', '')), match['currentValue'])
                     for manager in managers
                     if any(re.search(pattern[1:-1], f'.github/workflows/{name}') for pattern in manager['managerFilePatterns'])
                     for expression in manager['matchStrings']
                     for match in re.finditer(expression.replace('(?<', '(?P<'), workflow_files.text(name))]
            with self.subTest(workflow=name):
                self.assertEqual(sorted(versions), sorted(found))

    def test_conditions_and_artifacts_name_an_existing_row(self):
        verification = workflow_files.text('verification.yml')
        rows = re.findall(r'^ +coverage-id: (.+)$', verification, re.MULTILINE)
        used = re.findall(r"matrix\.coverage-id [!=]= '(.+?)'|name: native-coverage-([\w-]+)$", verification, re.MULTILINE)
        self.assertEqual(6, len(set(rows)))
        self.assertEqual({'fixed-core14-g8'}, {condition or artifact for condition, artifact in used})
        self.assertIn('fixed-core14-g8', rows)


if __name__ == '__main__':
    unittest.main()
