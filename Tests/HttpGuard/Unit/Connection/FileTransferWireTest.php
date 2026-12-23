<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Tests\Unit\Connection;

use Closure;
use DateTimeImmutable;
use Netresearch\HttpGuard\FileTransferClientInterface;
use Netresearch\HttpGuard\OutboundConnectionException;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\HttpGuard\Tests\Unit\Connection\Fixtures\ConnectionHarness;
use Netresearch\HttpGuard\Tests\Unit\Connection\Fixtures\FakeFtpProcess;
use Netresearch\HttpGuard\Tests\Unit\Connection\Fixtures\HostKeys;
use Netresearch\HttpGuard\TransferCredentials;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * Wire-level behaviour of the FTP client against a loopback fixture server. Everything stays on
 * 127.0.0.0/8; the fixture name resolves from the static host table only.
 */
final class FileTransferWireTest extends TestCase
{
    /** Commands that carry a value of the caller, in the order the server must see them. */
    private const ESSENTIAL = ['USER', 'PASS', 'CWD', 'RETR', 'STOR', 'NLST', 'LIST', 'DELE'];

    /** Every command the client may send at all. Active mode (PORT, EPRT) is not among them. */
    private const PERMITTED = ['AUTH', 'USER', 'PASS', 'PBSZ', 'PROT', 'PWD', 'SYST', 'FEAT', 'CWD', 'EPSV', 'PASV', 'TYPE', 'SIZE', 'MDTM', 'REST', 'RETR', 'STOR', 'NLST', 'LIST', 'DELE', 'QUIT'];

    private const FILES = [
        '/export/report.csv'          => "id;amount\r\n1;10\r\n",
        '/export/old.csv'             => 'obsolete',
        '/export/2026/q1 summary.csv' => 'q1',
        '/readme.txt'                 => 'root file',
    ];

    private ?ConnectionHarness $harness = null;
    private ?FakeFtpProcess $server     = null;

    /** @var list<string> */
    private array $certificates = [];

    protected function tearDown(): void
    {
        $this->harness?->restore();
        $this->harness = null;
        $this->server?->stop();
        $this->server = null;
        foreach ($this->certificates as $directory) {
            ConnectionHarness::removeCertificate($directory);
        }
        $this->certificates = [];
    }

    /** @param array<string,mixed> $options */
    private function server(array $options = []): FakeFtpProcess
    {
        return $this->server = new FakeFtpProcess($options + ['files' => self::FILES]);
    }

    /**
     * @param array<string,mixed>             $profile
     * @param array<string,mixed>             $extra
     * @param array<string,list<string>>|null $hosts   Replaces the static host table
     */
    private function client(
        FakeFtpProcess $server,
        string $scheme = 'ftp',
        array $profile = [],
        array $extra = [],
        string $password = 'fixture pass 9',
        ?array $hosts = null,
    ): FileTransferClientInterface {
        $this->harness?->restore();
        $this->harness = new ConnectionHarness(array_replace_recursive(
            [
                'resolver'    => ['staticHosts' => $hosts ?? ['files.fixture.test' => ['127.0.0.1']]],
                'connections' => ['fixture' => ConnectionHarness::profile($scheme . '://files.fixture.test:' . $server->port, $profile)],
            ],
            $extra,
        ));

        return $this->harness->factory->fileTransfer('fixture', new TransferCredentials('transfer', $password), 3000, 15000);
    }

    private function harness(): ConnectionHarness
    {
        self::assertInstanceOf(ConnectionHarness::class, $this->harness);

        return $this->harness;
    }

    /** @return array{0:string,1:string|int|null} Kind and detail of the failure, or ['none', null] */
    private static function outcome(Closure $operation): array
    {
        try {
            $operation();
        } catch (PolicyException $error) {
            return ['policy', $error->reasonCode()];
        } catch (OutboundConnectionException $error) {
            return [$error->category(), $error->nativeCode()];
        }

        return ['none', null];
    }

    /** @return list<string> */
    private static function essential(FakeFtpProcess $server): array
    {
        $verbs = [];
        foreach ($server->commands() as $line) {
            $verb = strtoupper(explode(' ', $line, 2)[0]);
            self::assertContains($verb, self::PERMITTED, 'Unexpected command: ' . $line);
            if (in_array($verb, self::ESSENTIAL, true)) {
                $verbs[] = $line;
            }
        }

        return $verbs;
    }

