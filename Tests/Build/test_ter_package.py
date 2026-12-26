# SPDX-License-Identifier: GPL-2.0-or-later
# SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
"""Compare what Tailor would send to the TER with the canonical package.

Tailor is no dependency of this repository. selected() repeats how its method
createZipArchiveFromPath() chooses files: version 1.7.0 inserts an entry into a
pattern between slashes, version 2.1.0 quotes the entry first.
"""
import io
import json
import os
from pathlib import Path
import re
import shutil
import subprocess
import tarfile
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[2]
LIST = 'Build/ExcludeFromPackaging.php'
# What a checkout contains besides the versioned files.
LOCAL_FILES = ('.Build/vendor/autoload.php', '.rector-cache/entry', 'Documentation-GENERATED-temp/Index.html',
               'vendor/autoload.php', 'composer.lock', '.env')


def inserted(entry):
    if re.search(r'(?<!\\)/', entry):
        raise ValueError(f'The slash ends the pattern: {entry}')
    return entry


def quoted(entry):
    return re.escape(entry.replace('\\/', '/'))


class TerPackageTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        temporary = tempfile.TemporaryDirectory(prefix='http-guard-ter-package-')
        cls.addClassCleanup(temporary.cleanup)
        cls.root = Path(temporary.name) / 'checkout'
        names = subprocess.run(['git', '-C', str(ROOT), 'ls-files', '-z', '--cached', '--others', '--exclude-standard'],
                               capture_output=True, check=True).stdout.decode().split('\0')
        for name in filter(None, names):
            if (ROOT / name).is_file():
                (cls.root / name).parent.mkdir(parents=True, exist_ok=True)
                shutil.copyfile(ROOT / name, cls.root / name)
        # The builder reads the time of the commit.
        git = ['git', '-C', str(cls.root), '-c', 'user.name=Fixture', '-c', 'user.email=fixture@example.org', '-c', 'commit.gpgSign=false']
        for command in (['init', '--quiet'], ['commit', '--quiet', '--allow-empty', '-m', 'Checkout']):
            subprocess.run(git + command, capture_output=True, check=True)
        for name in LOCAL_FILES:
            (cls.root / name).parent.mkdir(parents=True, exist_ok=True)
            (cls.root / name).write_text('local\n')
        package = Path(temporary.name) / 'canonical.zip'
        subprocess.run(['python3', 'Build/Scripts/build-extension.py', '--output', str(package)],
                       cwd=cls.root, capture_output=True, check=True)
        cls.canonical = set(json.loads(Path(f'{package}.manifest.json').read_text())['files'])
        cls.excluded = json.loads(subprocess.run(
            ['php', '-r', 'echo json_encode(require $argv[1], JSON_THROW_ON_ERROR);', str(cls.root / LIST)],
            capture_output=True, check=True).stdout)

    def selected(self, pattern):
        directories = [re.compile(pattern(entry), re.IGNORECASE) for entry in self.excluded['directories']]
        files = [re.compile(pattern(entry) + '$', re.IGNORECASE) for entry in self.excluded['files']]
        found = set()
        for directory, children, names in os.walk(self.root):
            path = Path(directory).relative_to(self.root)
            children[:] = [name for name in children
                           if not any(rule.match((path / name).as_posix()) for rule in directories)]
            found.update((path / name).as_posix() for name in names if not any(rule.search(name) for rule in files))
        return found

    def test_both_versions_of_tailor_select_the_canonical_package(self):
        for version, pattern in (('1.7.0', inserted), ('2.1.0', quoted)):
            with self.subTest(version=version):
                selected = self.selected(pattern)
                self.assertEqual([], sorted(selected - self.canonical), 'Files that do not belong to the package')
                self.assertEqual([], sorted(self.canonical - selected), 'Files that are missing in the package')

    def test_every_file_that_typo3_reads_in_the_root_belongs_to_the_package(self):
        self.assertEqual(set(), {path.name for path in self.root.glob('ext_*')} - self.canonical)

    def test_both_release_workflows_name_this_list(self):
        for name in ('release.yml', 'ter-publish.yml'):
            with self.subTest(workflow=name):
                self.assertIn(f'\n      exclude-from-packaging: {LIST}\n', (ROOT / '.github/workflows' / name).read_text(encoding='utf-8'))

    def test_the_composer_package_has_the_same_files(self):
        """GitHub builds the archives that Composer and the release offer with the rules of .gitattributes."""
        with tempfile.TemporaryDirectory(prefix='http-guard-composer-package-') as temporary:
            source = Path(temporary) / 'source'
            shutil.copytree(self.root, source, ignore=shutil.ignore_patterns('.git', '.Build', 'vendor'))
            git = ['git', '-C', str(source), '-c', 'user.name=x', '-c', 'user.email=x@example.invalid', '-c', 'commit.gpgsign=false']
            for arguments in (['init', '--quiet'], ['add', '--all', '--force'], ['commit', '--quiet', '-m', 'package']):
                subprocess.run([*git, *arguments], check=True, capture_output=True)
            archive = subprocess.run([*git, 'archive', '--format=tar', 'HEAD'], check=True, capture_output=True).stdout
        with tarfile.open(fileobj=io.BytesIO(archive)) as package:
            found = {member.name for member in package if member.isfile()}
        self.assertEqual([], sorted(found - self.canonical), 'Files that do not belong to the package')
        self.assertEqual([], sorted(self.canonical - found), 'Files that are missing in the package')

    def test_entries_are_names_of_the_checkout_and_no_patterns(self):
        for entry in self.excluded['directories']:
            with self.subTest(directory=entry):
                self.assertTrue((self.root / entry.replace('\\/', '/')).is_dir())
        names = {name for _, _, files in os.walk(self.root) for name in files}
        self.assertEqual([], sorted(set(self.excluded['files']) - names))


if __name__ == '__main__':
    unittest.main()
