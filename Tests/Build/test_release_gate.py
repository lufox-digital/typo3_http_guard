# SPDX-License-Identifier: GPL-2.0-or-later
# SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
"""Run the real step of the release gate against a substitute for GitHub.

The substitute answers the two requests of the step, filters runs by the query
parameters as the API does, and moves the clock forward instead of sleeping.
"""
import json
import os
from pathlib import Path
import re
import subprocess
import sys
import tempfile
import unittest

sys.path.insert(0, str(Path(__file__).resolve().parent))
import workflow_files  # noqa: E402

COMMIT = 'a' * 40
OTHER = 'b' * 40
START = 1_800_000_000

GH = r'''#!/usr/bin/env bash
set -euo pipefail
[[ "$1" == api && "$3" == --jq && $# == 4 && "$GH_TOKEN" == dummy ]] || exit 64
echo "$2" >> "$FIXTURE_ROOT/requests"
now=$(( $(< "$FIXTURE_ROOT/clock") - FIXTURE_START ))
if ! answer=$(jq -c --arg address "$2" --argjson now "$now" --from-file "$FIXTURE_ROOT/github.jq" "$FIXTURE_ROOT/github.json"); then
  # The real program prints the body of an error to the standard output.
  echo '{"message":"Request failed"}'
  exit 1
fi
jq -r "$4" <<< "$answer"
'''
GITHUB = r'''
($address | split("?")) as [$path, $query]
| ($query | split("&") | map(split("=") | {(.[0]): .[1]}) | add) as $query
| if $path == "repos/example/project/compare/refs/heads/main...\(.sha)" and .relation != null then
    {status: .relation}
  elif $path | test("^repos/example/project/actions/workflows/[^/]+/runs$") then
    if any(.outages[]; .[0] <= $now and $now < .[1]) then error("HTTP 502") else . end
    | [.runs[]
       | select(.workflow == ($path | split("/")[5]))
       | select($query.head_sha == null or $query.head_sha == .head_sha)
       | select($query.event == null or $query.event == .event)
       | select($query.branch == null or $query.branch == .head_branch)
       | ([.states[] | select(.[0] <= $now)] | last) as $state
       | select($state != null)
       | {id, status: $state[1], conclusion: $state[2], html_url: "https://github.example/runs/\(.id)"}]
    | sort_by(-.id)
    | {total_count: length, workflow_runs: .[:($query.per_page // "30" | tonumber)]}
  else error("HTTP 404") end
'''
DATE = '''#!/usr/bin/env bash
[[ "$*" == +%s ]] || exit 64
echo "$(< "$FIXTURE_ROOT/clock")"
'''
SLEEP = '''#!/usr/bin/env bash
[[ "$1" =~ ^[1-9][0-9]*$ && $# == 1 ]] || exit 64
now=$(< "$FIXTURE_ROOT/clock")
echo $(( now + $1 )) > "$FIXTURE_ROOT/clock"
'''