    public function testADownloadIsPinnedReportedAndSendsOnlyTheExpectedCommands(): void
    {
        $server = $this->server();
        $client = $this->client($server);
        self::assertSame("id;amount\r\n1;10\r\n", $client->download('/export/report.csv', 1024));
        self::assertSame(['USER transfer', 'PASS fixture pass 9', 'CWD /', 'CWD export', 'RETR report.csv'], self::essential($server));
        self::assertSame(['connection', 'data-connection', 'closed'], array_values(array_diff($server->names(), ['command'])));
        $harness = $this->harness();
        self::assertSame([['allow', null]], $harness->outcomes());
        self::assertSame(
            ['enforce', 'fixture', 'ftp', $server->port, 'static', 'loopback', 'files.fixture.test'],
            array_map(static fn (string $key): mixed => $harness->rows[0][$key], ['mode', 'profileId', 'scheme', 'port', 'resolverSource', 'addressClass', 'host']),
        );
    }

    public function testEveryOperationOpensItsOwnConnectionAndItsOwnPlan(): void
    {
        $server = $this->server();
        $client = $this->client($server);
        self::assertSame('root file', $client->download('/readme.txt', 1024));
        self::assertSame('q1', $client->download('/export/2026/q1 summary.csv', 1024));
        self::assertSame(2, $server->connectionsSoFar());
        self::assertSame(
            ['USER transfer', 'PASS fixture pass 9', 'CWD /', 'RETR readme.txt', 'USER transfer', 'PASS fixture pass 9', 'CWD /', 'CWD export', 'CWD 2026', 'RETR q1 summary.csv'],
            self::essential($server),
        );
        self::assertSame([['allow', null], ['allow', null]], $this->harness()->outcomes());
    }

    public function testAPassiveReplyThatPointsAtAnotherAddressIsNotFollowed(): void
    {
        $server = $this->server(['epsv' => false, 'pasvAddress' => '127.0.0.2']);
        $client = $this->client($server);
        self::assertSame("id;amount\r\n1;10\r\n", $client->download('/export/report.csv', 1024));
        $events = $server->events();
        $decoys = array_values(array_filter($events, static fn (array $event): bool => $event['event'] === 'decoy-listener'));
        if ($decoys === [] || $decoys[0]['bound'] !== true) {
            self::markTestSkipped('127.0.0.2 cannot be bound on this host; the decoy listener is not available.');
        }
        $names = array_column($events, 'event');
        self::assertNotContains('decoy-connection', $names);
        self::assertContains('data-connection', $names);
        // The server refused EPSV, so the transfer really went through the PASV reply.
        $commands = $server->commands();
        self::assertContains('PASV', $commands);
        self::assertNotContains('PORT', array_map(static fn (string $line): string => explode(' ', $line)[0], $commands));
    }

    public function testTheDecoyReceivesAClientThatTrustsThePassiveReply(): void
    {
        // Control experiment for the test above: the same server, a bare libcurl handle that is
        // told to use the announced address. It proves that the decoy can observe such a client.
        $server      = $this->server(['epsv' => false, 'pasvAddress' => '127.0.0.2']);
        $environment = new ConnectionHarness([]);
        $handle      = curl_init();
        self::assertNotFalse($handle);
        curl_setopt_array($handle, [
            CURLOPT_URL               => 'ftp://127.0.0.1:' . $server->port . '//export/report.csv',
            CURLOPT_USERNAME          => 'transfer',
            CURLOPT_PASSWORD          => 'fixture pass 9',
            CURLOPT_PROXY             => '',
            CURLOPT_NOPROXY           => '*',
            CURLOPT_FTP_SKIP_PASV_IP  => false,
            CURLOPT_RETURNTRANSFER    => true,
            CURLOPT_CONNECTTIMEOUT_MS => 3000,
            CURLOPT_TIMEOUT_MS        => 8000,
        ]);
        $body = curl_exec($handle);
        unset($handle);
        $environment->restore();
        $events = $server->events();
        $decoys = array_values(array_filter($events, static fn (array $event): bool => $event['event'] === 'decoy-listener'));
        if ($decoys === [] || $decoys[0]['bound'] !== true) {
            self::markTestSkipped('127.0.0.2 cannot be bound on this host; the decoy listener is not available.');
        }
        self::assertContains('decoy-connection', array_column($events, 'event'));
        self::assertNotContains('data-connection', array_column($events, 'event'));
        self::assertNotSame("id;amount\r\n1;10\r\n", $body);
    }

