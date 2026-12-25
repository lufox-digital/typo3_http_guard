# SPDX-License-Identifier: GPL-2.0-or-later
# SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
"""Execute local guards against disposable indexes and deliberate broken wiring."""
import json
import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest

SOURCE = Path(__file__).resolve().parents[2]


class StagedSecretsTest(unittest.TestCase):
    def setUp(self):
        self.temporary = tempfile.TemporaryDirectory(prefix='http-guard-index-')
        self.addCleanup(self.temporary.cleanup)
        self.root = Path(self.temporary.name)
        scripts = self.root / 'Build/Scripts'
        scripts.mkdir(parents=True)
        for name in ('check-staged-secrets.py', 'detect-staged-secret.php'):
            shutil.copyfile(SOURCE / 'Build/Scripts' / name, scripts / name)
        (self.root / '.Build').mkdir()
        (self.root / '.Build/vendor').symlink_to((SOURCE / '.Build/vendor').resolve(), target_is_directory=True)
        self.git('init', '-q')
        self.git('config', 'user.name', 'Synthetic Guard Test')
        self.git('config', 'user.email', 'guard-test@example.invalid')
        self.git('config', 'commit.gpgsign', 'false')
        self.write('baseline.txt', 'ordinary baseline')
        self.git('add', 'baseline.txt')
        self.git('commit', '-qm', 'test: synthetic index baseline')
        self.canary = 'gh' + 'p_' + 'aB3dE6fG9hJ2kL5mN8pQ1rS4tV7wX0yZ3aB6'

    def git(self, *args, input=None):
        result = subprocess.run(['git', '--literal-pathspecs', *args], cwd=self.root,
                                input=input, capture_output=True, check=False)
        self.assertEqual(0, result.returncode, result.stderr.decode(errors='replace'))
        return result.stdout

    def write(self, path, content):
        target = self.root / path
        target.parent.mkdir(parents=True, exist_ok=True)
        target.write_text(content)

    def scan(self, expected):
        result = subprocess.run(['python3', 'Build/Scripts/check-staged-secrets.py'],
                                cwd=self.root, capture_output=True, check=False)
        self.assertEqual(expected, result.returncode, result.stderr.decode(errors='replace'))
        self.assertNotIn(self.canary.encode(), result.stdout + result.stderr)
        return result

    def test_empty_index_checks_available_detector(self):
        self.scan(0)

    def test_ordinary_staged_blob(self):
        self.write('config.json', '{"name":"ordinary documented configuration"}')
        self.git('add', '--', 'config.json')
        self.scan(0)

    def test_detector_source_can_be_staged(self):
        self.git('add', '--', 'Build/Scripts/check-staged-secrets.py', 'Build/Scripts/detect-staged-secret.php')
        self.scan(0)

    def test_aws_secret_assignment_blocked(self):
        synthetic_value = 'Aa1bBb2cCc3dDd4eEe5fFf6gGg7hHh8iIi9jJj0k'
        self.write('credential.txt', 'aws_' + 'secret_access_key = "' + synthetic_value + '"')
        self.git('add', '--', 'credential.txt')
        result = self.scan(1)
        self.assertNotIn(synthetic_value.encode(), result.stdout + result.stderr)

    def test_staged_token_blocked_after_worktree_cleaned(self):
        self.write('credential.txt', self.canary)
        self.git('add', '--', 'credential.txt')
        self.write('credential.txt', '[REDACTED]')
        self.scan(1)

    def test_unstaged_token_not_read(self):
        self.write('credential.txt', '[REDACTED]')
        self.git('add', '--', 'credential.txt')
        self.write('credential.txt', self.canary)
        self.scan(0)

    def test_newline_filename(self):
        self.write('two\nlines.txt', self.canary)
        self.git('add', '--', 'two\nlines.txt')
        self.scan(1)

    def test_tab_filename(self):
        self.write('two\tcolumns.txt', self.canary)
        self.git('add', '--', 'two\tcolumns.txt')
        self.scan(1)

    def test_literal_glob_filename(self):
        self.write('*.txt', self.canary)
        self.write('other.txt', 'ordinary')
        self.git('add', '--', '*.txt', 'other.txt')
        self.scan(1)

    def test_dash_filename(self):
        self.write('--option.txt', self.canary)
        self.git('add', '--', '--option.txt')
        self.scan(1)

    def test_non_utf8_filename(self):
        path = b'invalid-\xff.txt'
        descriptor = self.root.as_posix().encode() + b'/' + path
        with open(descriptor, 'wb') as output:
            output.write(self.canary.encode())
        self.git('add', '--', path)
        self.scan(1)

    def record_secret_baseline(self):
        self.write('old.txt', self.canary)
        self.git('add', '--', 'old.txt')
        self.git('commit', '-qm', 'test: synthetic pre-existing token')

    def test_renamed_blob_scanned(self):
        self.record_secret_baseline()
        self.git('mv', '--', 'old.txt', 'new.txt')
        self.scan(1)

    def test_deleted_blob_not_reintroduced(self):
        self.record_secret_baseline()
        self.git('rm', '--', 'old.txt')
        self.scan(0)

    def test_blob_replace_ref_cannot_mask_staged_secret(self):
        self.write('credential.txt', self.canary)
        self.git('add', '--', 'credential.txt')
        secret_object = self.git('rev-parse', ':credential.txt').strip().decode()
        safe_object = self.git('hash-object', '-w', '--stdin', input=b'ordinary').strip().decode()
        self.git('replace', secret_object, safe_object)
        self.scan(1)

    def test_symlink_target_blob_scanned_without_dereference(self):
        (self.root / 'link').symlink_to(self.canary)
        self.git('add', '--', 'link')
        self.scan(1)

    def test_private_key_header_blocked(self):
        self.write('private.pem', '-----BEGIN ' + 'RSA PRIVATE KEY-----\nsynthetic\n')
        self.git('add', '--', 'private.pem')
        self.scan(1)

    def test_exact_public_synthetic_key_allowed(self):
        path = 'Tests/HttpGuard/Integration/certificates/ca.key'
        target = self.root / path
        target.parent.mkdir(parents=True)
        shutil.copyfile(SOURCE / path, target)
        self.git('add', '--', path)
        self.scan(0)

    def test_changed_synthetic_key_blocked(self):
        path = 'Tests/HttpGuard/Integration/certificates/ca.key'
        self.write(path, (SOURCE / path).read_text() + '\n')
        self.git('add', '--', path)
        self.scan(1)

    def test_public_key_copy_at_other_path_blocked(self):
        self.write('foreign.key', (SOURCE / 'Tests/HttpGuard/Integration/certificates/ca.key').read_text())
        self.git('add', '--', 'foreign.key')
        self.scan(1)

    def test_unmerged_index_rejected(self):
        object_id = self.git('hash-object', '-w', '--stdin', input=b'ordinary').strip()
        records = b''.join(b'100644 ' + object_id + b' ' + stage + b'\tconflict.txt\n'
                           for stage in (b'1', b'2', b'3'))
        self.git('update-index', '--index-info', input=records)
        self.scan(2)

    def test_missing_detector_never_silently_skipped(self):
        (self.root / '.Build/vendor').unlink()
        self.scan(2)

    def test_shell_metacharacters_do_not_execute(self):
        self.write('payload.txt', '$(touch DO_NOT_CREATE); harmless text')
        self.git('add', '--', 'payload.txt')
        self.scan(0)
        self.assertFalse((self.root / 'DO_NOT_CREATE').exists())