class ReleaseGateTest(unittest.TestCase):
    def setUp(self):
        temporary = tempfile.TemporaryDirectory(prefix='http-guard-release-gate-')
        self.addCleanup(temporary.cleanup)
        self.root = Path(temporary.name)
        tools = self.root / 'tools'
        tools.mkdir()
        for name, content in (('gh', GH), ('date', DATE), ('sleep', SLEEP)):
            (tools / name).write_text(content)
            (tools / name).chmod(0o755)
        (self.root / 'github.jq').write_text(GITHUB)
        self.env = {
            'PATH': str(tools) + os.pathsep + os.environ['PATH'], 'HOME': str(self.root),
            'FIXTURE_ROOT': str(self.root), 'FIXTURE_START': str(START),
            'GITHUB_STEP_SUMMARY': str(self.root / 'summary'),
            'GH_TOKEN': 'dummy', 'REPO': 'example/project', 'SHA': COMMIT, 'WAIT_MINUTES': '330',
        }
        self.required = workflow_files.required_workflows()
        self.fixture = {'sha': COMMIT, 'relation': 'behind', 'outages': [], 'runs': []}
        for workflow in self.required:
            self.add_run(workflow)

    def add_run(self, workflow, *states, event='push', branch='main', sha=COMMIT):
        self.fixture['runs'].append({
            'id': 1000 + len(self.fixture['runs']), 'workflow': workflow, 'event': event, 'head_branch': branch,
            'head_sha': sha, 'states': list(states or [(0, 'completed', 'success')]),
        })

    def replace_run(self, workflow, *states, **details):
        self.fixture['runs'] = [run for run in self.fixture['runs'] if run['workflow'] != workflow]
        if states or details:
            self.add_run(workflow, *states, **details)

    def run_gate(self):
        for name in ('requests', 'summary'):
            (self.root / name).write_text('')
        (self.root / 'clock').write_text(f'{START}\n')
        (self.root / 'github.json').write_text(json.dumps(self.fixture))
        script = self.root / 'step.sh'
        script.write_text(workflow_files.shell('release-gate.yml', workflow_files.RELEASE_GATE_STEP))
        # The options that GitHub uses for "shell: bash".
        result = subprocess.run(['bash', '--noprofile', '--norc', '-eo', 'pipefail', str(script)], cwd=self.root,
                                env=self.env, capture_output=True, text=True, check=False, timeout=60)
        self.minutes = (int((self.root / 'clock').read_text()) - START) // 60
        self.requests = (self.root / 'requests').read_text().splitlines()
        return result

    def assert_accepted(self):
        result = self.run_gate()
        self.assertEqual(0, result.returncode, result.stdout + result.stderr)
        self.assertNotIn('::error::', result.stdout)
        summary = (self.root / 'summary').read_text()
        for workflow in self.required:
            self.assertRegex(summary, re.escape(workflow) + r': https://github\.example/runs/\d+\n')

    def assert_refused(self, reason):
        result = self.run_gate()
        self.assertEqual(1, result.returncode, result.stdout + result.stderr)
        errors = [line for line in result.stdout.splitlines() if line.startswith('::error::')]
        self.assertEqual(1, len(errors), result.stdout + result.stderr)
        self.assertIn(reason, errors[0])
        self.assertEqual('', (self.root / 'summary').read_text())

    def test_commit_of_main_with_successful_push_runs_is_accepted(self):
        for relation in ('behind', 'identical'):
            with self.subTest(relation=relation):
                self.fixture['relation'] = relation
                self.assert_accepted()
                self.assertEqual(0, self.minutes)

    def test_commit_outside_main_is_refused_although_its_runs_succeeded(self):
        for relation in ('diverged', 'ahead', '', 'null'):
            with self.subTest(relation=relation):
                self.fixture['relation'] = relation
                self.assert_refused('is not a commit of main')
                self.assertEqual(1, len(self.requests), 'No run may be read for such a commit')

    def test_unknown_commit_is_refused(self):
        self.fixture['relation'] = None
        self.assert_refused('could not compare')

    def test_each_required_workflow_must_succeed(self):
        for workflow in self.required:
            with self.subTest(workflow=workflow):
                before = list(self.fixture['runs'])
                self.replace_run(workflow, (0, 'completed', 'failure'))
                self.assert_refused(f"{workflow} ended with 'failure'")
                self.fixture['runs'] = before

    def test_every_other_conclusion_is_refused(self):
        for conclusion in ('cancelled', 'timed_out', 'skipped', 'neutral', 'startup_failure', None):
            with self.subTest(conclusion=conclusion):
                self.replace_run('ci.yml', (0, 'completed', conclusion))
                self.assert_refused(f"ci.yml ended with '{conclusion or 'none'}'")

    def test_successful_runs_of_other_events_and_branches_do_not_count(self):
        for details in ({'event': 'pull_request', 'branch': 'feature'}, {'event': 'schedule'},
                        {'event': 'workflow_dispatch'}, {'event': 'push', 'branch': 'feature'},
                        {'event': 'merge_group', 'branch': 'gh-readonly-queue/main/pr-1'}, {'sha': OTHER}):
            with self.subTest(**details):
                self.env['WAIT_MINUTES'] = '1'
                self.replace_run('verification.yml', **details)
                self.assert_refused('Not finished after 1 minutes: verification.yml:missing')

    def test_failed_scheduled_run_does_not_stop_a_release(self):
        # The weekly run also fails for new advisories and unreachable services.
        self.add_run('verification.yml', (0, 'completed', 'failure'), event='schedule')
        self.assert_accepted()

    def test_newest_push_run_decides(self):
        self.add_run('ci.yml', (0, 'completed', 'failure'))
        self.assert_refused("ci.yml ended with 'failure'")

    def test_unfinished_runs_are_awaited(self):
        self.replace_run('verification.yml', (0, 'queued', None), (120, 'in_progress', None),
                         (900, 'completed', 'success'))
        self.assert_accepted()
        self.assertEqual(15, self.minutes)

    def test_failure_after_waiting_is_refused(self):
        self.replace_run('verification.yml', (0, 'in_progress', None), (180, 'completed', 'failure'))
        self.assert_refused("verification.yml ended with 'failure'")
        self.assertEqual(3, self.minutes)

    def test_waiting_ends(self):
        self.env['WAIT_MINUTES'] = '5'
        self.replace_run('verification.yml', (0, 'in_progress', None))
        self.assert_refused('Not finished after 5 minutes: verification.yml:in_progress')
        self.assertEqual(5, self.minutes)

    def test_result_that_changes_while_waiting_counts(self):
        # Somebody runs a finished workflow again while the gate still waits.
        self.replace_run('ci.yml', (0, 'completed', 'success'), (60, 'in_progress', None),
                         (180, 'completed', 'failure'))
        self.replace_run('verification.yml', (0, 'in_progress', None), (240, 'completed', 'success'))
        self.assert_refused("ci.yml ended with 'failure'")

    def test_missing_run_is_refused_after_ten_minutes(self):
        self.replace_run('codeql.yml')
        self.assert_refused('No run of codeql.yml')
        self.assertEqual(10, self.minutes)

    def test_short_outage_is_bridged(self):
        # The outage begins when the other runs have been finished for long.
        self.replace_run('verification.yml', (0, 'in_progress', None), (1200, 'completed', 'success'))
        self.fixture['outages'] = [(720, 1080)]
        self.assert_accepted()
        self.assertEqual(20, self.minutes)

    def test_long_outage_is_refused(self):
        self.fixture['outages'] = [(0, 900)]
        self.assert_refused('No run of ci.yml')
        self.assertEqual(10, self.minutes)

    def test_malformed_input_is_refused_without_a_request(self):
        for name, value in (('SHA', 'main'), ('SHA', 'A' * 40), ('SHA', ''), ('WAIT_MINUTES', '0'),
                            ('WAIT_MINUTES', '1.5'), ('WAIT_MINUTES', '')):
            with self.subTest(name=name, value=value):
                before = self.env[name]
                self.env[name] = value
                self.assert_refused('Not a commit ID' if name == 'SHA' else 'wait-minutes')
                self.assertEqual([], self.requests)
                self.env[name] = before