    public function testAnUploadStoresExactlyTheGivenBytes(): void
    {
        $server   = $this->server();
        $client   = $this->client($server);
        $contents = random_bytes(70000) . "\r\nDELE /export/report.csv\r\n";
        $client->upload('/export/new upload.bin', $contents);
        $stored = array_values(array_filter($server->events(), static fn (array $event): bool => $event['event'] === 'stored'));
        self::assertCount(1, $stored);
        self::assertSame('/export/new upload.bin', $stored[0]['path']);
        self::assertSame($contents, base64_decode((string) $stored[0]['contents'], true));
        self::assertSame(['USER transfer', 'PASS fixture pass 9', 'CWD /', 'CWD export', 'STOR new upload.bin'], self::essential($server));
        self::assertNotContains('deleted', $server->names());
    }

    public function testAnUploadFromAStreamSendsTheAnnouncedLengthOnly(): void
    {
        $server = $this->server();
        $client = $this->client($server);
        $source = fopen('php://temp', 'w+b');
        self::assertIsResource($source);
        fwrite($source, 'header;' . str_repeat('x', 5000) . ';trailer-that-is-not-sent');
        rewind($source);
        $client->uploadFrom('/export/stream.bin', $source, 5007);
        $stored = array_values(array_filter($server->events(), static fn (array $event): bool => $event['event'] === 'stored'));
        self::assertSame('header;' . str_repeat('x', 5000), base64_decode((string) $stored[0]['contents'], true));
        self::assertSame(';trailer-that-is-not-sent', stream_get_contents($source));

        // A source that ends early is a failed transfer, never a silent short upload.
        $short = fopen('php://temp', 'w+b');
        self::assertIsResource($short);
        fwrite($short, 'only-ten-b');
        rewind($short);
        self::assertSame('transfer_failed', self::outcome(static fn () => $client->uploadFrom('/export/short.bin', $short, 4096))[0]);
        self::assertSame(['policy', 'option_forbidden'], self::outcome(static fn () => $client->uploadFrom('/export/short.bin', 'not a stream', 1)));
        self::assertSame(['policy', 'option_forbidden'], self::outcome(static fn () => $client->uploadFrom('/export/short.bin', $short, -1)));
    }

    public function testAnEmptyUploadAndAnEmptyDownloadAreOrdinaryTransfers(): void
    {
        $server = $this->server(['files' => self::FILES + ['/export/empty.csv' => '']]);
        $client = $this->client($server);
        $client->upload('/export/zero.bin', '');
        self::assertSame('', $client->download('/export/empty.csv', 0));
        $stored = array_values(array_filter($server->events(), static fn (array $event): bool => $event['event'] === 'stored'));
        self::assertSame(['/export/zero.bin', ''], [$stored[0]['path'], $stored[0]['contents']]);
    }

    public function testAListingReturnsTheNamesOfOneDirectory(): void
    {
        $server = $this->server();
        $client = $this->client($server);
        self::assertSame(['2026', 'old.csv', 'report.csv'], $client->listDirectory('/export'));
        self::assertSame(['export', 'readme.txt'], $client->listDirectory('/'));
        self::assertSame(['q1 summary.csv'], $client->listDirectory('/export/2026/'));
        self::assertSame(
            ['USER transfer', 'PASS fixture pass 9', 'CWD /', 'CWD export', 'NLST', 'USER transfer', 'PASS fixture pass 9', 'CWD /', 'NLST', 'USER transfer', 'PASS fixture pass 9', 'CWD /', 'CWD export', 'CWD 2026', 'NLST'],
            self::essential($server),
        );
        self::assertSame(['size_limit_exceeded', 23], self::outcome(static fn () => $client->listDirectory('/export', 8)));
        self::assertSame(['remote_denied', 9], self::outcome(static fn () => $client->listDirectory('/missing')));
    }

    public function testADeletionSendsOneCommandAndOpensNoDataConnection(): void
    {
        $server = $this->server();
        $client = $this->client($server);
        $client->delete('/export/old.csv');
        self::assertSame(['USER transfer', 'PASS fixture pass 9', 'DELE /export/old.csv'], self::essential($server));
        self::assertSame([], array_values(array_intersect(['EPSV', 'PASV', 'CWD /'], $server->commands())));
        $deleted = array_values(array_filter($server->events(), static fn (array $event): bool => $event['event'] === 'deleted'));
        self::assertSame([['event' => 'deleted', 'path' => '/export/old.csv']], $deleted);
        self::assertNotContains('data-connection', $server->names());
        // The server refuses the second deletion of the same file.
        self::assertSame(['remote_denied', 21], self::outcome(static fn () => $client->delete('/export/old.csv')));
    }