class HarnessBindingTest(unittest.TestCase):
    def setUp(self):
        self.temporary = tempfile.TemporaryDirectory(prefix='http-guard-harness-')
        self.addCleanup(self.temporary.cleanup)
        self.root = Path(self.temporary.name)
        shutil.copytree(SOURCE / 'Build/Scripts', self.root / 'Build/Scripts')
        for name in ('AGENTS.md', '.github/copilot-instructions.md', '.github/instructions/php.instructions.md',
                     '.github/instructions/tests.instructions.md', '.github/CODEOWNERS', 'Build/captainhook.json',
                     'README.md', 'README.de.md', 'CONTRIBUTING.de.md',
                     'Documentation/Localization.de_DE/Development/Index.rst',
                     'Build/Fixtures/prepare.py', 'Build/Fixtures/prepare-wire.sh', 'Build/Fixtures/run-matrix.py'):
            self.copy(name)
        # The Makefile includes a file of a development package.
        (self.root / '.Build').mkdir()
        (self.root / '.Build/vendor').symlink_to((SOURCE / '.Build/vendor').resolve(), target_is_directory=True)
        # Copy only documented entry points, never vendor or historical evidence.
        import re
        for document in (self.root / 'AGENTS.md', self.root / '.github/copilot-instructions.md'):
            for link in re.findall(r'\]\(([^)]+)\)', document.read_text()):
                if link.startswith(('https://', 'http://', '#')):
                    continue
                target = (document.parent / link).relative_to(self.root)
                original = SOURCE / target
                if original.is_dir():
                    (self.root / target).mkdir(parents=True, exist_ok=True)
                else:
                    self.copy(target)
        manifest = json.loads((SOURCE / 'composer.json').read_text())
        manifest['scripts'] = {name: 'true' for name in (
            'ci:test:php:cgl', 'ci:test:php:phpstan', 'ci:test:php:unit', 'ci:test:php:functional',
            'ci:test:php:backend')}
        manifest['scripts'].update({
            'check:harness': 'python3 Build/Scripts/verify-harness.py',
            'check:secrets': 'python3 Build/Scripts/check-staged-secrets.py',
            'check:local': 'bash Build/Scripts/check-local-quality.sh'})
        # The other documents and the make targets call more scripts than AGENTS.md.
        for name, command in json.loads((SOURCE / 'composer.json').read_text())['scripts'].items():
            manifest['scripts'].setdefault(name, command)
        self.manifest = manifest
        self.save_manifest()
        self.workflow = self.root / '.github/workflows/ci.yml'
        self.workflow.parent.mkdir(parents=True)
        self.workflow.write_text(
            'jobs:\n  php:\n    with:\n      phpunit-cmd: composer ci:test:php:unit && composer ci:test:php:backend\n'
            '  quality:\n    steps:\n      - run: |\n          composer check:harness\n')

    def copy(self, name):
        target = self.root / name
        target.parent.mkdir(parents=True, exist_ok=True)
        shutil.copyfile(SOURCE / name, target)

    def save_manifest(self):
        (self.root / 'composer.json').write_text(json.dumps(self.manifest))

    def scan(self, expected):
        result = subprocess.run(['python3', 'Build/Scripts/verify-harness.py'], cwd=self.root,
                                capture_output=True, check=False)
        self.assertEqual(expected, result.returncode, result.stderr.decode(errors='replace'))
        return result.stderr.decode()

    def assert_refused(self, name, old, new, reason):
        """Change one text and expect the harness to refuse it for exactly this reason."""
        path = self.root / name
        text = path.read_text()
        self.assertEqual(1, text.count(old), old)
        path.write_text(text.replace(old, new))
        self.assertIn(reason, self.scan(1))

    def test_real_run_and_valid_pointers(self):
        self.scan(0)

    def test_comment_does_not_count_as_ci_execution(self):
        text = self.workflow.read_text()
        self.assertEqual(1, text.count('          composer check:harness'))
        self.workflow.write_text(text.replace('          composer check:harness', '          # composer check:harness'))
        self.scan(1)

    def test_ci_without_the_suite_that_boots_typo3_rejected(self):
        text = self.workflow.read_text()
        self.assertEqual(1, text.count(' && composer ci:test:php:backend'))
        self.workflow.write_text(text.replace(' && composer ci:test:php:backend', ''))
        self.scan(1)

    def test_composer_command_drift_rejected(self):
        self.manifest['scripts']['check:local'] = 'true'
        self.save_manifest()
        self.scan(1)

    def test_disabled_installer_rejected(self):
        self.manifest['config']['allow-plugins']['captainhook/hook-installer'] = False
        self.save_manifest()
        self.scan(1)

    def test_time_limit_for_composer_scripts_rejected(self):
        del self.manifest['config']['process-timeout']
        self.save_manifest()
        self.assertIn('Composer ends a script after 300 seconds', self.scan(1))

    def test_broken_pointer_rejected(self):
        (self.root / 'Configuration/Services.yaml').unlink()
        self.scan(1)

    def test_overlong_agent_index_rejected(self):
        with (self.root / 'AGENTS.md').open('a') as output:
            output.write('\n' * 150)
        self.scan(1)

    def test_missing_routing_owner_rejected(self):
        (self.root / '.github/CODEOWNERS').write_text('# no owner\n')
        self.scan(1)

    def test_wrong_captainhook_bootstrap_rejected(self):
        path = self.root / 'Build/captainhook.json'
        hooks = json.loads(path.read_text())
        hooks['config']['bootstrap'] = 'vendor/autoload.php'
        path.write_text(json.dumps(hooks))
        self.scan(1)

    def test_documented_command_without_required_option_rejected(self):
        self.assert_refused('AGENTS.md', 'build-extension.py --output .Build/nr_http_guard.zip', 'build-extension.py',
                            'Documented command does not start: python3 Build/Scripts/build-extension.py: '
                            'build-extension.py: error: the following arguments are required: --output')

    def test_recipe_of_a_documented_make_target_is_followed(self):
        self.assert_refused('Makefile', ' --output .Build/nr_http_guard.zip', '', 'arguments are required: --output')

    def test_documented_make_target_without_rule_rejected(self):
        self.assert_refused('AGENTS.md', '`make fuzz`', '`make fuzzing`', "No rule to make target 'fuzzing'")

    def test_make_target_with_undeclared_composer_command_rejected(self):
        del self.manifest['scripts']['ci:test:php:rector']
        self.save_manifest()
        path = self.root / 'CONTRIBUTING.md'
        path.write_text(path.read_text().replace('`composer ci:test:php:rector`', 'Rector'))
        self.assertIn('Undeclared Composer command: ci:test:php:rector', self.scan(1))

    def test_composer_command_with_missing_script_rejected(self):
        self.manifest['scripts']['ci:test:php:fuzz'] = ['bash Build/Scripts/removed.sh']
        self.save_manifest()
        self.assertIn('Documented script is missing: Build/Scripts/removed.sh', self.scan(1))

    def test_documented_option_and_suite_must_exist(self):
        command = 'bash Build/Scripts/runTests.sh -s unit -p 8.5 -t 14.3.14'
        self.assert_refused('Build/Fixtures/README.md', command, command + ' -x', 'illegal option -- x')
        self.assert_refused('Build/Fixtures/README.md', command + ' -x', command.replace('unit', 'units'),
                            'Documented suite does not exist')

    def test_documented_direct_call_needs_an_executable_script(self):
        self.assert_refused('Build/Fixtures/README.md', 'bash Build/Fixtures/prepare-wire.sh',
                            'Build/Fixtures/prepare-wire.sh', 'Documented script is not executable')

    def test_document_without_a_recognised_command_rejected(self):
        name = 'Documentation/Localization.de_DE/Development/Index.rst'
        (self.root / name).write_text('Entwicklung\n===========\n')
        self.assertIn(f'No command found in {name}', self.scan(1))


