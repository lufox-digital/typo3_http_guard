# SPDX-License-Identifier: GPL-2.0-or-later
# SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
"""The bundled address registers, the rules derived from them and the weekly comparison with IANA."""
import hashlib
import importlib.util
import io
import json
import os
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile
import unittest.mock

sys.path.insert(0, str(Path(__file__).resolve().parent))
import workflow_files  # noqa: E402

SCRIPT = workflow_files.ROOT / 'Build/Scripts/check-address-registers.py'
SPEC = importlib.util.spec_from_file_location('check_address_registers', SCRIPT)
REGISTERS = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(REGISTERS)
CORPUS = REGISTERS.CORPUS


def register(*records):
    """Return a register in the format of IANA."""
    rows = ''.join('<record>' + ''.join(f'<{name}>{value}</{name}>' for name, value in record.items()) + '</record>'
                   for record in records)
    return f'<registry xmlns="http://www.iana.org/assignments"><registry>{rows}</registry></registry>'.encode()


class ComparisonTest(unittest.TestCase):
    def setUp(self):
        self.sources = {source['url']: (CORPUS / source['file']).read_bytes()
                        for source in json.loads((CORPUS / 'sources.json').read_text())['sources']
                        if source['id'].startswith('iana-')}
        self.asked = []

    def compare(self, change=lambda url, content: content):
        """Run the comparison with the bundled registers as those of today, after a change."""
        def answer(url, timeout):
            self.asked.append(url)
            return io.BytesIO(change(url, self.sources[url]))

        output, errors = io.StringIO(), io.StringIO()
        with unittest.mock.patch.object(REGISTERS.urllib.request, 'urlopen', answer), \
                unittest.mock.patch('sys.stdout', output), unittest.mock.patch('sys.stderr', errors):
            result = REGISTERS.main()
        return result, output.getvalue(), errors.getvalue()

    def replace(self, old, new):
        """Replace a text that exactly one register contains once."""
        self.assertEqual(1, sum(content.count(old) for content in self.sources.values()), old)
        return lambda url, content: content.replace(old, new)

    def test_equal_registers_pass(self):
        result, output, errors = self.compare()
        self.assertEqual((0, ''), (result, errors))
        self.assertEqual('iana-ipv4-special: 25 blocks bundled, none different\n'
                         'iana-ipv6-special: 25 blocks bundled, none different\n'
                         'iana-ipv6-unicast: 51 blocks bundled, none different\n', output)
        self.assertEqual(list(self.sources), self.asked)

    def test_a_new_block_is_reported(self):
        added = b'<record><address>203.0.115.0/24</address><global>False</global></record><record'
        result, output, errors = self.compare(
            lambda url, content: content.replace(b'<record', added, 1) if 'ipv4' in url else content)
        self.assertEqual(1, result)
        self.assertIn('iana-ipv4-special: 25 blocks bundled, 1 different\n  added: 203.0.115.0/24 (global: False)\n', output)
        self.assertEqual('Renew the bundled registers as security-corpus/README.md describes.\n', errors)

    def test_a_removed_block_is_reported(self):
        result, output, _ = self.compare(self.replace(b'<address>192.88.99.0/24</address>', b'<address>192.88.98.0/24</address>'))
        self.assertEqual(1, result)
        self.assertRegex(output, r'  added: 192\.88\.98\.0/24 .*\n  removed: 192\.88\.99\.0/24 ')

    def test_a_changed_status_is_reported(self):
        result, output, _ = self.compare(
            lambda url, content: content.replace(b'<status>ALLOCATED</status>', b'<status>RESERVED</status>', 1))
        self.assertEqual(1, result)
        self.assertRegex(output, r'iana-ipv6-unicast: 51 blocks bundled, 1 different\n  changed: \S+ \(status: ALLOCATED; now status: RESERVED\)\n')

    def test_a_new_name_or_reference_does_not_matter(self):
        old = REGISTERS.blocks(register({'address': '10.0.0.0/8', 'name': 'Private-Use', 'spec': 'RFC1918', 'global': 'False'}))
        new = REGISTERS.blocks(register({'address': '10.0.0.0/8', 'name': 'Private', 'spec': 'RFC9999', 'global': 'False'}))
        self.assertEqual([], REGISTERS.differences(old, new))

    def test_an_answer_in_another_format_is_not_equal(self):
        # Without this check two empty lists would be equal.
        known = {'address': '10.0.0.0/8', 'global': 'False'}
        for content in (b'<html/>', register(), register(known, {'global': 'False'}), register(known, {'address': '0.0.0.0/8'})):
            with self.subTest(content=content), self.assertRaises(ValueError):
                REGISTERS.blocks(content)

    def test_a_failure_is_no_difference(self):
        # The process has no proxy that answers and no other way out.
        environment = {**os.environ, 'https_proxy': 'http://127.0.0.1:9', 'HTTPS_PROXY': 'http://127.0.0.1:9', 'no_proxy': '', 'NO_PROXY': ''}
        result = subprocess.run([sys.executable, str(SCRIPT)], env=environment, text=True, capture_output=True, timeout=30)
        self.assertEqual((2, ''), (result.returncode, result.stdout))
        self.assertIn('The address registers were not compared: ', result.stderr)

    def test_only_iana_is_asked(self):
        with unittest.mock.patch.object(REGISTERS.urllib.request, 'urlopen') as request, self.assertRaises(ValueError):
            REGISTERS.download('https://www.iana.org.example/assignments/register.xml')
        request.assert_not_called()