    public function testTheSizeLimitHoldsWithAndWithoutASizeAnnouncement(): void
    {
        $announcing = $this->server();
        $client     = $this->client($announcing);
        self::assertSame("id;amount\r\n1;10\r\n", $client->download('/export/report.csv', 17));
        self::assertSame(['size_limit_exceeded', 63], self::outcome(static fn () => $client->download('/export/report.csv', 16)));
        // libcurl learned the size from the server and never asked for the file.
        self::assertSame(1, count(array_filter(self::essential($announcing), static fn (string $line): bool => str_starts_with($line, 'RETR'))));
        $announcing->stop();

        $silent = $this->server(['size' => false]);
        $client = $this->client($silent);
        self::assertSame("id;amount\r\n1;10\r\n", $client->download('/export/report.csv', 17));
        // Without an announcement the limit is met while receiving: by libcurl itself where it
        // counts received bytes (error 63), otherwise by the receiving callback (error 23).
        [$category, $native] = self::outcome(static fn () => $client->download('/export/report.csv', 16));
        self::assertSame('size_limit_exceeded', $category);
        self::assertContains($native, [23, 63]);
        self::assertSame(['size_limit_exceeded', 23], self::outcome(static fn () => $client->download('/export/report.csv', 0)));
        self::assertSame(['policy', 'option_forbidden'], self::outcome(static fn () => $client->download('/export/report.csv', -1)));
    }

    public function testADownloadIntoAStreamWritesNothingBeyondTheLimit(): void
    {
        $server = $this->server(['size' => false, 'files' => ['/export/large.bin' => str_repeat('0123456789', 6000)]]);
        $client = $this->client($server);
        $sink   = fopen('php://temp', 'w+b');
        self::assertIsResource($sink);
        self::assertSame(60000, $client->downloadTo('/export/large.bin', $sink, 60000));
        rewind($sink);
        self::assertSame(str_repeat('0123456789', 6000), stream_get_contents($sink));

        $limited = fopen('php://temp', 'w+b');
        self::assertIsResource($limited);
        self::assertSame('size_limit_exceeded', self::outcome(static fn () => $client->downloadTo('/export/large.bin', $limited, 59999))[0]);
        self::assertLessThanOrEqual(59999, fstat($limited)['size'] ?? -1);
        self::assertSame(['policy', 'option_forbidden'], self::outcome(static fn () => $client->downloadTo('/export/large.bin', 'not a stream', 10)));

        $closed = fopen('php://temp', 'w+b');
        self::assertIsResource($closed);
        fclose($closed);
        self::assertSame(['policy', 'option_forbidden'], self::outcome(static fn () => $client->downloadTo('/export/large.bin', $closed, 10)));

        $readOnly = fopen('php://memory', 'rb');
        self::assertIsResource($readOnly);
        self::assertSame('transfer_failed', self::outcome(static fn () => $client->downloadTo('/export/large.bin', $readOnly, 60000))[0]);
    }

    public function testRemoteFailuresAreCategoriesWithoutServerText(): void
    {
        $server = $this->server();
        $client = $this->client($server);
        self::assertSame(['remote_not_found', 78], self::outcome(static fn () => $client->download('/export/missing.csv', 10)));
        self::assertSame(['remote_denied', 9], self::outcome(static fn () => $client->download('/missing/report.csv', 10)));

        $wrong = $this->client($server, 'ftp', [], [], 'fixture-wrong-secret');
        try {
            $wrong->download('/export/report.csv', 10);
            self::fail('The login was accepted');
        } catch (OutboundConnectionException $error) {
            self::assertSame(['authentication_failed', 67], [$error->category(), $error->nativeCode()]);
            self::assertSame('Outbound connection failed: authentication_failed', $error->getMessage());
            $rendered = (string) $error . print_r($error->getTrace(), true) . json_encode($this->harness()->rows, JSON_THROW_ON_ERROR);
            self::assertStringNotContainsString('fixture-wrong-secret', $rendered);
            self::assertStringNotContainsString('login incorrect', $rendered);
        }
        // The transfer was permitted: the decision is "allow", the failure is not a policy decision.
        self::assertSame([['allow', null]], $this->harness()->outcomes());
    }

    public function testAnUnreachableServerIsAConnectFailure(): void
    {
        $server = $this->server();
        $client = $this->client($server);
        $server->stop();
        $this->server = null;
        self::assertSame(['connect_failed', 7], self::outcome(static fn () => $client->download('/export/report.csv', 10)));
        self::assertSame([['allow', null]], $this->harness()->outcomes());
    }