class HookWithoutToolsTest(unittest.TestCase):
    """The hooks that the installed CaptainHook writes from the configuration of this repository."""

    def setUp(self):
        temporary = tempfile.TemporaryDirectory(prefix='http-guard-hooks-')
        self.addCleanup(temporary.cleanup)
        self.root = Path(temporary.name).resolve()
        self.hooks = self.root / '.git/hooks'
        # CaptainHook skips every hook when CI is set.
        self.env = {name: value for name, value in os.environ.items()
                    if name != 'CI' and not name.startswith(('GIT_', 'CAPTAINHOOK_'))}
        self.env.update(GIT_CONFIG_NOSYSTEM='1', GIT_CONFIG_GLOBAL=os.devnull)
        settings = json.loads((SOURCE / 'composer.json').read_text())['extra']['captainhook']
        for name in (settings['config'], 'Build/Scripts/captainhook.sh'):
            target = self.root / name
            target.parent.mkdir(parents=True, exist_ok=True)
            shutil.copy(SOURCE / name, target)
        self.tools = self.root / '.Build/vendor'
        self.tools.parent.mkdir()
        self.tools.symlink_to((SOURCE / '.Build/vendor').resolve(), target_is_directory=True)
        self.call(0, 'git', 'init', '-q')
        # The same call as that of the Composer plugin.
        self.call(0, 'php', '.Build/vendor/bin/captainhook', 'install', '--no-interaction', '-s',
                  *(['--only-enabled'] if settings.get('only-enabled') else []),
                  '-c', str(self.root / settings['config']), '-g', str(self.root / '.git'))

    def call(self, expected, *command):
        result = subprocess.run(command, cwd=self.root, env=self.env, text=True, timeout=30,
                                stdin=subprocess.DEVNULL, capture_output=True, check=False)
        self.assertEqual(expected, result.returncode, result.stdout + result.stderr)
        return result.stdout + result.stderr

    def test_checkout_without_tools_refuses_commits_and_pushes(self):
        self.tools.unlink()
        # Any other hook would let "git switch" and "git worktree add" fail as well.
        self.assertEqual(['commit-msg', 'pre-commit', 'pre-push'],
                         sorted(path.name for path in self.hooks.iterdir() if path.suffix != '.sample'))
        for name in ('commit-msg', 'pre-commit', 'pre-push'):
            self.assertIn('Run "composer install" in ', self.call(1, f'.git/hooks/{name}', 'argument'))
        self.call(1, 'git', '-c', 'user.name=Fixture', '-c', 'user.email=fixture@example.invalid',
                  'commit', '--allow-empty', '-m', 'test: no tools')

    def test_installed_tools_receive_the_commit_message(self):
        message = self.root / 'message.txt'
        message.write_text('no convention\n')
        self.assertIn('Use a Conventional Commit subject.', self.call(1, '.git/hooks/commit-msg', message.name))
        message.write_text('test: with convention\n\nSigned-off-by: Fixture <fixture@example.invalid>\n')
        self.call(0, '.git/hooks/commit-msg', message.name)


if __name__ == '__main__':
    unittest.main()
