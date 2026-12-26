import http.client
import json
from pathlib import Path
import os
import re
import shutil
import socket
import sqlite3
import subprocess
import time
import zipfile

import argparse

parser = argparse.ArgumentParser(description='Run the actual TYPO3/Core/Guzzle four-cell production matrix.')
parser.add_argument('--runtime', required=True, type=Path)
parser.add_argument('--evidence', required=True, type=Path)
parser.add_argument('--classic', action='store_true', help='Use ZIP-extracted extension and official Core distribution in classic13/classic14 fixtures.')
parser.add_argument('--update', type=Path, metavar='ZIP',
                    help='With --classic: update sites prepared with the --previous archive to this one, without a wire target.')
parser.add_argument('--previous', type=Path, metavar='ZIP', help='Archive of the last release, the start of --update.')
arguments = parser.parse_args()
if arguments.update and not (arguments.classic and arguments.previous):
    parser.error('--update needs --classic and --previous')
package = Path(__file__).resolve().parents[2]
runtime = arguments.runtime.resolve()
evidence = arguments.evidence.resolve()
evidence.mkdir(parents=True, exist_ok=True)
summary = []

def counters():
    result = []
    for ip in ('203.0.114.102', '10.23.5.12'):
        connection = http.client.HTTPConnection(ip, 8080, timeout=3)
        connection.request('GET', '/counters')
        raw = json.loads(connection.getresponse().read())
        connection.close()
        result.append((raw['requests'], raw['targetTcpAccepts']))
    return result

def run(fixture, case, command, expected, label, offline=False):
    environment = dict(os.environ,
        TYPO3_PATH_ROOT=str((runtime / fixture if arguments.classic else runtime / fixture / 'public').resolve()),
        TYPO3_PATH_APP=str((runtime / fixture).resolve()),
        HTTP_GUARD_BOOT_TEST=case,
    )
    before = counters()
    process = subprocess.run(command, env=environment, text=True, capture_output=True, timeout=30)
    (evidence / f'{fixture}-{label}.stdout').write_text(process.stdout)
    (evidence / f'{fixture}-{label}.stderr').write_text(process.stderr)
    try:
        report = json.loads(process.stdout)
    except json.JSONDecodeError:
        raise SystemExit(f'{fixture}/{label}: invalid JSON exit{process.returncode}: {process.stdout[:200]}')
    if process.returncode != expected or (offline and counters() != before):
        raise SystemExit(f'{fixture}/{label}: exit{process.returncode}, expected{expected}; wire={counters()} vs {before}')
    if expected == 0 and report.get('status') == 'FAIL':
        raise SystemExit(f'{fixture}/{label}: {report}')
    after = counters()
    summary.append({'fixture': fixture, 'case': case, 'label': label,
                    'exitCode': process.returncode, 'zeroNewTargetTcpAndHttp': after == before if offline else None,
                    'wireBefore': before, 'wireAfter': after,
                    'checks': len(report.get('checks', []))})
    print(f'{fixture}/{label}: PASS exit{process.returncode}', flush=True)

