# SPDX-License-Identifier: GPL-2.0-or-later
# SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
"""Run the real step of the three gates that GitHub requires before a merge."""
import json
import os
from pathlib import Path
import subprocess
import sys
import unittest

sys.path.insert(0, str(Path(__file__).resolve().parent))
import workflow_files  # noqa: E402

GATES = {
    'ci.yml': 'Require build checks and the applicable sign-off check',
    'verification.yml': 'Require every dependency to succeed',
    'security.yml': 'Require security checks and applicable PR quality checks to succeed',
}
EVENTS = {
    'ci.yml': ('pull_request', 'draft', 'merge_group', 'push', 'workflow_dispatch'),
    'verification.yml': ('pull_request', 'draft', 'merge_group', 'push', 'schedule', 'workflow_dispatch'),
    'security.yml': ('pull_request', 'draft', 'merge_group', 'push', 'schedule', 'workflow_dispatch'),
}
# The jobs that do not run for an event and that the gate therefore accepts as skipped.
SKIPPED = {
    ('ci.yml', 'push'): {'dco'},
    ('ci.yml', 'workflow_dispatch'): {'dco'},
    ('security.yml', 'pull_request'): {'address-registers'},
    ('security.yml', 'draft'): {'address-registers', 'pr-quality'},
    ('security.yml', 'merge_group'): {'address-registers', 'pr-quality', 'secret-scanning'},
    ('security.yml', 'push'): {'address-registers', 'pr-quality'},
    ('security.yml', 'schedule'): {'pr-quality'},
    ('security.yml', 'workflow_dispatch'): {'pr-quality'},
}
# It runs after a merge only and sends the coverage to an outside service.
NOT_REQUIRED = {'verification.yml': {'coverage-upload'}}
# These steps only inform: the list of unnoticed mutants, and the service that receives the coverage.
MAY_FAIL = {'verification.yml': 2}


class GateConditionsTest(unittest.TestCase):
    def opens(self, name, event, results):
        """Run the step of a gate with the results that GitHub would pass on."""
        environment = {
            'PATH': os.environ['PATH'],
            'EVENT_NAME': 'pull_request' if event == 'draft' else event,
            'IS_DRAFT': 'true' if event == 'draft' else 'false',
            'RESULTS': json.dumps({job: {'result': result, 'outputs': {}} for job, result in results.items()}),
        }
        return subprocess.run(['bash', '-c', workflow_files.shell(name, GATES[name])], env=environment,
                              capture_output=True, timeout=30).returncode == 0

    def test_a_gate_needs_the_success_of_every_job(self):
        for name, events in EVENTS.items():
            jobs = workflow_files.needs(workflow_files.jobs(name)['gate'])
            for event in events:
                skipped = SKIPPED.get((name, event), set())
                good = {job: 'skipped' if job in skipped else 'success' for job in jobs}
                self.assertTrue(self.opens(name, event, good), f'{name} {event}')
                for job in jobs:
                    for bad in {'failure', 'cancelled', 'skipped'} - {good[job]}:
                        with self.subTest(workflow=name, event=event, job=job, result=bad):
                            self.assertFalse(self.opens(name, event, good | {job: bad}))

    def test_a_gate_waits_for_every_job_of_its_workflow(self):
        for name in GATES:
            with self.subTest(workflow=name):
                jobs = workflow_files.jobs(name)
                waited, pending = {'gate'}, ['gate']
                while pending:
                    for job in workflow_files.needs(jobs[pending.pop()]):
                        if job not in waited:
                            waited.add(job)
                            pending.append(job)
                self.assertEqual(NOT_REQUIRED.get(name, set()), set(jobs) - waited)

    def test_a_gate_also_runs_after_a_failed_job(self):
        """GitHub would skip it otherwise, and a skipped required check does not stop a merge."""
        for name in GATES:
            with self.subTest(workflow=name):
                self.assertIn('\n    if: always()\n', workflow_files.jobs(name)['gate'])

    def test_no_other_step_and_no_job_may_fail_unnoticed(self):
        for name in GATES:
            with self.subTest(workflow=name):
                allowed = [line for line in workflow_files.text(name).splitlines() if 'continue-on-error' in line]
                self.assertEqual(['        continue-on-error: true'] * MAY_FAIL.get(name, 0), allowed)


if __name__ == '__main__':
    unittest.main()
