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
use Netresearch\HttpGuard\Tests\Unit\Connection\Fixtures\FailingStream;
use Netresearch\HttpGuard\Tests\Unit\Connection\Fixtures\FakeFtpProcess;
use Netresearch\HttpGuard\Tests\Unit\Connection\Fixtures\HostKeys;
use Netresearch\HttpGuard\Tests\Unit\Connection\Fixtures\TraceProbe;
use Netresearch\HttpGuard\TransferCredentials;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RuntimeException;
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

    private string $traceSetting = '';

    protected function setUp(): void
    {
        $this->traceSetting = TraceProbe::collectArguments();
    }

    protected function tearDown(): void
    {
        TraceProbe::restore($this->traceSetting);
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
     * @param array<string,mixed> $options
     *
     * @return array{0:FakeFtpProcess,1:array<string,mixed>} The server, and what the profile needs to trust it
     */
    private function tlsServer(string $tls, string $name, array $options): array
    {
        if ($tls === 'none') {
            return [$this->server($options), []];
        }
        $certificate          = ConnectionHarness::certificate($name);
        $this->certificates[] = $certificate['directory'];

        return [$this->server($options + ['tls' => $tls, 'certificate' => $certificate['server']]), ['caFile' => $certificate['authority']]];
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
        string $username = 'transfer',
    ): FileTransferClientInterface {
        if ($scheme === 'ftpes' && !self::libcurlHasExplicitTls()) {
            self::markTestSkipped('The guard refuses ftpes with libcurl before 7.79.0');
        }
        $this->harness?->restore();
        $this->harness = new ConnectionHarness(array_replace_recursive(
            [
                'resolver'    => ['staticHosts' => $hosts ?? ['files.fixture.test' => ['127.0.0.1']]],
                'connections' => ['fixture' => ConnectionHarness::profile($scheme . '://files.fixture.test:' . $server->port, $profile)],
            ],
            $extra,
        ));

        return $this->harness->factory->fileTransfer('fixture', new TransferCredentials($username, $password), 3000, 15000);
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

    /**
     * The events of the fixture in one line, for a failure message. The password and stored bytes stay out.
     *
     * @param list<array<string,mixed>> $events
     */
    private static function transcript(array $events): string
    {
        $lines = [];
        foreach ($events as $event) {
            unset($event['contents']);
            if ($event['event'] === 'command' && strtoupper(substr((string) $event['line'], 0, 5)) === 'PASS ') {
                $event['line'] = 'PASS [redacted]';
            }
            $lines[] = json_encode($event, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        }

        return implode(' ', $lines);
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
        self::assertSame(['connection', 'data-contact', 'data-connection', 'closed'], array_values(array_diff($server->names(), ['command'])));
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
        self::assertSame([0, 1], $this->harness()->operations());
    }

    public function testAPassiveReplyWithTheAddressOfTheServerOpensTheDataConnection(): void
    {
        $server = $this->server(['epsv' => false]);
        $client = $this->client($server);
        self::assertSame("id;amount\r\n1;10\r\n", $client->download('/export/report.csv', 1024));
        self::assertContains('PASV', $server->commands());
        self::assertContains('data-connection', $server->names());
        self::assertSame([['allow', null]], $this->harness()->outcomes());
    }

    public function testAPassiveReplyThatPointsAtAnotherAddressIsRefused(): void
    {
        $server = $this->server(['epsv' => false, 'pasvAddress' => '127.0.0.2', 'acceptTimeout' => 0.3]);
        $client = $this->client($server);
        self::assertSame(['policy', 'endpoint_mismatch'], self::outcome(static fn () => $client->download('/export/report.csv', 1024)));
        self::assertSame([['allow', null], ['deny', 'endpoint_mismatch']], $this->harness()->outcomes());
        self::assertSame([0, 0], $this->harness()->operations());
        $events = $server->events();
        $decoys = array_values(array_filter($events, static fn (array $event): bool => $event['event'] === 'decoy-listener'));
        if ($decoys === [] || $decoys[0]['bound'] !== true) {
            self::markTestSkipped('127.0.0.2 cannot be bound on this host; the decoy listener is not available.');
        }
        $names = array_column($events, 'event');
        self::assertNotContains('decoy-connection', $names);
        self::assertNotContains('data-contact', $names);
        // The server refused EPSV, so the refusal really concerns the PASV reply.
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

    public function testAPassiveContactWithoutATransferCommandIsRecorded(): void
    {
        // Control experiment for every test that expects no contact: a client that connects to the
        // passive port and leaves without RETR, STOR or NLST must not go unnoticed.
        $server  = $this->server();
        $control = stream_socket_client('tcp://127.0.0.1:' . $server->port, $errorNumber, $errorText, 3);
        self::assertIsResource($control);
        stream_set_timeout($control, 3);
        fgets($control);
        $reply = '';
        foreach (['USER transfer', 'PASS fixture pass 9', 'EPSV'] as $command) {
            fwrite($control, $command . "\r\n");
            $reply = (string) fgets($control);
        }
        self::assertSame(1, preg_match('/\|\|\|(\d+)\|/', $reply, $port));
        $data = stream_socket_client('tcp://127.0.0.1:' . $port[1], $errorNumber, $errorText, 3);
        self::assertIsResource($data);
        fclose($data);
        // While this connection is open, the number of connections cannot be told.
        try {
            $server->connectionsSoFar();
            self::fail('A probe that the server did not reach was counted');
        } catch (RuntimeException $pending) {
            self::assertStringContainsString('still serves an earlier connection', $pending->getMessage());
        }
        fclose($control);
        self::assertContains('data-contact', $server->names());
        self::assertNotContains('data-connection', $server->names());
    }

    /** @param array<string,mixed> $options */
    #[DataProvider('statedSizes')]
    public function testADownloadIsCompleteOrFails(array $options, ?string $contents, ?int $nativeCode, bool $endsAtTheOpeningReply = false): void
    {
        if ($endsAtTheOpeningReply && version_compare(self::libcurlVersion(), '7.87.0', '<')) {
            self::markTestSkipped('libcurl before 7.87.0 ends a download at the size in the opening reply');
        }
        $certificate          = ConnectionHarness::certificate('files.fixture.test');
        $this->certificates[] = $certificate['directory'];
        // Without a pin the client resolves the target itself, so the target is an address there. The
        // certificate names the host, so TLS is covered in enforce mode.
        foreach ([['ftp', 'none', 'enforce'], ['ftpes', 'explicit', 'enforce'], ['ftps', 'implicit', 'enforce'], ['ftp', 'none', 'observe'], ['ftp', 'none', 'disabled']] as [$scheme, $tls, $mode]) {
            if ($scheme === 'ftpes' && !self::libcurlHasExplicitTls()) {
                continue;
            }
            $server  = $this->server($options + ['tls' => $tls, 'certificate' => $certificate['server'], 'files' => ['/export/ten.bin' => '0123456789']]);
            $target  = $scheme . '://' . ($mode === 'enforce' ? 'files.fixture.test' : '127.0.0.1') . ':' . $server->port;
            $client  = $this->client($server, $scheme, ['target' => $target] + ($scheme === 'ftp' ? [] : ['caFile' => $certificate['authority']]), ['mode' => $mode]);
            $context = $scheme . ' ' . $mode;
            $sink    = fopen('php://temp', 'w+b');
            self::assertIsResource($sink);
            $received = null;
            $outcome  = self::outcome(static function () use ($client, $sink, &$received): void {
                $received = $client->downloadTo('/export/ten.bin', $sink, 1000);
            });
            if ($contents === null) {
                self::assertSame(['transfer_failed', $nativeCode], $outcome, $context);
            } else {
                self::assertSame(['none', null], $outcome, $context);
                self::assertSame([strlen($contents), $contents], [$received, stream_get_contents($sink, null, 0)], $context);
            }
            $server->stop();
        }
    }

    public static function statedSizes(): iterable
    {
        yield 'the true size' => [[], '0123456789', null];
        yield 'no size' => [['size' => false], '0123456789', null];
        yield 'a size of zero, as for an unknown one' => [['sizeReply' => 0], '0123456789', null];
        yield 'a size with text before it' => [['sizeReply' => 'about 10'], '0123456789', null];
        yield 'a size with many leading zeros' => [['sizeReply' => '000000000000000000000010'], '0123456789', null];
        yield 'the true size only in the opening reply' => [['size' => false, 'openingReply' => '150 Opening BINARY mode data connection for a (3 bytes).bin (10 bytes).'], '0123456789', null, true];
        yield 'a size that wins over the opening reply' => [['openingReply' => '125 Data connection open (3 bytes)'], '0123456789', null, true];
        yield 'a smaller size only in the opening reply' => [['size' => false, 'openingReply' => '150 Opening BINARY mode data connection for ten.bin (3 bytes)'], null, CURLE_PARTIAL_FILE, true];
        yield 'an early end that only the opening reply shows' => [['size' => false, 'openingReply' => '150 Opening BINARY mode data connection for ten.bin (10 bytes).', 'cutAfter' => 3], null, CURLE_PARTIAL_FILE];
        yield 'an early end that only the opening reply shows beside a size of zero' => [['sizeReply' => 0, 'openingReply' => '125 Data connection open (10 bytes)', 'cutAfter' => 3], null, CURLE_PARTIAL_FILE];
        yield 'a smaller size' => [['sizeReply' => 3], null, CURLE_PARTIAL_FILE];
        yield 'a smaller size with many leading zeros' => [['sizeReply' => '0000000000000000003'], null, CURLE_PARTIAL_FILE];
        yield 'a smaller size with text before it' => [['sizeReply' => 'about 3'], null, CURLE_PARTIAL_FILE];
        yield 'a larger size' => [['sizeReply' => 11], null, CURLE_PARTIAL_FILE];
        yield 'a transfer that ends early and is confirmed' => [['cutAfter' => 3], null, CURLE_PARTIAL_FILE];
        yield 'an empty transfer that is confirmed' => [['cutAfter' => 0], null, CURLE_PARTIAL_FILE];
        yield 'a transfer that ends early and is refused' => [['size' => false, 'cutAfter' => 3, 'endReply' => '426 aborted'], null, CURLE_PARTIAL_FILE];
    }

    /** @param array<string,mixed> $options */
    #[DataProvider('openTlsEnds')]
    public function testATlsDataConnectionWithoutAClosureAlertIsNoDownload(string $scheme, string $tls, array $options, bool $sizeShowsIt = false): void
    {
        $certificate          = ConnectionHarness::certificate('files.fixture.test');
        $this->certificates[] = $certificate['directory'];
        $server               = $this->server($options + ['tls' => $tls, 'certificate' => $certificate['server'], 'cutAbrupt' => true, 'files' => ['/export/ten.bin' => '0123456789']]);
        if (!$sizeShowsIt && self::libcurlAcceptsTheEnd($server, $tls, $certificate['authority'])) {
            self::assertTrue(version_compare(self::libcurlVersion(), '8.15.0', '<'), 'The manual says that libcurl notices a missing closure alert from 8.15.0 on');
            self::markTestSkipped('This libcurl does not notice a missing TLS closure alert');
        }
        $client = $this->client($server, $scheme, ['caFile' => $certificate['authority']]);
        self::assertSame('transfer_failed', self::outcome(static fn () => $client->download('/export/ten.bin', 1000))[0]);
    }

    public static function openTlsEnds(): iterable
    {
        foreach (['ftpes' => 'explicit', 'ftps' => 'implicit'] as $scheme => $tls) {
            yield $scheme . ', cut short, size unknown' => [$scheme, $tls, ['size' => false, 'cutAfter' => 3]];
            yield $scheme . ', cut short, size stated' => [$scheme, $tls, ['cutAfter' => 3], true];
            yield $scheme . ', complete' => [$scheme, $tls, []];
        }
    }

    /**
     * Whether libcurl alone, without the guard, reports success for this download. That depends on its
     * version, on the version of OpenSSL and on patches of the distribution.
     */
    private static function libcurlAcceptsTheEnd(FakeFtpProcess $server, string $tls, string $authority): bool
    {
        $handle = curl_init(($tls === 'implicit' ? 'ftps' : 'ftp') . '://files.fixture.test:' . $server->port . '/export/ten.bin');
        self::assertNotFalse($handle);
        curl_setopt_array($handle, [
            CURLOPT_RESOLVE               => ['files.fixture.test:' . $server->port . ':127.0.0.1'],
            CURLOPT_PROXY                 => '',
            CURLOPT_USERPWD               => 'transfer:fixture pass 9',
            CURLOPT_USE_SSL               => CURLUSESSL_ALL,
            CURLOPT_CAINFO                => $authority,
            CURLOPT_IGNORE_CONTENT_LENGTH => true,
            CURLOPT_RETURNTRANSFER        => true,
            CURLOPT_TIMEOUT               => 15,
        ]);
        curl_exec($handle);

        return curl_errno($handle) === CURLE_OK;
    }

    private static function libcurlVersion(): string
    {
        $version = curl_version();
        self::assertIsArray($version);

        return (string) $version['version'];
    }

    /** Before 7.79.0 a reply of the server can cancel the upgrade to TLS, so the guard refuses ftpes there. */
    private static function libcurlHasExplicitTls(): bool
    {
        return version_compare(self::libcurlVersion(), '7.79.0', '>=');
    }

    public function testASizeInTheOpeningReplyOfAListingIsNotCompared(): void
    {
        // What a server counts there is not always what it sends: line endings are converted.
        $server = $this->server(['openingReply' => '150 Opening ASCII mode data connection for file list (5 bytes)']);
        self::assertSame(['2026', 'old.csv', 'report.csv'], $this->client($server)->listDirectory('/export'));
    }

    public static function sizesBeyondTheLimit(): iterable
    {
        yield 'above the limit' => [5000];
        yield 'one byte above the limit' => [1025];
        yield 'nineteen digits' => ['9999999999999999999'];
        yield 'twenty digits' => ['99999999999999999999'];
    }

    public function testASizeInTheOpeningReplyBeyondTheLimitIsRefused(): void
    {
        foreach ([['size' => false], ['sizeReply' => 0]] as $options) {
            foreach (['5000', '99999999999999999999'] as $stated) {
                // The file itself is within the limit: only the stated size can cause the refusal.
                $server   = $this->server($options + ['openingReply' => '150 Opening BINARY mode data connection for report.csv (' . $stated . ' bytes).']);
                $client   = $this->client($server);
                $received = 0;
                self::assertSame(['size_limit_exceeded', 63], self::outcome(static function () use ($client, &$received): void {
                    $received = strlen($client->download('/export/report.csv', 1024));
                }), $stated);
                self::assertSame(0, $received);
                $server->stop();
            }
        }
    }

    #[DataProvider('sizesBeyondTheLimit')]
    public function testAStatedSizeBeyondTheLimitStopsBeforeTheTransfer(int|string $stated): void
    {
        $server = $this->server(['sizeReply' => $stated]);
        $client = $this->client($server);
        self::assertSame(['size_limit_exceeded', 63], self::outcome(static fn () => $client->download('/export/report.csv', 1024)));
        self::assertSame([], array_values(array_filter($server->commands(), static fn (string $line): bool => str_starts_with($line, 'RETR'))));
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

    /**
     * A TLS 1.3 server sends session tickets after the handshake. libcurl before 8.9.0 has closed the
     * data connection by then, and what it had not sent yet is lost. It therefore uploads over TLS 1.2.
     */
    #[DataProvider('tlsVariants')]
    public function testAnUploadArrivesCompletelyWhenTheSessionTicketsOfTheServerAreLate(string $scheme, string $serverMode): void
    {
        [$server, $profile] = $this->tlsServer($serverMode, 'files.fixture.test', ['lateHandshake' => true]);
        $client             = $this->client($server, $scheme, $profile);
        $contents           = FakeFtpProcess::generated('late session tickets', 300000);
        self::assertSame(['none', null], self::outcome(static fn () => $client->upload('/export/large.bin', $contents)), self::transcript($server->events()));
        $stored = array_values(array_filter($server->events(), static fn (array $event): bool => $event['event'] === 'stored'));
        self::assertSame([300000, hash('sha256', $contents)], [$stored[0]['bytes'], $stored[0]['sha256']]);
        $backend = curl_version()['ssl_version'] ?? null;
        if (is_string($backend) && stripos($backend, 'wolfssl') !== false) {
            // Some libcurl releases take TLS 1.2 as the only version with wolfSSL, not as the lowest one.
            self::assertContains($stored[0]['protocol'], ['TLSv1.2', 'TLSv1.3']);

            return;
        }
        self::assertSame(version_compare(self::libcurlVersion(), '8.9.0', '<') ? 'TLSv1.2' : 'TLSv1.3', $stored[0]['protocol']);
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
        self::assertNotContains('data-contact', $server->names());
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

    public function testAFileAndAListingThatArriveInSeveralPartsAreReturnedCompletely(): void
    {
        $contents = str_repeat('0123456789', 4000);
        $names    = array_map(static fn (int $number): string => sprintf('a-name-of-thirty-characters-%05d', $number), range(1, 700));
        $server   = $this->server(['files' => ['/large.bin' => $contents] + array_fill_keys(array_map(static fn (string $name): string => '/export/' . $name, $names), '')]);
        $client   = $this->client($server);
        self::assertSame($contents, $client->download('/large.bin', 40000));
        self::assertSame($names, $client->listDirectory('/export'));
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
            $rendered = TraceProbe::rendered($error) . json_encode($this->harness()->rows, JSON_THROW_ON_ERROR);
            self::assertSame([], self::exposures($rendered, ['fixture-wrong-secret', 'login incorrect'], 'refused login'));
        }
        // The transfer was permitted: the decision is "allow", the failure is not a policy decision.
        self::assertSame([['allow', null]], $this->harness()->outcomes());
    }

    /**
     * ProFTPD closes the data connection together with the refusal. With TLS, libcurl meets the broken
     * handshake first: a download ends there, and an upload or a listing asks for another passive
     * reply and reads the refusal instead. The category is the same as without TLS.
     *
     * @param array<string,string> $refuse
     */
    #[DataProvider('refusals')]
    public function testARefusedFileHasItsCategoryAlsoWhenTheDataConnectionBreaks(string $scheme, string $tls, string $mode, array $refuse = []): void
    {
        // Outside enforcing mode the operating system resolves the name.
        [$server, $profile] = $this->tlsServer($tls, 'localhost', ['refuse' => $refuse + [
            // A reply has one code, also with several lines or with a number in its text.
            'TYPE' => "200-the type\r\n200 ok",
            'SIZE' => "550-not one of the 150 files\r\n550 no such file",
            'RETR' => '550 no such file',
            'STOR' => "553-not one of the 150 names\r\n553 could not create file",
            'NLST' => '550 permission denied',
        ]]);
        $profile['target'] = $scheme . '://localhost:' . $server->port;
        $client            = $this->client($server, $scheme, $profile, ['mode' => $mode], 'fixture pass 9', ['localhost' => ['127.0.0.1']]);
        self::assertSame(['remote_not_found', 78], self::outcome(static fn () => $client->download('/export/missing.csv', 10)));
        self::assertSame(['remote_denied', 25], self::outcome(static fn () => $client->upload('/export/report.csv', 'x')));
        self::assertSame(['remote_not_found', 19], self::outcome(static fn () => $client->listDirectory('/export')));
        // Each operation got as far as its data connection.
        self::assertCount(3, array_keys($server->names(), 'data-contact', true), self::transcript($server->events()));
        // The transfers were permitted: the refusal of the server is no decision of the policy.
        self::assertSame($mode === 'disabled' ? [] : array_fill(0, 3, ['allow', null]), $this->harness()->outcomes());
    }

    public static function refusals(): iterable
    {
        yield 'without TLS' => ['ftp', 'none', 'enforce'];
        yield 'explicit TLS' => ['ftpes', 'explicit', 'enforce'];
        foreach (['enforce', 'observe', 'disabled'] as $mode) {
            yield 'implicit TLS, ' . $mode => ['ftps', 'implicit', $mode];
        }
        yield 'implicit TLS, PASV refused as well' => ['ftps', 'implicit', 'enforce', ['PASV' => '550 permission denied']];
    }

    /** After a refused EPSV libcurl has asked for a passive reply twice and does not do it again. */
    public function testAMissingFileHasItsCategoryAlsoWhenTheServerRefusesEpsv(): void
    {
        [$server, $profile] = $this->tlsServer('implicit', 'files.fixture.test', ['refuse' => [
            'EPSV' => '550 permission denied',
            'SIZE' => '550 no such file',
            'RETR' => '550 no such file',
        ]]);
        $client = $this->client($server, 'ftps', $profile);
        self::assertSame(['remote_not_found', 78], self::outcome(static fn () => $client->download('/export/missing.csv', 10)), self::transcript($server->events()));
    }

    /**
     * ProFTPD answers 450 when its configuration forbids the list, and libcurl takes this code for a directory
     * without files. With TLS and a new libcurl the broken handshake comes first and is no refusal of the file.
     */
    #[DataProvider('listsAnsweredWith450')]
    public function testAListAnsweredWith450IsEmptyOrFails(string $scheme, string $tls): void
    {
        [$server, $profile] = $this->tlsServer($tls, 'files.fixture.test', ['refuse' => ['NLST' => '450 /export: No such file or directory']]);
        $client             = $this->client($server, $scheme, $profile);
        $names              = null;
        $expected           = $tls === 'none' || version_compare(self::libcurlVersion(), '7.87.0', '<') ? [['none', null], []] : [['transfer_failed', 13], null];
        $outcome            = self::outcome(static function () use ($client, &$names): void {
            $names = $client->listDirectory('/export');
        });
        self::assertSame($expected, [$outcome, $names], self::transcript($server->events()));
    }

    public static function listsAnsweredWith450(): iterable
    {
        yield 'without TLS' => ['ftp', 'none'];
        yield 'implicit TLS' => ['ftps', 'implicit'];
    }

    /**
     * The handshake of the data connection breaks, and libcurl has read no refusal of the file: the
     * server opened the transfer, or its reply to RETR comes too late.
     *
     * @param array<string,mixed> $options
     */
    #[DataProvider('brokenHandshakes')]
    public function testABrokenHandshakeWithoutARefusalStaysAFailureOfTls(array $options, bool $refused = false): void
    {
        [$server, $profile] = $this->tlsServer('implicit', 'files.fixture.test', $options);
        $client             = $this->client($server, 'ftps', $profile);
        $libcurl            = self::libcurlVersion();
        $expected           = match (true) {
            // libcurl before 7.87.0 starts the handshake after the reply to RETR, so it reads the refusal.
            $refused && version_compare($libcurl, '7.87.0', '<') => ['remote_not_found', 78],
            // This release waits until its time limit when the server has opened a transfer.
            !$refused && $libcurl === '8.6.0' => ['timeout', 28],
            default                           => ['tls_failed', 35],
        };
        self::assertSame($expected, self::outcome(static fn () => $client->download('/export/report.csv', 100)), self::transcript($server->events()));
    }

    public static function brokenHandshakes(): iterable
    {
        yield 'an opened transfer' => [['refuse' => ['RETR' => '150 opening data connection']]];
        yield 'an opened transfer after a refused SIZE' => [['refuse' => ['SIZE' => '550 not allowed', 'RETR' => '150 opening data connection']]];
        yield 'a late refusal after a stated size' => [['refuse' => ['RETR' => '550 permission denied']], true];
        yield 'a late refusal by a server without SIZE' => [['size' => false, 'refuse' => ['RETR' => '550 permission denied']], true];
    }

    /**
     * The code 55x also answers a passive command that the server does not permit. It says nothing about
     * the file then, which exists here.
     *
     * @param array<string,mixed>                $options
     * @param list<array{0:string,1:string|int}> $expected
     */
    #[DataProvider('refusedPassiveCommands')]
    public function testARefusedPassiveCommandIsNoRefusalOfTheFile(string $operation, string $scheme, string $tls, array $options, array $expected): void
    {
        [$server, $profile] = $this->tlsServer($tls, 'files.fixture.test', $options);
        $client             = $this->client($server, $scheme, $profile);
        $outcome            = self::outcome(static fn () => match ($operation) {
            'download' => $client->download('/export/report.csv', 100),
            'upload'   => $client->upload('/export/new.csv', 'x'),
            'list'     => $client->listDirectory('/export'),
        });
        self::assertContains($outcome, $expected, self::transcript($server->events()));
        self::assertSame([['allow', null]], $this->harness()->outcomes());
    }

    public static function refusedPassiveCommands(): iterable
    {
        foreach (['download', 'upload', 'list'] as $operation) {
            // When libcurl notices the broken handshake only after the reply to TYPE, it asks for PASV again and takes the next reply for the one to PASV.
            yield $operation . ', EPSV refused, and the data port breaks the handshake' => [$operation, 'ftps', 'implicit', ['refuse' => ['EPSV' => '550 permission denied'], 'brokenData' => true], [['tls_failed', 35], ['transfer_failed', 13]]];
            yield $operation . ', EPSV and PASV refused' => [$operation, 'ftp', 'none', ['refuse' => ['EPSV' => '550 permission denied', 'PASV' => '550 permission denied']], [['transfer_failed', 13]]];
            yield $operation . ', PASV refused, after EPSV named a closed port' => [$operation, 'ftp', 'none', ['refuse' => ['PASV' => '550 permission denied'], 'epsvReply' => '229 Entering Extended Passive Mode (|||65535|)'], [['transfer_failed', 13]]];
        }
    }

    /** The data port breaks the handshake before a download gets as far as its file, and PASV is refused. */
    public function testADownloadThatNeverAskedForItsFileIsNotRefused(): void
    {
        [$server, $profile] = $this->tlsServer('implicit', 'files.fixture.test', ['refuse' => ['PASV' => '550 permission denied'], 'brokenData' => true]);
        $client             = $this->client($server, 'ftps', $profile);
        // libcurl before 7.87.0 starts the handshake after the reply to RETR and does not ask for PASV.
        $expected = version_compare(self::libcurlVersion(), '7.87.0', '<') ? ['tls_failed', 35] : ['transfer_failed', 13];
        self::assertSame($expected, self::outcome(static fn () => $client->download('/export/report.csv', 100)), self::transcript($server->events()));
    }

    /** Without TLS libcurl reads the reply to RETR. Its own number stays, whatever SIZE was answered with. */
    public function testTheNumberOfLibcurlStaysWhenItReadsTheRefusal(): void
    {
        $server = $this->server(['refuse' => ['SIZE' => '550 not allowed', 'RETR' => '450 file busy']]);
        $client = $this->client($server);
        self::assertSame(['remote_not_found', 19], self::outcome(static fn () => $client->download('/export/report.csv', 100)), self::transcript($server->events()));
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
        yield 'one of two addresses outside' => [[], [], ['files.fixture.test' => ['127.0.0.1', '10.23.5.12']], 'endpoint_mismatch', 'mixed'];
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

    public function testAProfileThatExpiresAfterThePlanIsRefusedBeforeTheTransfer(): void
    {
        $server  = $this->server();
        $client  = $this->client($server, 'ftp', ['expiresAt' => '2026-10-09T12:00:10Z']);
        $harness = $this->harness();
        // The profile expires between the approval of the plan and the network call.
        $harness->onRow = static function (array $row) use ($harness): void {
            if ($row['decision'] === 'allow') {
                $harness->now = new DateTimeImmutable('2026-10-09T12:00:10Z');
            }
        };
        self::assertSame(['policy', 'grant_invalid'], self::outcome(static fn () => $client->download('/export/report.csv', 1024)));
        self::assertSame(0, $server->connectionsSoFar());
        self::assertSame([['allow', null], ['deny', 'grant_invalid']], $harness->outcomes());
        self::assertSame([0, 0], $harness->operations());
    }

    public function testAServerThatNeverGreetsEndsInATimeoutWithinTheConnectBudget(): void
    {
        $server = $this->server(['stall' => true]);
        $this->client($server);
        $client  = $this->harness()->factory->fileTransfer('fixture', new TransferCredentials('transfer', 'fixture pass 9'), 400, 15000);
        $started = hrtime(true);
        self::assertSame(['timeout', 28], self::outcome(static fn () => $client->download('/export/report.csv', 1024)));
        // The server stays silent for four seconds; the connect budget ends the wait long before.
        self::assertLessThan(2.0, (hrtime(true) - $started) / 1e9);
        self::assertSame([['allow', null]], $this->harness()->outcomes());
    }

    /** libcurl before 8.6.0 looks at its time limit only when it waits, and more lines of the reply have come by then. */
    public function testAReplyWithoutAnEndDoesNotOutlastTheTimeLimit(): void
    {
        $server = $this->server(['endless' => ['PWD' => '257-more']]);
        $this->client($server);
        $client = $this->harness()->factory->fileTransfer('fixture', new TransferCredentials('transfer', 'fixture pass 9'), 1000, 1000);
        foreach ([
            'download' => static fn () => $client->download('/export/report.csv', 1024),
            'upload'   => static fn () => $client->upload('/export/new.csv', 'x'),
            'list'     => static fn () => $client->listDirectory('/export'),
            'delete'   => static fn () => $client->delete('/export/report.csv'),
        ] as $operation => $run) {
            $started = hrtime(true);
            $outcome = self::outcome($run);
            // The server sends for four seconds.
            self::assertLessThan(3.0, (hrtime(true) - $started) / 1e9, $operation);
            // A libcurl that limits the length of a reply ends the operation earlier, for example that of Debian 12.
            self::assertContains($outcome, [['timeout', 28], ['transfer_failed', 56]], $operation);
        }
        self::assertSame(array_fill(0, 4, ['allow', null]), $this->harness()->outcomes());
    }

    /** Some versions of libcurl wait for the reply to QUIT. The operation has its result by then and keeps it. */
    public function testAGoodbyeWithoutAnEndChangesNoResult(): void
    {
        $server = $this->server(['endless' => ['QUIT' => '221-more']]);
        $this->client($server);
        $client  = $this->harness()->factory->fileTransfer('fixture', new TransferCredentials('transfer', 'fixture pass 9'), 1000, 1000);
        $started = hrtime(true);
        self::assertSame(self::FILES['/export/report.csv'], $client->download('/export/report.csv', 1024));
        self::assertSame(['remote_not_found', 78], self::outcome(static fn () => $client->download('/export/missing.csv', 1024)));
        // The server sends for four seconds each time.
        self::assertLessThan(6.0, (hrtime(true) - $started) / 1e9);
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
        self::assertSame([0, 0], $harness->operations());

        // The protections of the client itself hold in every mode.
        $harness->rows = [];
        self::assertSame(['policy', 'invalid_target'], self::outcome(static fn () => $client->download("/export/report.csv\r\nDELE /export/report.csv", 10)));
        self::assertSame(['size_limit_exceeded', 63], self::outcome(static fn () => $client->download('/export/report.csv', 3)));
        self::assertSame([['deny', 'invalid_target'], ['would_deny', 'endpoint_mismatch']], $harness->outcomes());
        self::assertSame([0, 1], $harness->operations());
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
            'connections' => ['fixture' => ['target' => 'ftp://127.0.0.1:' . $server->port, 'allowedCidrs' => ['127.0.0.2/32'], 'dataPorts' => [1, 1023], 'expiresAt' => '2026-10-09T12:00:10Z']],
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
        self::assertSame([], array_values(array_intersect(['stored', 'deleted', 'data-contact'], $server->names())));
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

    #[DataProvider('tlsVariants')]
    public function testAServerThatRefusesToProtectTheDataGetsNoDataConnection(string $scheme, string $serverMode): void
    {
        $certificate          = ConnectionHarness::certificate('files.fixture.test');
        $this->certificates[] = $certificate['directory'];
        $server               = $this->server(['tls' => $serverMode, 'certificate' => $certificate['server'], 'protReply' => '534 protection level denied']);
        $client               = $this->client($server, $scheme, ['caFile' => $certificate['authority']]);
        foreach ([
            static fn () => $client->download('/export/report.csv', 1024),
            static fn () => $client->upload('/export/new.csv', 'not for a cleartext connection'),
            static fn () => $client->listDirectory('/export'),
            static fn () => $client->delete('/export/old.csv'),
        ] as $operation) {
            self::assertSame(['tls_failed', 64], self::outcome($operation));
        }
        $verbs = array_map(static fn (string $line): string => strtoupper(explode(' ', $line)[0]), $server->commands());
        self::assertContains('PROT', $verbs);
        self::assertSame([], array_values(array_intersect(['EPSV', 'PASV', 'RETR', 'STOR', 'NLST', 'LIST', 'DELE'], $verbs)));
        self::assertSame([], array_values(array_intersect(['stored', 'deleted', 'data-contact'], $server->names())));
        // The login itself was encrypted.
        foreach ($server->events() as $event) {
            if ($event['event'] === 'command' && in_array(strtoupper(explode(' ', (string) $event['line'])[0]), ['USER', 'PASS'], true)) {
                self::assertTrue($event['encrypted']);
            }
        }
    }

    public function testAnUpgradeTheServerOnlyClaimsReceivesNoCredentials(): void
    {
        $certificate          = ConnectionHarness::certificate('files.fixture.test');
        $this->certificates[] = $certificate['directory'];
        // The server answers AUTH TLS with 234 and stays in cleartext.
        $server = $this->server(['tls' => 'explicit', 'certificate' => $certificate['server'], 'authMode' => 'accept-no-tls']);
        $client = $this->client($server, 'ftpes', ['caFile' => $certificate['authority']]);
        foreach ([
            static fn () => $client->download('/export/report.csv', 1024),
            static fn () => $client->upload('/export/new.csv', 'x'),
            static fn () => $client->delete('/export/old.csv'),
        ] as $operation) {
            self::assertSame('tls_failed', self::outcome($operation)[0]);
        }
        self::assertContains('AUTH TLS', $server->commands());
        foreach ($server->commands() as $line) {
            self::assertDoesNotMatchRegularExpression('/^(USER|PASS|CWD|RETR|STOR|DELE)\b/i', $line);
            self::assertStringNotContainsString('fixture pass 9', $line);
        }
        self::assertSame([], array_values(array_intersect(['stored', 'deleted', 'data-contact'], $server->names())));
    }

    /**
     * Control for the refusals below: the data connections present a second certificate, and the
     * client checks it against the profile like the first one.
     */
    public function testADataConnectionWithASecondCertificateForTheNameIsUsed(): void
    {
        $certificate          = ConnectionHarness::certificate('files.fixture.test');
        $second               = ConnectionHarness::certificate('files.fixture.test', 'second fixture certificate');
        $this->certificates[] = $certificate['directory'];
        $this->certificates[] = $second['directory'];
        file_put_contents($certificate['authority'], (string) file_get_contents($second['authority']), FILE_APPEND);
        $server = $this->server(['tls' => 'explicit', 'certificate' => $certificate['server'], 'dataCertificate' => $second['server']]);
        $client = $this->client($server, 'ftpes', ['caFile' => $certificate['authority']]);
        self::assertSame("id;amount\r\n1;10\r\n", $client->download('/export/report.csv', 1024));
        $client->upload('/export/new.csv', 'for the named server');
        $events = $server->events();
        $seen   = self::transcript($events);
        $data   = array_values(array_filter($events, static fn (array $event): bool => in_array($event['event'], ['data-connection', 'data-tls-handshake-failed'], true)));
        self::assertSame(array_fill(0, 2, ['event' => 'data-connection', 'protected' => true]), $data, $seen);
        $stored = array_values(array_filter($events, static fn (array $event): bool => $event['event'] === 'stored'));
        self::assertCount(1, $stored, $seen);
        self::assertSame('for the named server', base64_decode((string) $stored[0]['contents'], true), $seen);
    }

    /**
     * What the server sees of a refused data connection depends on the TLS library and its version.
     * libcurl up to 8.16 lets OpenSSL end the handshake for a chain that does not verify, and the
     * server records a failed handshake. Since 8.17 it completes every handshake and checks chain
     * and name afterwards, as the older versions do when only the name is wrong. The server then
     * records a protected data connection that carried nothing and, for the upload, an empty file:
     * it acts on STOR before the client has seen the certificate.
     *
     * @param string $name    DNS name of the certificate the data connections present
     * @param bool   $trusted The CA file of the profile also holds that certificate
     */
    #[DataProvider('refusedDataCertificates')]
    public function testADataConnectionWithACertificateTheProfileDoesNotAcceptIsNotUsed(string $name, bool $trusted): void
    {
        $certificate          = ConnectionHarness::certificate('files.fixture.test');
        $other                = ConnectionHarness::certificate($name);
        $this->certificates[] = $certificate['directory'];
        $this->certificates[] = $other['directory'];
        if ($trusted) {
            file_put_contents($certificate['authority'], (string) file_get_contents($other['authority']), FILE_APPEND);
        }
        $server = $this->server(['tls' => 'explicit', 'certificate' => $certificate['server'], 'dataCertificate' => $other['server']]);
        $client = $this->client($server, 'ftpes', ['caFile' => $certificate['authority']]);
        $sink   = fopen('php://memory', 'w+');
        self::assertIsResource($sink);
        $download = self::outcome(static fn () => $client->downloadTo('/export/report.csv', $sink, 1024));
        $upload   = self::outcome(static fn () => $client->upload('/export/new.csv', 'not for another server'));
        rewind($sink);
        $received = (string) stream_get_contents($sink);
        fclose($sink);
        $events = $server->events();
        $seen   = sprintf('download %s, upload %s, server: %s', json_encode($download, JSON_THROW_ON_ERROR), json_encode($upload, JSON_THROW_ON_ERROR), self::transcript($events));

        // libcurl reports the certificate (60) when it meets it after the reply to RETR or STOR. When
        // it meets it before that reply, it takes the data connection for a failed EPSV attempt, sends
        // PASV and reports the reply it reads then (13). Neither order moves data.
        self::assertContains($download[0], ['tls_failed', 'transfer_failed'], $seen);
        self::assertContains($upload[0], ['tls_failed', 'transfer_failed'], $seen);
        self::assertSame('', $received, $seen);

        $verbs = [];
        $data  = [];
        foreach ($events as $event) {
            if ($event['event'] === 'command') {
                $verbs[] = strtoupper(explode(' ', (string) $event['line'])[0]);
            }
            if (in_array($event['event'], ['data-connection', 'data-tls-handshake-failed'], true)) {
                $data[] = $event;
            }
            if ($event['event'] === 'stored') {
                self::assertSame(0, $event['bytes'], $seen);
            }
        }
        // Both transfers were asked for, and each one got as far as the handshake of its data connection.
        self::assertSame(['RETR', 'STOR'], array_values(array_intersect($verbs, ['RETR', 'STOR'])), $seen);
        self::assertCount(2, $data, $seen);
        foreach ($data as $event) {
            // The handshake failed, or it completed for a protected connection and never for a cleartext one.
            self::assertTrue($event['event'] === 'data-tls-handshake-failed' || $event['protected'] === true, $seen);
        }
    }

    public static function refusedDataCertificates(): iterable
    {
        yield 'another name, authority not trusted' => ['other.fixture.test', false];
        // Only the name is wrong.
        yield 'another name, authority trusted' => ['other.fixture.test', true];
        // Only the chain is wrong: the certificate copies name and subject of the trusted one under another key.
        yield 'the name of the profile, authority not trusted' => ['files.fixture.test', false];
    }

    public function testAnExtendedPassiveReplyThatNamesAnAddressIsRefused(): void
    {
        // RFC 2428 leaves the address fields of the reply empty. A server that fills them in is not followed.
        $server = $this->server(['epsvReply' => '229 Entering Extended Passive Mode (|1|127.0.0.2|PORT|)', 'decoyAddress' => '127.0.0.2', 'acceptTimeout' => 0.3]);
        $client = $this->client($server);
        self::assertSame(['policy', 'endpoint_mismatch'], self::outcome(static fn () => $client->download('/export/report.csv', 1024)));
        $events = $server->events();
        self::assertSame([], array_values(array_intersect(['decoy-connection', 'data-contact'], array_column($events, 'event'))));
        $verbs = array_map(static fn (string $line): string => strtoupper(explode(' ', $line)[0]), $server->commands());
        self::assertContains('EPSV', $verbs);
        self::assertNotContains('RETR', $verbs);
    }

    public function testTheDataConnectionGoesToTheAddressTheControlConnectionReached(): void
    {
        // Two approved addresses. Only the second one answers on the control port; the first one
        // listens on the data port.
        $server = $this->server(['decoyAddress' => '127.0.0.2']);
        $client = $this->client($server, 'ftp', ['allowedCidrs' => ['127.0.0.1/32', '127.0.0.2/32']], [], 'fixture pass 9', ['files.fixture.test' => ['127.0.0.2', '127.0.0.1']]);
        self::assertSame("id;amount\r\n1;10\r\n", $client->download('/export/report.csv', 1024));
        $events = $server->events();
        $decoys = array_values(array_filter($events, static fn (array $event): bool => $event['event'] === 'decoy-listener'));
        if ($decoys === [] || $decoys[0]['bound'] !== true) {
            self::markTestSkipped('127.0.0.2 cannot be bound on this host; the decoy listener is not available.');
        }
        $names = array_column($events, 'event');
        self::assertNotContains('decoy-connection', $names);
        self::assertContains('data-connection', $names);
        self::assertContains('EPSV', $server->commands());
        self::assertSame([['allow', null]], $this->harness()->outcomes());
    }

    #[DataProvider('foreignPorts')]
    public function testADataPortOutsideTheProfileReceivesNoConnection(string $scheme, string $serverMode): void
    {
        $certificate          = ConnectionHarness::certificate('files.fixture.test');
        $this->certificates[] = $certificate['directory'];
        $server               = $this->server(['tls' => $serverMode, 'certificate' => $certificate['server'], 'foreignService' => true, 'acceptTimeout' => 0.3]);
        // The fixture names a port the system assigns, which is never below 1024.
        $client = $this->client($server, $scheme, ['dataPorts' => [1, 1023]] + ($scheme === 'ftp' ? [] : ['caFile' => $certificate['authority']]));
        self::assertSame(['policy', 'endpoint_mismatch'], self::outcome(static fn () => $client->upload('/export/new.csv', "FLUSHALL\r\n")));
        self::assertSame([['allow', null], ['deny', 'endpoint_mismatch']], $this->harness()->outcomes());
        self::assertSame([], array_values(array_intersect(['foreign-connection', 'data-contact', 'stored'], $server->names())));
        self::assertNotContains('STOR new.csv', $server->commands());
    }

    public function testObservingModeReportsADataPortOutsideTheProfileAndTransfers(): void
    {
        $server = $this->server();
        $client = $this->client($server, 'ftp', ['target' => 'ftp://127.0.0.1:' . $server->port, 'dataPorts' => [1, 1023]], ['mode' => 'observe']);
        self::assertSame("id;amount\r\n1;10\r\n", $client->download('/export/report.csv', 1024));
        self::assertSame([['allow', null], ['would_deny', 'endpoint_mismatch']], $this->harness()->outcomes());
        self::assertSame([0, 0], $this->harness()->operations());
    }

    /**
     * Known limit, see ADR-0019: inside the data ports of the profile the server chooses the port.
     * The address stays the one of the control connection.
     */
    #[DataProvider('foreignPorts')]
    public function testTheServerChoosesTheDataPortOnTheControlAddress(string $scheme, string $serverMode, bool $contentsArrive): void
    {
        $certificate          = ConnectionHarness::certificate('files.fixture.test');
        $this->certificates[] = $certificate['directory'];
        $server               = $this->server(['tls' => $serverMode, 'certificate' => $certificate['server'], 'foreignService' => true, 'acceptTimeout' => 0.3]);
        $client               = $this->client($server, $scheme, $scheme === 'ftp' ? [] : ['caFile' => $certificate['authority']]);
        $contents             = "FLUSHALL\r\ncontents for the file server\r\n";
        self::assertNotSame('none', self::outcome(static fn () => $client->upload('/export/new.csv', $contents))[0]);
        $foreign = array_values(array_filter($server->events(), static fn (array $event): bool => $event['event'] === 'foreign-connection'));
        self::assertCount(1, $foreign);
        $received = (string) base64_decode((string) $foreign[0]['received'], true);
        if ($contentsArrive) {
            // Cleartext FTP: the bytes of the upload reach the other service on the approved address.
            self::assertSame($contents, $received);
        } else {
            // With TLS the other service receives the start of a handshake and nothing of the file.
            self::assertStringStartsWith("\x16\x03", $received);
            self::assertStringNotContainsString('FLUSHALL', $received);
            self::assertStringNotContainsString('file server', $received);
        }
        self::assertNotContains('stored', $server->names());
    }

    public static function foreignPorts(): iterable
    {
        yield 'cleartext FTP' => ['ftp', 'none', true];
        yield 'explicit TLS' => ['ftpes', 'explicit', false];
        yield 'implicit TLS' => ['ftps', 'implicit', false];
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

    /**
     * @param list<string> $probes
     *
     * @return list<string> One entry per probe that the text contains; the text itself is not printed
     */
    private static function exposures(string $rendered, array $probes, string $where): array
    {
        $found = [];
        foreach ($probes as $probe) {
            if (str_contains($rendered, $probe)) {
                $found[] = $where . ': ' . $probe;
            }
        }

        return $found;
    }

    /** An exception that is no failure of the client, such as one of a signal handler, passes through it. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAnExceptionInsideACallbackCarriesNoReceivedData(): void
    {
        require_once __DIR__ . '/Fixtures/InterruptedCallback.php';
        $server     = $this->server(['files' => ['/a/report.csv' => 'downloaded-probe', '/a/downloaded-probe.csv' => 'x']]);
        $client     = $this->client($server);
        $sink       = fopen('php://memory', 'w+b');
        $exposed    = [];
        $operations = [
            'download'             => static fn () => $client->download('/a/report.csv', 100),
            'download to a stream' => static fn () => $client->downloadTo('/a/report.csv', $sink, 100),
            'listing'              => static fn () => $client->listDirectory('/a', 100),
        ];
        foreach ($operations as $name => $operation) {
            try {
                $operation();
                self::fail('No interruption: ' . $name);
            } catch (RuntimeException $error) {
                self::assertSame('interrupted', $error->getMessage());
                $exposed = [...$exposed, ...self::exposures(TraceProbe::rendered($error), ['downloaded-probe'], $name)];
            }
        }
        self::assertSame([], $exposed);
    }

    public function testNoFailureExposesCredentialsPathsOrContents(): void
    {
        $probes   = ['fixture-leak-probe', 'account-probe', 'path-probe', 'contents-probe', 'downloaded-probe'];
        $contents = 'contents-probe-' . str_repeat('0123456789', 4);
        $source   = fopen('php://temp', 'w+b');
        self::assertIsResource($source);
        fwrite($source, $contents);
        $server = $this->server(['user' => 'account-probe-41', 'files' => ['/path-probe/report.csv' => 'downloaded-probe-' . str_repeat('abcdefghij', 4)]]);

        // The login is refused: every operation fails after the transfer was set up.
        $refused    = $this->client($server, 'ftp', [], [], 'fixture-leak-probe', null, 'account-probe-41');
        $operations = [
            'download'             => static fn () => $refused->download('/path-probe/report.csv', 10),
            'download to a stream' => static fn () => $refused->downloadTo('/path-probe/report.csv', $source, 10),
            'upload'               => static fn () => $refused->upload('/path-probe/new.csv', $contents),
            'upload from a stream' => static fn () => $refused->uploadFrom('/path-probe/new.csv', $source, strlen($contents)),
            'listing'              => static fn () => $refused->listDirectory('/path-probe', 10),
            'delete'               => static fn () => $refused->delete('/path-probe/report.csv'),
            // Refused before a connection exists.
            'refused download path' => static fn () => $refused->download("/path-probe/bad\nname", 10),
            'refused sink path'     => static fn () => $refused->downloadTo('/path-probe/bad/../name', $source, 10),
            'refused upload path'   => static fn () => $refused->upload("/path-probe/bad\nname", $contents),
            'refused source path'   => static fn () => $refused->uploadFrom('/path-probe//name', $source, strlen($contents)),
            'refused listing path'  => static fn () => $refused->listDirectory('/path-probe/~name', 10),
            'refused delete path'   => static fn () => $refused->delete('/path-probe/name '),
            'refused limit'         => static fn () => $refused->download('/path-probe/report.csv', -1),
            'refused listing limit' => static fn () => $refused->listDirectory('/path-probe', -1),
            'refused size'          => static fn () => $refused->uploadFrom('/path-probe/new.csv', $source, -1),
            'refused sink'          => static fn () => $refused->downloadTo('/path-probe/report.csv', 'no stream', 10),
            'refused source'        => static fn () => $refused->uploadFrom('/path-probe/new.csv', 'no stream', 10),
        ];
        $exposed = [];
        foreach ($operations as $name => $operation) {
            rewind($source);
            try {
                $operation();
                self::fail('No failure: ' . $name);
            } catch (Throwable $error) {
                self::assertTrue($error instanceof PolicyException || $error instanceof OutboundConnectionException, $name . ': ' . $error::class);
                $exposed = [...$exposed, ...self::exposures(TraceProbe::rendered($error), $probes, $name)];
            }
        }
        ob_start();
        var_dump($refused);
        $dumps = ob_get_clean() . print_r($refused, true) . print_r((array) $refused, true);
        $dumps .= json_encode($this->harness()->rows, JSON_THROW_ON_ERROR) . json_encode($this->harness()->reporter->metrics(), JSON_THROW_ON_ERROR);
        $exposed = [...$exposed, ...self::exposures($dumps, $probes, 'client and events after a refused login')];

        // The policy refuses the destination: the engine throws below the client's own frames.
        $denied = $this->client($server, 'ftp', ['allowedCidrs' => ['127.0.0.2/32']], [], 'fixture-leak-probe', null, 'account-probe-41');
        foreach ([
            'denied upload'   => static fn () => $denied->upload('/path-probe/new.csv', $contents),
            'denied download' => static fn () => $denied->download('/path-probe/report.csv', 10),
            'denied delete'   => static fn () => $denied->delete('/path-probe/report.csv'),
        ] as $name => $operation) {
            try {
                $operation();
                self::fail('No failure: ' . $name);
            } catch (PolicyException $error) {
                self::assertSame('endpoint_mismatch', $error->reasonCode());
                $exposed = [...$exposed, ...self::exposures(TraceProbe::rendered($error), $probes, $name)];
            }
        }
        $exposed = [...$exposed, ...self::exposures(json_encode($this->harness()->rows, JSON_THROW_ON_ERROR), $probes, 'events after a denial')];

        // The login is accepted: failures while the file arrives.
        $accepted = $this->client($server, 'ftp', [], [], 'fixture pass 9', null, 'account-probe-41');
        $sink     = FailingStream::open();
        $expected = [
            'limit exceeded'             => 'size_limit_exceeded',
            'limit exceeded in a stream' => 'size_limit_exceeded',
            'missing file'               => 'remote_not_found',
            'missing directory'          => 'remote_denied',
            // The caller's own stream fails with an error that quotes the bytes it was given.
            'failing sink'   => 'transfer_failed',
            'failing source' => 'transfer_failed',
        ];
        $outcomes = [];
        foreach ([
            'limit exceeded'             => static fn () => $accepted->download('/path-probe/report.csv', 5),
            'limit exceeded in a stream' => static fn () => $accepted->downloadTo('/path-probe/report.csv', $source, 5),
            'missing file'               => static fn () => $accepted->download('/path-probe/missing.csv', 100),
            'missing directory'          => static fn () => $accepted->upload('/path-probe/missing/new.csv', $contents),
            'failing sink'               => static fn () => $accepted->downloadTo('/path-probe/report.csv', $sink, 100),
            'failing source'             => static fn () => $accepted->uploadFrom('/path-probe/new.csv', $sink, 10),
        ] as $name => $operation) {
            rewind($source);
            try {
                $operation();
                $outcomes[$name] = 'no failure';
            } catch (Throwable $error) {
                $exposed         = [...$exposed, ...self::exposures(TraceProbe::rendered($error), $probes, $name)];
                $outcomes[$name] = $error instanceof OutboundConnectionException ? $error->category() : $error::class;
            }
        }
        self::assertSame([], $exposed);
        self::assertSame($expected, $outcomes);
    }
}