class PublishingWorkflowsTest(unittest.TestCase):
    """The gate protects only what waits for it."""

    CALLERS = {'release.yml': ('verify-tag', 'source-sha', 'release'),
               'ter-publish.yml': ('verify-release', 'sha', 'publish-to-ter')}

    def test_nothing_is_published_before_the_gate(self):
        for name, (resolver, output, publisher) in self.CALLERS.items():
            with self.subTest(workflow=name):
                jobs = workflow_files.jobs(name)
                gate = jobs['required-checks']
                self.assertIn('\n    uses: ./.github/workflows/release-gate.yml\n', gate)
                self.assertIn(f'\n      sha: ${{{{ needs.{resolver}.outputs.{output} }}}}\n', gate)
                self.assertEqual([resolver], workflow_files.needs(gate))
                self.assertNotRegex(gate, r'(?m)^    if:', 'The gate must run for every event')
                self.assertCountEqual([resolver, 'required-checks'], workflow_files.needs(jobs[publisher]))
                self.assertNotRegex(jobs[publisher], r'always\(\)|failure\(\)|cancelled\(\)',
                                    'Such a condition would start the job without the gate')
                self.assertEqual([publisher], [identifier for identifier, job in jobs.items()
                                               if 'TYPO3_TER_ACCESS_TOKEN' in job or ': write' in job])

    def test_existing_release_is_verified_only_after_the_gate(self):
        job = workflow_files.jobs('release.yml')['verify-artifacts']
        self.assertIn('required-checks', workflow_files.needs(job))
        self.assertRegex(job, r"always\(\) && needs\.verify-tag\.result == 'success' &&\s+"
                              r"needs\.required-checks\.result == 'success' &&\s+\(")

    def test_verification_of_an_existing_release_finds_the_gate_job(self):
        title = re.search(r'^    name: (.+)$', workflow_files.jobs('release-gate.yml')['gate'], flags=re.MULTILINE)
        verification = workflow_files.shell('release.yml', 'Require a signed tag and the applicable publisher binding')
        self.assertIn(f'"required-checks / {title.group(1)}"', verification)

    def test_required_workflows_run_for_every_push_to_main(self):
        self.assertEqual(['ci.yml', 'verification.yml', 'security.yml', 'codeql.yml'],
                         workflow_files.required_workflows())
        for name in workflow_files.required_workflows():
            with self.subTest(workflow=name):
                # No path filter may follow: then some commits would have no run.
                self.assertRegex(workflow_files.text(name), r'\n  push:\n    branches: \[main\]\n(?!    )')

    def test_gate_waits_longer_than_the_slowest_required_workflow(self):
        release = workflow_files.jobs('release.yml')['required-checks']
        waits = [int(number) for number in re.findall(r'\d+', re.search(r'wait-minutes: (.+)', release).group(1))]
        gate = workflow_files.jobs('release-gate.yml')['gate']
        limit = int(re.search(r'^    timeout-minutes: (\d+)$', gate, flags=re.MULTILINE).group(1))
        slowest = max(int(number) for name in workflow_files.required_workflows()
                      for line in re.findall(r'^    timeout-minutes: (.+)$', workflow_files.text(name), flags=re.MULTILINE)
                      for number in re.findall(r'\d+', line))
        # One more hour for the jobs before and after it and for free runners.
        self.assertGreaterEqual(max(waits), slowest + 60)
        self.assertGreater(limit, max(waits), 'The step must end with a message before GitHub ends the job')
        self.assertLessEqual(limit, 360, 'GitHub ends every job after 360 minutes')


if __name__ == '__main__':
    unittest.main()