class BundledDataTest(unittest.TestCase):
    """The comparison reads the bundled registers, but the guard reads the rules derived from them."""

    def setUp(self):
        self.rules = json.loads((CORPUS / 'address-rules.json').read_text())

    def bundled(self, name):
        return REGISTERS.blocks((CORPUS / 'sources' / f'{name}.xml').read_bytes())

    def test_the_rules_contain_every_special_block(self):
        blocks = {address.strip() for name in ('iana-ipv4-special-registry', 'iana-ipv6-special-registry')
                  for addresses in self.bundled(name) for address in addresses.split(',')}
        rules = self.rules['iana_special_rules']
        self.assertEqual(51, len(rules))
        self.assertEqual(blocks, {rule['cidr'] for rule in rules})
        self.assertEqual({'deny'}, {rule['public'] for rule in rules})

    def test_the_rules_contain_every_allocated_ipv6_block(self):
        status = {}
        for block, value in self.bundled('iana-ipv6-unicast-address-assignments').items():
            status.setdefault(value, set()).add(block)
        self.assertEqual({'status: ALLOCATED', 'status: RESERVED'}, set(status))
        self.assertEqual(status['status: ALLOCATED'], {rule['cidr'] for rule in self.rules['ipv6_allocated_global_prefixes']})
        self.assertEqual(status['status: RESERVED'], {rule['cidr'] for rule in self.rules['ipv6_reserved_global_prefixes']})

    def test_the_generator_writes_the_bundled_cases(self):
        """The README tells a maintainer to run it after a change of the rules, with whatever Python is installed."""
        with tempfile.TemporaryDirectory(prefix='http-guard-corpus-') as temporary:
            copy = Path(temporary)
            (copy / 'scripts').mkdir()
            for name in ('address-rules.json', 'scripts/generate-corpus.py'):
                shutil.copyfile(CORPUS / name, copy / name)
            subprocess.run([sys.executable, str(copy / 'scripts/generate-corpus.py')], check=True, capture_output=True, timeout=30)
            for name in ('address-cases.json', 'uri-cases.json', 'endpoint-cases.json'):
                with self.subTest(file=name):
                    self.assertEqual((CORPUS / name).read_text(encoding='utf-8'), (copy / name).read_text(encoding='utf-8'))

    def test_the_recorded_hashes_fit_the_files(self):
        entries = json.loads((CORPUS / 'derived-hashes.json').read_text())
        sources = json.loads((CORPUS / 'sources.json').read_text())
        entries += sources['sources'] + sources['derived_files']
        recorded = [(entry['sha256'], entry['file']) for entry in entries]
        recorded += [line.split() for line in (CORPUS / 'checksums.sha256').read_text().splitlines()]
        self.assertGreater(len(recorded), 20)
        for digest, file in recorded:
            with self.subTest(file=file):
                self.assertEqual(digest, hashlib.sha256((CORPUS / file).read_bytes()).hexdigest())


class WeeklyRunTest(unittest.TestCase):
    STEP = 'Require security checks and applicable PR quality checks to succeed'

    def gate(self, event, **results):
        needed = {job: {'result': 'success'} for job in workflow_files.needs(workflow_files.jobs('security.yml')['gate'])}
        if event != 'pull_request':
            needed['pr-quality'] = {'result': 'skipped'}
        needed.update({job.replace('_', '-'): {'result': result} for job, result in results.items()})
        environment = {**os.environ, 'RESULTS': json.dumps(needed), 'EVENT_NAME': event, 'IS_DRAFT': 'false'}
        return subprocess.run(['bash', '-c', workflow_files.shell('security.yml', self.STEP)], env=environment,
                              capture_output=True, timeout=30).returncode

    def test_the_comparison_runs_weekly_and_by_hand(self):
        job = workflow_files.jobs('security.yml')['address-registers']
        self.assertIn("\n    if: github.event_name == 'schedule' || github.event_name == 'workflow_dispatch'\n", job)
        self.assertIn(' Build/Scripts/check-address-registers.py\n', job)

    def test_the_gate_requires_it_only_then(self):
        for event in ('schedule', 'workflow_dispatch'):
            with self.subTest(event=event):
                self.assertEqual(0, self.gate(event))
                self.assertNotEqual(0, self.gate(event, address_registers='failure'))
                self.assertNotEqual(0, self.gate(event, address_registers='skipped'))
        for event in ('pull_request', 'push', 'merge_group'):
            with self.subTest(event=event):
                self.assertEqual(0, self.gate(event, address_registers='skipped'))
                self.assertNotEqual(0, self.gate(event, address_registers='skipped', fixture_integrity='failure'))


if __name__ == '__main__':
    unittest.main()