    #[DataProvider('injections')]
    public function testAPathThatCarriesASecondCommandNeverReachesTheServer(string $path): void
    {
        $server = $this->server();
        $client = $this->client($server);
        foreach ([
            static fn () => $client->download($path, 10),
            static fn () => $client->upload($path, 'x'),
            static fn () => $client->listDirectory($path),
            static fn () => $client->delete($path),
        ] as $operation) {
            self::assertSame(['policy', 'invalid_target'], self::outcome($operation));
        }
        self::assertSame(0, $server->connectionsSoFar());
        self::assertSame(array_fill(0, 4, ['deny', 'invalid_target']), $this->harness()->outcomes());
        self::assertStringNotContainsString('DELE', json_encode($this->harness()->rows, JSON_THROW_ON_ERROR));
    }

    public static function injections(): iterable
    {
        yield 'CR LF' => ["/export/report.csv\r\nDELE /export/report.csv"];
        yield 'LF' => ["/export/report.csv\nDELE /export/report.csv"];
        yield 'CR' => ["/export/report.csv\rDELE /export/report.csv"];
        yield 'NUL' => ["/export/report.csv\x00"];
        yield 'parent segment' => ['/export/../export/report.csv'];
        yield 'relative' => ['export/report.csv'];
        yield 'home directory' => ['/~root/report.csv'];
    }

    /**
     * @param array<string,mixed>             $profile
     * @param array<string,mixed>             $extra
     * @param array<string,list<string>>|null $hosts
     */
    #[DataProvider('denials')]
    public function testARefusedDestinationReceivesNoConnection(array $profile, array $extra, ?array $hosts, string $reason, string $addressClass): void
    {
        $server = $this->server();
        $client = $this->client($server, 'ftp', $profile, $extra, 'fixture pass 9', $hosts);
        foreach ([
            static fn () => $client->download('/export/report.csv', 10),
            static fn () => $client->upload('/export/new.csv', 'x'),
            static fn () => $client->listDirectory('/export'),
            static fn () => $client->delete('/export/old.csv'),
        ] as $operation) {
            self::assertSame(['policy', $reason], self::outcome($operation));
        }
        self::assertSame(0, $server->connectionsSoFar());
        self::assertSame(array_fill(0, 4, ['deny', $reason]), $this->harness()->outcomes());
        self::assertSame($addressClass, $this->harness()->rows[0]['addressClass']);
    }

    public static function denials(): iterable
    {
        yield 'loopback without the switch' => [['allowedCidrs' => ['10.23.5.0/24'], 'allowLoopback' => false], [], null, 'address_forbidden', 'loopback'];
        yield 'address outside the bound network' => [['allowedCidrs' => ['127.0.0.2/32']], [], null, 'endpoint_mismatch', 'loopback'];
        yield 'operator deny' => [[], ['deniedCidrs' => ['127.0.0.1/32']], null, 'address_forbidden', 'loopback'];
        yield 'one of two addresses outside' => [[], [], ['files.fixture.test' => ['127.0.0.1', '10.23.5.12']], 'endpoint_mismatch', 'private_ipv4'];
        yield 'name the resolver does not know' => [[], [], ['other.fixture.test' => ['127.0.0.1']], 'resolution_unverified', 'unknown'];
    }

    public function testAnExpiredProfileAndAProcessProxyStopTheTransferBeforeTheNetwork(): void
    {
        $server = $this->server();
        $client = $this->client($server, 'ftp', ['expiresAt' => '2026-10-09T12:00:10Z']);
        self::assertSame("id;amount\r\n1;10\r\n", $client->download('/export/report.csv', 1024));
        self::assertSame(1, $server->connectionsSoFar());

        putenv('ftp_proxy=http://127.0.0.1:1');
        self::assertSame(['policy', 'proxy_unsupported'], self::outcome(static fn () => $client->download('/export/report.csv', 1024)));
        putenv('ftp_proxy');
        putenv('ALL_PROXY=socks5://127.0.0.1:1');
        self::assertSame(['policy', 'proxy_unsupported'], self::outcome(static fn () => $client->delete('/export/old.csv')));
        putenv('ALL_PROXY');

        $this->harness()->now = new DateTimeImmutable('2026-10-09T12:00:10Z');
        self::assertSame(['policy', 'grant_invalid'], self::outcome(static fn () => $client->download('/export/report.csv', 1024)));
        self::assertSame(['policy', 'grant_invalid'], self::outcome(static fn () => $client->delete('/export/old.csv')));
        // Two connections so far: the permitted download and the probe of the first count.
        self::assertSame(2, $server->connectionsSoFar());
        self::assertSame(
            [['allow', null], ['deny', 'proxy_unsupported'], ['deny', 'proxy_unsupported'], ['deny', 'grant_invalid'], ['deny', 'grant_invalid']],
            $this->harness()->outcomes(),
        );
    }