def update(fixture):
    """Exchange the files of the last release under warm caches, flush, then go back."""
    site = runtime / fixture
    environment = dict(os.environ, TYPO3_PATH_ROOT=str(site), TYPO3_PATH_APP=str(site), HTTP_GUARD_BOOT_TEST='normal')

    def command(step, *words, expected=0):
        process = subprocess.run(['php', str(site / 'typo3/sysext/core/bin/typo3'), *words],
                                 env=environment, text=True, capture_output=True, timeout=120)
        summary.append({'fixture': fixture, 'step': step, 'check': words[0], 'result': process.returncode})
        if process.returncode != expected:
            raise SystemExit(f'{fixture}/{step}: {words[0]} exit{process.returncode}, expected{expected}: {(process.stdout + process.stderr)[-600:]}')

    def page(step, port, path, marker):
        connection = http.client.HTTPConnection('127.0.0.1', port, timeout=60)
        connection.request('GET', path)
        response = connection.getresponse()
        status, body = response.status, response.read().decode(errors='replace')
        connection.close()
        summary.append({'fixture': fixture, 'step': step, 'check': path, 'result': status})
        if status != 200 or marker not in body:
            raise SystemExit(f'{fixture}/{step}: {path} answered {status}, expected 200 with {marker}')

    def probe(step, doctor=0):
        with socket.socket() as free:
            free.bind(('127.0.0.1', 0))
            port = free.getsockname()[1]
        server = subprocess.Popen(['php', '-S', f'127.0.0.1:{port}', '-t', str(site), str(site / 'support/router.php')],
                                  env=environment, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        try:
            for _ in range(100):
                with socket.socket() as client:
                    if client.connect_ex(('127.0.0.1', port)) == 0:
                        break
                time.sleep(0.1)
            page(step, port, '/', 'http-guard-update')
            page(step, port, '/typo3/login', 'typo3-login')
        finally:
            server.terminate()
            server.wait()
        command(step, 'site:list')
        command(step, 'http-guard:doctor', expected=doctor)
        print(f'{fixture}/{step}: PASS', flush=True)

    def exchange(archive):
        shutil.rmtree(site / 'typo3conf/ext/nr_http_guard')
        with zipfile.ZipFile(archive) as extension:
            extension.extractall(site / 'typo3conf/ext/nr_http_guard')

    def containers():
        return {file.name: file.read_bytes() for file in
                (site / 'typo3temp/var/cache/code/di').glob('DependencyInjectionContainer_*.php')}

    # extension:setup itself needs the table be_users, so create the schema through the Core API.
    subprocess.run(['php', '-r', '''
        $loader = require $argv[1] . '/vendor/autoload.php';
        TYPO3\\CMS\\Core\\Core\\SystemEnvironmentBuilder::run(0, TYPO3\\CMS\\Core\\Core\\SystemEnvironmentBuilder::REQUESTTYPE_CLI);
        $container = TYPO3\\CMS\\Core\\Core\\Bootstrap::init($loader);
        class_exists(TYPO3\\CMS\\Core\\Package\\PackageSetup::class)
            ? $container->get(TYPO3\\CMS\\Core\\Package\\PackageSetup::class)->setup([])
            : $container->get(TYPO3\\CMS\\Core\\Package\\PackageActivationService::class)->updateDatabase();
    ''', str(site)], env=environment, check=True, timeout=120)
    with sqlite3.connect(site / 'test.sqlite') as database:
        database.execute("INSERT INTO pages (uid, pid, title, slug, doktype, is_siteroot) VALUES (1, 0, 'Update', '/', 1, 1)")
    # The built-in server would name typo3/index.php as the script for /typo3/login.
    (site / 'support/router.php').write_text(
        "<?php $_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = '/index.php';\n"
        "$_SERVER['SCRIPT_FILENAME'] = dirname(__DIR__) . '/index.php';\nrequire dirname(__DIR__) . '/index.php';\n")
    configuration = site / 'typo3conf/sites/update'
    configuration.mkdir(parents=True)
    (configuration / 'config.yaml').write_text(
        "rootPageId: 1\nbase: /\nlanguages:\n  - {languageId: 0, title: English, base: /, locale: en_US.UTF-8, enabled: true}\n")
    (configuration / 'setup.typoscript').write_text('page = PAGE\npage.10 = TEXT\npage.10.value = http-guard-update\n')
    command('prepare', 'cache:flush')
    probe('last-release')
    before = containers()
    exchange(arguments.update)
    # The service container of a release up to 0.2.0 judges its HTTP client only as that release did, and the doctor says so.
    with zipfile.ZipFile(arguments.previous) as release:
        version = re.search(r"'version' => '(\d+)\.(\d+)\.(\d+)'", release.read('ext_emconf.php').decode())
    probe('files-exchanged-without-flush', doctor=3 if tuple(map(int, version.groups())) <= (0, 2, 0) else 0)
    # Without this, a rebuilt container would let the step above pass and prove nothing.
    if not before or containers() != before:
        raise SystemExit(f'{fixture}: the service container of the last release was not the one in use')
    command('flush', 'cache:flush')
    probe('flushed')
    exchange(arguments.previous)
    command('way-back', 'cache:flush')
    probe('way-back-flushed')


if arguments.update:
    # A summary of an earlier run must not answer for a run that fails.
    (evidence / 'update-summary.json').unlink(missing_ok=True)
    for fixture in ('classic13', 'classic14'):
        update(fixture)
    (evidence / 'update-summary.json').write_text(json.dumps({'status': 'PASS', 'runs': summary}, indent=2) + '\n')
    raise SystemExit(0)

fixtures = ('classic13', 'classic14') if arguments.classic else ('core13g7', 'core13g8', 'core14g7', 'core14g8')
for fixture in fixtures:
    classic_argument = ['classic'] if arguments.classic else []
    run(fixture, 'normal', ['php', str(package / 'Tests/Functional/production-bootstrap.php'), str(runtime / fixture)] + classic_argument, 0, 'wire-final')
    for mode in ('observe', 'disabled'):
        run(fixture, mode, ['php', str(package / 'Tests/Functional/mode-bootstrap.php'), str(runtime / fixture), mode] + classic_argument, 0, mode + '-wire-final')
    run(fixture, 'factory-conflict', ['php', str(package / 'Tests/Functional/production-bootstrap.php'), str(runtime / fixture)] + classic_argument, 1, 'ordinary-boot-factory-conflict-final', offline=True)
    cli = ['php', str(runtime / fixture / ('typo3/sysext/core/bin/typo3' if arguments.classic else 'vendor/bin/typo3'))]
    for case in ('normal', 'invalid-mode', 'invalid-schema', 'object', 'factory-conflict', 'observe', 'disabled'):
        for command in ('doctor', 'config-check', 'legacy-report', 'policy-check'):
            cli_arguments = ['http-guard:' + command]
            if command == 'policy-check':
                cli_arguments += ['http://guard.test:8080/a', '--no-dns']
            expected = 3 if case in ('invalid-mode', 'invalid-schema', 'object', 'factory-conflict') else (2 if command == 'doctor' and case in ('observe', 'disabled') else 0)
            run(fixture, case, cli + cli_arguments, expected, case + '-' + command + '-final', offline=True)
    run(fixture, 'normal', cli + ['http-guard:policy-check', 'http://127.0.0.1/a', '--no-dns'], 2, 'policy-private-deny-final', offline=True)
    run(fixture, 'normal', cli + ['http-guard:policy-check', 'http://not-configured.test/a', '--no-dns'], 4, 'policy-unverified-final', offline=True)
    run(fixture, 'normal', cli + ['http-guard:policy-check', 'http://erp.test:8080/a', '--endpoint=erp-orders', '--no-dns'], 0, 'policy-explicit-endpoint-final', offline=True)
    run(fixture, 'normal', cli + ['http-guard:policy-check', 'http://user:fake-url-secret@guard.test:8080/a', '--no-dns'], 2, 'policy-userinfo-redacted-final', offline=True)
    run(fixture, 'normal', cli + ['http-guard:policy-check', 'http://guard.test:8080/a#', '--no-dns'], 2, 'policy-empty-fragment-final', offline=True)
    run(fixture, 'normal', cli + ['http-guard:policy-check', 'http://guard.test:8080/a\\b', '--no-dns'], 2, 'policy-raw-backslash-final', offline=True)
    run(fixture, 'normal', [cli[0], '-d', 'disable_functions=curl_multi_exec'] + cli[1:] + ['http-guard:doctor'], 3, 'doctor-missing-curl-multi-final', offline=True)
    run(fixture, 'normal', ['env', 'No_PrOxY=synthetic-fixture-proxy-exclusion'] + cli + ['http-guard:doctor'], 3, 'doctor-mixed-no-proxy-final', offline=True)
    for diagnostic in ('doctor', 'config-check'):
        run(fixture, 'review-overdue', cli + ['http-guard:' + diagnostic], 0, 'review-overdue-' + diagnostic + '-final', offline=True)
        report = json.loads((evidence / f'{fixture}-review-overdue-{diagnostic}-final.stdout').read_text())
        if report['warnings']['overdueEndpointReviews'] != ['erp-orders']:
            raise SystemExit(f'{fixture}: required review warning missing')


(evidence / 'production-matrix-summary.json').write_text(json.dumps({'status': 'PASS', 'runs': summary}, indent=2) + '\n')
