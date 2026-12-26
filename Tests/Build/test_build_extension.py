"""Regression tests for reading released package data without executing it."""
# SPDX-License-Identifier: GPL-2.0-or-later
# SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
import json
import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest
import zipfile


BUILDER = Path(__file__).resolve().parents[2] / 'Build/Scripts/build-extension.py'


class ReleasedPackageDataTest(unittest.TestCase):
    """Exercise immutable package reads using an isolated hostile source fixture."""

    def setUp(self):
        """Commit hostile historical data, then install the trusted verifier locally."""
        self.temporary = tempfile.TemporaryDirectory()
        self.addCleanup(self.temporary.cleanup)
        self.directory = Path(self.temporary.name)
        self.source = self.directory / 'source'
        self.source.mkdir()
        self.files = {
            'composer.json': json.dumps({
                'name': 'lufox/lf-http-guard',
                'extra': {'typo3/cms': {'extension-key': 'lf_http_guard'}},
            }).encode(),
            'ext_emconf.php': b'<?php // fixture\n',
            'ext_localconf.php': b'<?php // fixture\n',
            'README.md': b'Historical package data\n',
            'LICENSE.txt': b'GPL fixture\n',
            'LICENSE-HttpGuard.txt': b'MIT fixture\n',
            'LICENSES.md': b'License attribution fixture\n',
            'Classes/HttpGuard/AddressClassifier.php': b'<?php // fixture\n',
            'Classes/HttpGuard/GuardConfig.php': b'<?php // fixture\n',
            'Configuration/Services.yaml': b'services: {}\n',
            'Documentation/guides.xml': b'<guides/>\n',
            'Documentation/Index.rst': b'Fixture manual\n',
            'Documentation/.editorconfig': b'[*.rst]\nindent_size = 4\n',
            'Documentation/Localization.de_DE/.editorconfig': b'[*.rst]\nindent_size = 4\n',
            'Resources/Private/HttpGuard/data/security-corpus/address-rules.json': b'{}\n',
            'Resources/binary-fixture.bin': b'first\n\x00second\n\xffthird',
        }
        for name, data in self.files.items():
            path = self.source / name
            path.parent.mkdir(parents=True, exist_ok=True)
            path.write_bytes(data)
        old_builder = self.source / 'Build/Scripts/build-extension.py'
        old_builder.parent.mkdir(parents=True)
        old_builder.write_text(
            "from pathlib import Path\n"
            "Path('executed-release-code').write_text('unsafe')\n"
            "raise SystemExit('Historical source code must not run')\n"
        )
        (self.source / '.gitattributes').write_text('* export-ignore\n')
        self.git('init', '--quiet')
        self.git('config', 'user.name', 'Package test fixture')
        self.git('config', 'user.email', 'fixture@example.invalid')
        self.git('config', 'commit.gpgsign', 'false')
        self.revision = self.commit()
        # The executable is the current trusted verifier, while the historical
        # Git blob above remains malicious and must be treated as data only.
        old_builder.write_bytes(BUILDER.read_bytes())
        self.builder = old_builder
        self.output = self.directory / 'package.zip'

    def git(self, *arguments, data=None):
        """Run a checked Git operation within the disposable fixture repository."""
        return subprocess.run(
            ['git', '-C', str(self.source), *arguments], input=data,
            stdout=subprocess.PIPE, stderr=subprocess.PIPE, check=True,
        ).stdout.strip()

    def commit(self, already_staged=False):
        """Commit the fixture's staged data and return its immutable source SHA."""
        if not already_staged:
            self.git('add', '--all')
        self.git('commit', '--quiet', '-m', 'Isolated package fixture')
        return self.git('rev-parse', 'HEAD').decode()

    def build(self, revision=None):
        """Run the trusted verifier against selected source data and capture its exit."""
        self.output.unlink(missing_ok=True)
        return subprocess.run(
            ['python3', str(self.builder), '--source-revision',
             revision or self.revision, '--output', str(self.output)],
            cwd=self.source, stdout=subprocess.PIPE, stderr=subprocess.PIPE,
        )

    def read_package(self):
        """Read all package members as bytes without extracting or executing them."""
        with zipfile.ZipFile(self.output) as archive:
            return {name: archive.read(name) for name in archive.namelist()}

    def read_times(self):
        """Read the distinct modification times of all package members."""
        with zipfile.ZipFile(self.output) as archive:
            return {member.date_time for member in archive.infolist()}

    def test_historical_code_and_worktree_changes_cannot_affect_package(self):
        """Keep historical bytes independent of live files and historical builder code."""
        (self.source / 'README.md').write_text('Current checkout differs\n')
        result = self.build()
        self.assertEqual(0, result.returncode, result.stderr.decode())
        self.assertEqual(self.files, self.read_package())
        self.assertFalse((self.source / 'executed-release-code').exists())
        self.assertNotIn('Build/Scripts/build-extension.py', self.read_package())
        self.assertNotIn('.gitattributes', self.read_package())

    def test_files_carry_the_time_of_their_commit(self):
        """Give every version its own file times, because OPcache compares them after an update."""
        subprocess.run(
            ['git', '-C', str(self.source), 'commit', '--quiet', '--allow-empty', '-m', 'Later version'],
            env={**os.environ, 'GIT_COMMITTER_DATE': '2031-02-03T04:05:06+01:00'}, check=True,
        )
        later = (2031, 2, 3, 3, 5, 6)
        self.assertEqual(0, self.build(self.git('rev-parse', 'HEAD').decode()).returncode)
        self.assertEqual({later}, self.read_times())
        self.assertEqual(0, self.build().returncode)
        self.assertNotIn(later, self.read_times())
        subprocess.run(['python3', str(self.builder), '--output', str(self.output)],
                       cwd=self.source, stdout=subprocess.DEVNULL, check=True)
        self.assertEqual({later}, self.read_times())

    def test_a_release_with_the_former_names_stays_verifiable(self):
        """Accept each package name with its own extension key only, and record both."""
        composer = self.source / 'composer.json'
        for package, key, accepted in (
                ('netresearch/nr-http-guard', 'nr_http_guard', True),
                ('lufox/lf-http-guard', 'nr_http_guard', False),
                ('netresearch/nr-http-guard', 'lf_http_guard', False),
                ('lufox/other', 'lf_http_guard', False),
                ('lufox/lf-http-guard', 'lf_http_guard', True)):
            with self.subTest(package=package, key=key):
                composer.write_text(json.dumps({
                    'name': package, 'extra': {'typo3/cms': {'extension-key': key}}}))
                result = self.build(self.commit())
                manifest = self.output.with_suffix('.zip.manifest.json')
                self.assertEqual(accepted, result.returncode == 0, result.stderr.decode())
                self.assertEqual(accepted, self.output.exists())
                if accepted:
                    record = json.loads(manifest.read_text())
                    self.assertEqual([package, key], [record['package'], record['extension_key']])

    def test_optional_root_files_are_packaged_only_when_the_source_has_them(self):
        """Package TYPO3's optional root files when present; older sources stay valid."""
        result = self.build()
        self.assertEqual(0, result.returncode, result.stderr.decode())
        self.assertNotIn('ext_tables.sql', self.read_package())
        self.assertNotIn('ext_conf_template.txt', self.read_package())
        (self.source / 'ext_tables.sql').write_bytes(b'CREATE TABLE fixture (id int);\n')
        (self.source / 'ext_conf_template.txt').write_bytes(b'fixture = 1\n')
        (self.source / 'ext_other.sql').write_bytes(b'not part of the package\n')
        result = self.build(self.commit())
        self.assertEqual(0, result.returncode, result.stderr.decode())
        package = self.read_package()
        self.assertEqual(b'CREATE TABLE fixture (id int);\n', package['ext_tables.sql'])
        self.assertEqual(b'fixture = 1\n', package['ext_conf_template.txt'])
        self.assertNotIn('ext_other.sql', package)

    def test_worktree_build_packages_present_optional_root_files_and_rejects_links(self):
        """Read optional root files from the worktree as regular files only."""
        def build_worktree():
            self.output.unlink(missing_ok=True)
            return subprocess.run(
                ['python3', str(self.builder), '--output', str(self.output)],
                cwd=self.source, stdout=subprocess.PIPE, stderr=subprocess.PIPE,
            )
        result = build_worktree()
        self.assertEqual(0, result.returncode, result.stderr.decode())
        self.assertNotIn('ext_tables.sql', self.read_package())
        (self.source / 'ext_tables.sql').write_bytes(b'CREATE TABLE fixture (id int);\n')
        result = build_worktree()
        self.assertEqual(0, result.returncode, result.stderr.decode())
        self.assertEqual(b'CREATE TABLE fixture (id int);\n', self.read_package()['ext_tables.sql'])
        self.assertNotIn('ext_conf_template.txt', self.read_package())
        outside = self.directory / 'outside.txt'
        outside.write_bytes(b'outside the source\n')
        (self.source / 'ext_conf_template.txt').symlink_to(outside)
        result = build_worktree()
        self.assertNotEqual(0, result.returncode)
        self.assertIn(b'Missing or symlinked source: ext_conf_template.txt', result.stderr)

    def test_editor_boundary_uses_selected_source_metadata_in_both_directions(self):
        """Apply only selected-source editor exclusions despite opposite live metadata."""
        attributes = self.source / '.gitattributes'
        declarations = (
            '/Documentation/.editorconfig export-ignore\n'
            '/Documentation/Localization.de_DE/.editorconfig export-ignore\n'
        )
        # A historical source has no explicit declarations. Opposite live
        # metadata must not retrospectively change that released package.
        attributes.write_text(declarations)
        result = self.build(self.revision)
        self.assertEqual(0, result.returncode, result.stderr.decode())
        self.assertEqual(self.files, self.read_package())

        # Commit only the new metadata, retaining the historical malicious
        # builder as data. The selected source must control the exclusion.
        self.git('add', '.gitattributes')
        revision = self.commit(already_staged=True)
        attributes.write_text('* export-ignore\n')
        result = self.build(revision)
        self.assertEqual(0, result.returncode, result.stderr.decode())
        expected = {
            name: data for name, data in self.files.items()
            if name not in (
                'Documentation/.editorconfig',
                'Documentation/Localization.de_DE/.editorconfig',
            )
        }
        self.assertEqual(expected, self.read_package())
        self.assertFalse((self.source / 'executed-release-code').exists())

    def test_source_metadata_symlink_is_rejected_before_reading_target(self):
        """Reject symlinked source attributes before reading their external target."""
        target = self.directory / 'external-attributes'
        target.write_text('/Documentation/.editorconfig export-ignore\n')
        attributes = self.source / '.gitattributes'
        attributes.unlink()
        attributes.symlink_to(target)
        revision = self.commit()
        result = self.build(revision)
        self.assertNotEqual(0, result.returncode)
        self.assertIn(b'Non-regular Git packaging metadata: .gitattributes', result.stderr)
        self.assertFalse(self.output.exists())

    def test_selected_symlink_is_rejected_before_reading_target(self):
        """Reject a packaged symlink before reading its nonexistent external target."""
        target = self.source / 'composer.json'
        target.unlink()
        target.symlink_to(self.directory / 'nonexistent-external-json')
        revision = self.commit()
        result = self.build(revision)
        self.assertNotEqual(0, result.returncode)
        self.assertIn(b'Non-regular Git source: composer.json', result.stderr)
        self.assertFalse(self.output.exists())

    def test_required_directory_symlink_is_rejected(self):
        """Reject a required package directory represented by a source symlink."""
        shutil.rmtree(self.source / 'Classes')
        (self.source / 'Classes').symlink_to(self.directory)
        revision = self.commit()
        result = self.build(revision)
        self.assertNotEqual(0, result.returncode)
        self.assertIn(b'Non-regular Git source: Classes', result.stderr)

    def test_gitlink_in_packaged_directory_is_rejected(self):
        """Reject submodule entries within an otherwise allowed package directory."""
        self.git('update-index', '--add', '--cacheinfo',
                 '160000,' + self.revision + ',Classes/foreign-submodule')
        revision = self.commit(already_staged=True)
        result = self.build(revision)
        self.assertNotEqual(0, result.returncode)
        self.assertIn(b'Non-regular Git source: Classes/foreign-submodule', result.stderr)

    def test_revision_must_be_a_full_commit_object(self):
        """Reject symbolic, malformed and non-commit source revision arguments."""
        invalid = ['HEAD', '--all', self.revision[:12], 'f' * 39,
                   self.git('rev-parse', 'HEAD^{tree}').decode(),
                   self.git('rev-parse', 'HEAD:README.md').decode()]
        for revision in invalid:
            with self.subTest(revision=revision):
                result = self.build(revision)
                self.assertNotEqual(0, result.returncode)
                self.assertFalse(self.output.exists())

    def test_blob_replace_reference_cannot_substitute_release_data(self):
        """Read the original blob even when a Git replacement reference exists."""
        blob = self.git('rev-parse', 'HEAD:README.md').decode()
        replacement = self.git('hash-object', '-w', '--stdin', data=b'Substituted blob\n').decode()
        self.git('replace', blob, replacement)
        result = self.build()
        self.assertEqual(0, result.returncode, result.stderr.decode())
        self.assertEqual(self.files, self.read_package())

    def test_commit_replace_reference_cannot_substitute_release_tree(self):
        """Read the original tree even when its commit has a replacement reference."""
        (self.source / 'README.md').write_text('Substituted tree\n')
        self.git('add', 'README.md')
        replacement = self.commit(already_staged=True)
        self.git('replace', self.revision, replacement)
        result = self.build()
        self.assertEqual(0, result.returncode, result.stderr.decode())
        self.assertEqual(self.files, self.read_package())


if __name__ == '__main__':
    unittest.main()