    public function testObservingModeReportsAndTransfersWithoutThePin(): void
    {
        $server = $this->server();
        // The literal target is outside its own network: enforcing mode would refuse it.
        $extra   = ['mode' => 'observe', 'connections' => ['fixture' => ['target' => 'ftp://127.0.0.1:' . $server->port, 'allowedCidrs' => ['127.0.0.2/32']]]];
        $client  = $this->client($server, 'ftp', [], $extra);
        $harness = $this->harness();
        self::assertSame("id;amount\r\n1;10\r\n", $client->download('/export/report.csv', 1024));
        self::assertSame([['would_deny', 'endpoint_mismatch']], $harness->outcomes());
        self::assertSame(['observe', 'fixture', 'ftp', 'literal'], [$harness->rows[0]['mode'], $harness->rows[0]['profileId'], $harness->rows[0]['scheme'], $harness->rows[0]['resolverSource']]);

        // A process proxy is reported and still not used: the dead proxy below would fail the transfer.
        $harness->rows = [];
        putenv('ftp_proxy=http://127.0.0.1:1');
        putenv('all_proxy=http://127.0.0.1:1');
        self::assertSame(['export', 'readme.txt'], $client->listDirectory('/'));
        putenv('ftp_proxy');
        putenv('all_proxy');
        self::assertSame([['would_deny', 'endpoint_mismatch'], ['unverifiable', 'proxy_unsupported']], $harness->outcomes());

        // The protections of the client itself hold in every mode.
        $harness->rows = [];
        self::assertSame(['policy', 'invalid_target'], self::outcome(static fn () => $client->download("/export/report.csv\r\nDELE /export/report.csv", 10)));
        self::assertSame(['size_limit_exceeded', 63], self::outcome(static fn () => $client->download('/export/report.csv', 3)));
        self::assertSame([['deny', 'invalid_target'], ['would_deny', 'endpoint_mismatch']], $harness->outcomes());
        self::assertNotContains('deleted', $server->names());
    }

    public function testEnforcingModeDialsThePinnedAddressAndObservingModeTheOperatingSystemsAnswer(): void
    {
        // The static host table sends "localhost" to 127.0.0.2, where nothing listens. The
        // operating system sends it to the loopback address the fixture server listens on.
        $server        = $this->server();
        $configuration = static fn (string $mode): array => [
            'mode'        => $mode,
            'connections' => ['fixture' => ['target' => 'ftp://localhost:' . $server->port, 'allowedCidrs' => ['127.0.0.2/32']]],
        ];
        $enforcing = $this->client($server, 'ftp', [], $configuration('enforce'), 'fixture pass 9', ['localhost' => ['127.0.0.2']]);
        self::assertSame('connect_failed', self::outcome(static fn () => $enforcing->download('/export/report.csv', 1024))[0]);
        self::assertSame(0, $server->connectionsSoFar());
        self::assertSame([['allow', null]], $this->harness()->outcomes());

        $observing = $this->client($server, 'ftp', [], $configuration('observe'), 'fixture pass 9', ['localhost' => ['127.0.0.2']]);
        self::assertSame("id;amount\r\n1;10\r\n", $observing->download('/export/report.csv', 1024));
        self::assertSame([['allow', null]], $this->harness()->outcomes());
    }

    public function testDisabledModeEvaluatesAndReportsNothing(): void
    {
        $server = $this->server();
        $extra  = [
            'mode'        => 'disabled',
            'connections' => ['fixture' => ['target' => 'ftp://127.0.0.1:' . $server->port, 'allowedCidrs' => ['127.0.0.2/32'], 'expiresAt' => '2026-10-09T12:00:10Z']],
        ];
        $client       = $this->client($server, 'ftp', [], $extra);
        $harness      = $this->harness();
        $harness->now = new DateTimeImmutable('2026-10-10T00:00:00Z');
        putenv('ftp_proxy=http://127.0.0.1:1');
        self::assertSame("id;amount\r\n1;10\r\n", $client->download('/export/report.csv', 1024));
        putenv('ftp_proxy');
        self::assertSame(['policy', 'invalid_target'], self::outcome(static fn () => $client->delete("/export/old.csv\r\nDELE /export/report.csv")));
        self::assertSame(['size_limit_exceeded', 63], self::outcome(static fn () => $client->download('/export/report.csv', 3)));
        self::assertSame([], $harness->rows);
        self::assertNotContains('deleted', $server->names());
    }

