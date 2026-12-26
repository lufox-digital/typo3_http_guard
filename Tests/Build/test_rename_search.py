"""The page about the switch from nr_http_guard prints commands that search a project for the old names."""
import re
import subprocess
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
PAGES = ('Documentation/Installation/Renaming.rst', 'Documentation/Localization.de_DE/Installation/Renaming.rst')
# The ways in which a project can name the former extension.
REQUIREMENT = ('    "netresearch/nr-http-guard": "^0.1",',)
CODE = (
    "$GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard']['mode'] = 'enforce';",
    "$GLOBALS['TYPO3_CONF_VARS']['HTTP']['allowed_hosts']['nr_http_guard'] = ['api.example'];",
    "$GLOBALS['TYPO3_CONF_VARS']['LOG']['Netresearch']['HttpGuard']['writerConfiguration'] = $writers;",
    "$GLOBALS['TYPO3_CONF_VARS']['LOG']['Netresearch']['writerConfiguration'] = $writers;",
    '$GLOBALS["TYPO3_CONF_VARS"]["LOG"]["Netresearch"]["writerConfiguration"] = $writers;',
    "    'Netresearch' => ['writerConfiguration' => $writers],",
    'use Netresearch\\HttpGuard\\PolicyException;',
    'use Netresearch\\NrHttpGuard\\Service\\LibraryServiceFactory;',
    "    after: 'nr-http-guard/register'",
    "    'nr/http-guard-boundary',",
    '    grep Netresearch.HttpGuard var/log/typo3.log',
)
OTHER = ('use Netresearch\\Vault\\Client;', '    "netresearch/nr-vault": "^1.0",')


class RenameSearchTest(unittest.TestCase):
    maxDiff = None

    def search(self, page: str, directory: str, files: dict[str, tuple[str, ...]]) -> dict[str, set[str]]:
        """The lines that the printed commands for this directory find in each file of a new project."""
        blocks = re.findall(r'^    \.\. code-block:: bash\n(?:        :.*\n)*\n((?:(?:        .*)?\n)+)', (ROOT / page).read_text(encoding='utf-8'), re.M)
        commands = [block for block in blocks if 'grep' in block and directory in block]
        self.assertEqual(1, len(commands), page)
        found: dict[str, set[str]] = {}
        with tempfile.TemporaryDirectory() as project:
            for file, lines in files.items():
                path = Path(project, file)
                path.parent.mkdir(parents=True, exist_ok=True)
                path.write_text('\n'.join((*lines, *OTHER)) + '\n', encoding='utf-8')
            result = subprocess.run(['bash', '-c', commands[0]], cwd=project, text=True, capture_output=True, check=False)
        self.assertEqual('', result.stderr, page)
        for line in result.stdout.splitlines():
            file, _, text = line.split(':', 2)
            found.setdefault(file, set()).add(text)
        return found

    def test_the_search_finds_every_old_name_in_a_composer_project(self) -> None:
        files = {
            'composer.json': REQUIREMENT,
            'config/system/additional.php': CODE,
            'packages/site/composer.json': REQUIREMENT,
            'packages/site/ext_localconf.php': CODE,
        }
        for page in PAGES:
            self.assertEqual({file: set(lines) for file, lines in files.items()}, self.search(page, 'packages', files), page)

    def test_the_search_leaves_out_the_extension_itself_in_a_classic_installation(self) -> None:
        files = {'typo3conf/system/additional.php': CODE, 'typo3conf/ext/site/composer.json': REQUIREMENT, 'typo3conf/ext/site/ext_localconf.php': CODE}
        own = {'typo3conf/ext/nr_http_guard/ext_localconf.php': CODE, 'typo3conf/ext/lf_http_guard/README.md': REQUIREMENT}
        for page in PAGES:
            self.assertEqual({file: set(lines) for file, lines in files.items()}, self.search(page, 'typo3conf/ext', files | own), page)

    def test_the_page_names_a_button_for_each_command_of_typo3(self) -> None:
        """A site without a command line would otherwise stay at status 500 after the first command that it cannot run."""
        for page in PAGES:
            before, label, rest = (ROOT / page).read_text(encoding='utf-8').partition('.. _rename-lufox-buttons:')
            section, after = rest.partition('\n.. _')[::2]
            commands = [set(re.findall(r'dumpautoload|(?:cache|extension|http-guard):[a-z-]+', text)) for text in (section, before + after)]
            self.assertTrue(label, page)
            self.assertEqual(commands[0], commands[1], page)
            for button in ('Flush cache', 'Analyze Database Structure', 'Dump autoload'):
                self.assertIn(f':guilabel:`{button}`', section, page)


if __name__ == '__main__':
    unittest.main()