    #[DataProvider('modes')]
    public function testOnlyAFileTransferProfileYieldsAFileTransferClientInEveryMode(string $mode): void
    {
        $server = $this->server();
        $this->client($server, 'ftp', [], [
            'mode'        => $mode,
            'endpoints'   => ['erp-api' => ['origin' => 'https://api.fixture.test', 'allowedCidrs' => ['10.23.5.0/24'], 'methods' => ['GET'], 'purpose' => 'ERP API', 'owner' => 'Integration team']],
            'connections' => [
                'shell'  => ['target' => 'ssh://127.0.0.1:' . $server->port, 'allowedCidrs' => ['127.0.0.1/32'], 'allowLoopback' => true, 'hostPublicKeys' => [HostKeys::ed25519()], 'purpose' => 'Shell', 'owner' => 'Test maintainers'],
                'stream' => ['target' => 'tcp://127.0.0.1:' . $server->port, 'allowedCidrs' => ['127.0.0.1/32'], 'allowLoopback' => true, 'purpose' => 'Stream', 'owner' => 'Test maintainers'],
            ],
        ]);
        $harness       = $this->harness();
        $harness->rows = [];
        $credentials   = new TransferCredentials('transfer', 'fixture pass 9');
        foreach (['unknown', 'erp-api', 'FIXTURE', ''] as $identifier) {
            self::assertSame(['policy', 'grant_invalid'], self::outcome(static fn () => $harness->factory->fileTransfer($identifier, $credentials)), $identifier);
        }
        foreach (['shell', 'stream'] as $identifier) {
            self::assertSame(['policy', 'endpoint_mismatch'], self::outcome(static fn () => $harness->factory->fileTransfer($identifier, $credentials)), $identifier);
        }
        foreach ([[0, 1000], [600001, 1000], [1000, 0], [1000, 86400001]] as [$connect, $total]) {
            self::assertSame(['policy', 'option_forbidden'], self::outcome(static fn () => $harness->factory->fileTransfer('fixture', $credentials, $connect, $total)));
        }
        self::assertSame(0, $server->connectionsSoFar());
        self::assertSame(
            $mode === 'disabled' ? [] : array_merge(array_fill(0, 2, ['deny', 'endpoint_mismatch']), array_fill(0, 4, ['deny', 'option_forbidden'])),
            $harness->outcomes(),
        );
    }

    public static function modes(): iterable
    {
        yield 'enforce' => ['enforce'];
        yield 'observe' => ['observe'];
        yield 'disabled' => ['disabled'];
    }

    #[DataProvider('tlsVariants')]
    public function testATlsProfileEncryptsCredentialsAndDataAndVerifiesTheConfiguredName(string $scheme, string $serverMode): void
    {
        $certificate          = ConnectionHarness::certificate('files.fixture.test');
        $this->certificates[] = $certificate['directory'];
        $server               = $this->server(['tls' => $serverMode, 'certificate' => $certificate['server']]);
        $client               = $this->client($server, $scheme, ['caFile' => $certificate['authority']]);
        $contents             = random_bytes(70000);
        $client->upload('/export/secure.bin', $contents);
        self::assertSame("id;amount\r\n1;10\r\n", $client->download('/export/report.csv', 1024));
        self::assertSame(['2026', 'old.csv', 'report.csv', 'secure.bin'], $client->listDirectory('/export'));
        $client->delete('/export/old.csv');

        $events = $server->events();
        foreach ($events as $event) {
            if ($event['event'] === 'command' && strtoupper(explode(' ', (string) $event['line'])[0]) !== 'AUTH') {
                self::assertTrue($event['encrypted'], 'Cleartext command: ' . explode(' ', (string) $event['line'])[0]);
            }
            if ($event['event'] === 'data-connection') {
                self::assertTrue($event['protected']);
            }
        }
        $stored = array_values(array_filter($events, static fn (array $event): bool => $event['event'] === 'stored'));
        self::assertSame($contents, base64_decode((string) $stored[0]['contents'], true));
        self::assertSame(3, count(array_keys(array_column($events, 'event'), 'data-connection', true)));
        self::assertContains('PROT P', $server->commands());
        self::assertNotContains('tls-handshake-failed', array_column($events, 'event'));
        self::assertSame($serverMode === 'explicit', in_array('AUTH TLS', $server->commands(), true));
        self::assertSame(array_fill(0, 4, ['allow', null]), $this->harness()->outcomes());
        self::assertSame($scheme, $this->harness()->rows[0]['scheme']);
    }

    public static function tlsVariants(): iterable
    {
        yield 'explicit TLS' => ['ftpes', 'explicit'];
        yield 'implicit TLS' => ['ftps', 'implicit'];
    }

    /** @param array<string,mixed> $serverOptions */
    #[DataProvider('untrustedTls')]
    public function testNoCredentialIsSentWithoutAVerifiedTlsSession(string $scheme, array $serverOptions, string $certificateName, bool $trustAuthority): void
    {
        $certificate          = ConnectionHarness::certificate($certificateName);
        $this->certificates[] = $certificate['directory'];
        $server               = $this->server($serverOptions + ['certificate' => $certificate['server']]);
        $client               = $this->client($server, $scheme, $trustAuthority ? ['caFile' => $certificate['authority']] : []);
        foreach ([
            static fn () => $client->download('/export/report.csv', 1024),
            static fn () => $client->upload('/export/new.csv', 'x'),
            static fn () => $client->delete('/export/old.csv'),
        ] as $operation) {
            self::assertSame('tls_failed', self::outcome($operation)[0]);
        }
        // A cleartext listener may record TLS handshake bytes as lines; none of them is a login.
        foreach ($server->commands() as $line) {
            self::assertDoesNotMatchRegularExpression('/^(USER|PASS|CWD|RETR|STOR|DELE)\b/i', $line);
            self::assertStringNotContainsString('fixture pass 9', $line);
        }
        self::assertSame([], array_values(array_intersect(['stored', 'deleted', 'data-connection'], $server->names())));
    }

    public static function untrustedTls(): iterable
    {
        yield 'explicit TLS, authority not trusted' => ['ftpes', ['tls' => 'explicit'], 'files.fixture.test', false];
        yield 'implicit TLS, authority not trusted' => ['ftps', ['tls' => 'implicit'], 'files.fixture.test', false];
        yield 'explicit TLS, certificate of another name' => ['ftpes', ['tls' => 'explicit'], 'other.fixture.test', true];
        yield 'implicit TLS, certificate of another name' => ['ftps', ['tls' => 'implicit'], 'other.fixture.test', true];
        yield 'explicit TLS, server without TLS' => ['ftpes', ['tls' => 'none'], 'files.fixture.test', true];
        yield 'implicit TLS, server without TLS' => ['ftps', ['tls' => 'none'], 'files.fixture.test', true];
    }

    public function testACleartextProfileDoesNotAskForTls(): void
    {
        $certificate          = ConnectionHarness::certificate('files.fixture.test');
        $this->certificates[] = $certificate['directory'];
        $server               = $this->server(['tls' => 'explicit', 'certificate' => $certificate['server']]);
        // The server offers AUTH TLS; a cleartext profile does not ask for it.
        $client = $this->client($server, 'ftp');
        self::assertSame("id;amount\r\n1;10\r\n", $client->download('/export/report.csv', 1024));
        self::assertNotContains('AUTH TLS', $server->commands());
    }

    public function testNoFailureExposesTheCredentials(): void
    {
        $server = $this->server();
        $client = $this->client($server, 'ftp', [], [], 'fixture-leak-probe');
        $errors = [];
        foreach ([
            static fn () => $client->download('/export/report.csv', 10),
            static fn () => $client->download("/bad\npath", 10),
            static fn () => $client->upload('/export/new.csv', 'x'),
            static fn () => $client->delete('/export/old.csv'),
        ] as $operation) {
            try {
                $operation();
            } catch (Throwable $error) {
                $errors[] = $error;
            }
        }
        self::assertCount(4, $errors);
        ob_start();
        var_dump($client);
        $dump     = (string) ob_get_clean();
        $rendered = $dump . json_encode($this->harness()->rows, JSON_THROW_ON_ERROR) . json_encode($this->harness()->reporter->metrics(), JSON_THROW_ON_ERROR);
        foreach ($errors as $error) {
            $rendered .= $error . print_r($error->getTrace(), true);
        }
        self::assertStringNotContainsString('fixture-leak-probe', $rendered);
    }
}
