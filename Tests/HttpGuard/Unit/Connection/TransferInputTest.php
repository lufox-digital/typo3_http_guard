<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Tests\Unit\Connection;

use Closure;
use Error;
use Netresearch\HttpGuard\OutboundConnectionException;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\HttpGuard\RemotePath;
use Netresearch\HttpGuard\Tests\Unit\Connection\Fixtures\TraceProbe;
use Netresearch\HttpGuard\TransferCredentials;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;
use Throwable;

/** Paths and credentials are the only caller-controlled bytes that reach a control connection. */
final class TransferInputTest extends TestCase
{
    private string $traceSetting = '';

    protected function setUp(): void
    {
        $this->traceSetting = TraceProbe::collectArguments();
    }

    protected function tearDown(): void
    {
        TraceProbe::restore($this->traceSetting);
    }

    /** @param list<string> $segments */
    #[DataProvider('acceptedFiles')]
    public function testAFilePathIsSplitIntoLiteralSegments(string $path, array $segments, string $encoded): void
    {
        $file = RemotePath::file($path);
        self::assertSame($segments, $file->segments);
        self::assertSame($path, $file->literal());
        self::assertSame($encoded, $file->encoded());
    }

    public static function acceptedFiles(): iterable
    {
        yield 'one segment' => ['/report.csv', ['report.csv'], '/report.csv'];
        yield 'nested' => ['/export/2026/report.csv', ['export', '2026', 'report.csv'], '/export/2026/report.csv'];
        yield 'space inside a segment' => ['/export/annual report.csv', ['export', 'annual report.csv'], '/export/annual%20report.csv'];
        yield 'percent sign is literal' => ['/export/100%25.csv', ['export', '100%25.csv'], '/export/100%2525.csv'];
        yield 'reserved URI characters' => ['/a?b#c;type=a/d@e:f', ['a?b#c;type=a', 'd@e:f'], '/a%3Fb%23c%3Btype%3Da/d%40e%3Af'];
        yield 'wildcard characters are literal' => ['/export/*[a-z]{1}.csv', ['export', '*[a-z]{1}.csv'], '/export/%2A%5Ba-z%5D%7B1%7D.csv'];
        yield 'multibyte name' => ['/export/Übersicht.csv', ['export', 'Übersicht.csv'], '/export/%C3%9Cbersicht.csv'];
        yield 'tilde inside a segment' => ['/export/a~b', ['export', 'a~b'], '/export/a~b'];
        yield 'dots inside a segment' => ['/export/..report..csv', ['export', '..report..csv'], '/export/..report..csv'];
        yield 'longest segment' => ['/' . str_repeat('a', 255), [str_repeat('a', 255)], '/' . str_repeat('a', 255)];
        $longest = str_repeat('/' . str_repeat('a', 255), 16);
        yield 'longest path, 4096 bytes' => [$longest, array_fill(0, 16, str_repeat('a', 255)), $longest];
    }

    /** @param list<string> $segments */
    #[DataProvider('acceptedDirectories')]
    public function testADirectoryPathMayBeTheRootAndMayEndWithOneSlash(string $path, array $segments, string $literal): void
    {
        $directory = RemotePath::directory($path);
        self::assertSame($segments, $directory->segments);
        self::assertSame($literal, $directory->literal());
    }

    public static function acceptedDirectories(): iterable
    {
        yield 'root' => ['/', [], '/'];
        yield 'one segment' => ['/export', ['export'], '/export'];
        yield 'trailing slash' => ['/export/', ['export'], '/export'];
        yield 'nested with trailing slash' => ['/export/2026/', ['export', '2026'], '/export/2026'];
    }

    #[DataProvider('rejectedPaths')]
    public function testAPathAServerCouldReadInASecondWayIsRefused(string $path): void
    {
        foreach ([RemotePath::file(...), RemotePath::directory(...)] as $factory) {
            try {
                $factory($path);
                self::fail('The path was accepted: ' . json_encode($path));
            } catch (PolicyException $error) {
                self::assertSame('invalid_target', $error->reasonCode());
                // The refusal names the reason only, never the rejected value.
                self::assertSame('Outbound HTTP policy: invalid_target', $error->getMessage());
            }
        }
    }

    public static function rejectedPaths(): iterable
    {
        yield 'empty' => [''];
        yield 'relative' => ['export/report.csv'];
        yield 'relative dot' => ['./report.csv'];
        yield 'home directory' => ['~/report.csv'];
        yield 'home directory of another account' => ['/~root/.ssh/authorized_keys'];
        yield 'tilde segment' => ['/export/~'];
        yield 'carriage return and line feed' => ["/export/report.csv\r\nDELE /export/other.csv"];
        yield 'line feed' => ["/export/report.csv\nDELE /export/other.csv"];
        yield 'carriage return' => ["/export/report.csv\rDELE /export/other.csv"];
        yield 'trailing line feed' => ["/export/report.csv\n"];
        yield 'NUL' => ["/export/report.csv\x00.txt"];
        yield 'tab' => ["/export/re\tport.csv"];
        yield 'escape' => ["/export/\x1b[2Jreport.csv"];
        yield 'delete character' => ["/export/report\x7f.csv"];
        yield 'backslash' => ['/export\\report.csv'];
        yield 'dot segment' => ['/export/./report.csv'];
        yield 'parent segment' => ['/export/../etc/passwd'];
        yield 'parent segment at the end' => ['/export/..'];
        yield 'dot segment at the end' => ['/export/.'];
        yield 'empty segment' => ['/export//report.csv'];
        yield 'two leading slashes' => ['//export/report.csv'];
        yield 'two trailing slashes' => ['/export//'];
        yield 'two slashes only' => ['//'];
        yield 'three slashes only' => ['///'];
        yield 'segment with a leading space' => ['/export/ report.csv'];
        yield 'segment with a trailing space' => ['/export /report.csv'];
        yield 'name with a trailing space' => ['/export/report.csv '];
        yield 'invalid UTF-8' => ["/export/\xff.csv"];
        yield 'overlong UTF-8' => ["/export/\xc0\xae\xc0\xae/report.csv"];
        yield 'segment longer than 255 bytes' => ['/' . str_repeat('a', 256)];
        yield 'path longer than 4096 bytes' => ['/' . implode('/', array_fill(0, 41, str_repeat('a', 100)))];
        yield 'path of 4097 bytes' => [str_repeat('/' . str_repeat('a', 255), 15) . '/' . str_repeat('a', 127) . '/' . str_repeat('a', 128)];
    }

    #[DataProvider('filesOnly')]
    public function testAFileOperationNeedsAFileName(string $path): void
    {
        $this->expectException(PolicyException::class);
        $this->expectExceptionMessage('invalid_target');
        RemotePath::file($path);
    }

    public static function filesOnly(): iterable
    {
        yield 'root' => ['/'];
        yield 'trailing slash' => ['/export/'];
    }

    public function testCredentialsAreHandedOutUnchanged(): void
    {
        $credentials = new TransferCredentials('transfer', 'p@ss:w/rd?#% word');
        self::assertSame('transfer', $credentials->username());
        self::assertSame('p@ss:w/rd?#% word', $credentials->password());
        $anonymous = new TransferCredentials('anonymous', '');
        self::assertSame('', $anonymous->password());
        $longest = new TransferCredentials(str_repeat('u', 255), str_repeat('p', 1024));
        self::assertSame(255, strlen($longest->username()));
    }

    #[DataProvider('rejectedCredentials')]
    public function testCredentialsThatCouldStartASecondCommandAreRefused(string $username, string $password): void
    {
        try {
            new TransferCredentials($username, $password);
            self::fail('The credentials were accepted');
        } catch (PolicyException $error) {
            self::assertSame('option_forbidden', $error->reasonCode());
            self::assertSame('Outbound HTTP policy: option_forbidden', $error->getMessage());
            self::assertSecretFree($error, array_filter([$username, $password], static fn (string $value): bool => strlen($value) > 3));
        }
    }

    public static function rejectedCredentials(): iterable
    {
        yield 'empty user name' => ['', 'fixture pass 9'];
        yield 'user name with CR LF' => ["transfer\r\nDELE /export/report.csv", 'fixture pass 9'];
        yield 'user name with LF' => ["transfer\nPASS other", 'fixture pass 9'];
        yield 'user name with NUL' => ["transfer\x00", 'fixture pass 9'];
        yield 'user name with tab' => ["trans\tfer", 'fixture pass 9'];
        yield 'password with CR LF' => ['transfer', "fixture pass 9\r\nDELE /export/report.csv"];
        yield 'password with LF' => ['transfer', "fixture pass 9\n"];
        yield 'password with CR' => ['transfer', "fixture pass 9\r"];
        yield 'password with NUL' => ['transfer', "fixture\x00password"];
        yield 'password with delete character' => ['transfer', "fixture\x7fpassword"];
        yield 'user name longer than 255 bytes' => [str_repeat('u', 256), 'fixture pass 9'];
        yield 'password longer than 1024 bytes' => ['transfer', str_repeat('p', 1025)];
    }

    public function testCredentialsStayOutOfDumpsTracesAndSerializedData(): void
    {
        $credentials = new TransferCredentials('transfer-account', 'fixture-secret-value');
        ob_start();
        var_dump($credentials);
        $dump = (string) ob_get_clean();
        self::assertStringNotContainsString('fixture-secret-value', $dump);
        self::assertStringNotContainsString('transfer-account', $dump);
        self::assertStringNotContainsString('fixture-secret-value', print_r($credentials, true));
        self::assertSame(['username' => '[redacted]', 'password' => '[redacted]'], $credentials->__debugInfo());
        // The values are no properties of the object: no export, cast or encoder finds them.
        $exported = var_export($credentials, true) . print_r((array) $credentials, true) . print_r(get_mangled_object_vars($credentials), true)
            . json_encode($credentials, JSON_THROW_ON_ERROR) . json_encode((array) $credentials, JSON_THROW_ON_ERROR);
        self::assertFalse(str_contains($exported, 'fixture-secret-value'), 'An export holds the password');
        self::assertFalse(str_contains($exported, 'transfer-account'), 'An export holds the user name');
        self::assertSame([], (array) $credentials);
        self::assertSame(['transfer-account', 'fixture-secret-value'], [$credentials->username(), $credentials->password()]);
        // Two accounts side by side keep their own values.
        $other = new TransferCredentials('second-account', '');
        self::assertSame(['second-account', '', 'transfer-account', 'fixture-secret-value'], [$other->username(), $other->password(), $credentials->username(), $credentials->password()]);

        // The forged payload is a literal: an object of the class without properties, and nothing a caller supplies.
        self::assertSame('Netresearch\HttpGuard\TransferCredentials', TransferCredentials::class, 'The payload below names the class');
        foreach ([static fn () => serialize($credentials), static fn () => unserialize('O:41:"Netresearch\HttpGuard\TransferCredentials":0:{}')] as $operation) {
            try {
                $operation();
                self::fail('Credentials took part in serialization');
            } catch (PolicyException $error) {
                self::assertSame('option_forbidden', $error->reasonCode());
            }
        }

        try {
            (static fn (TransferCredentials $argument) => throw new RuntimeException('trace probe'))($credentials);
        } catch (RuntimeException $error) {
            self::assertSecretFree($error, ['fixture-secret-value', 'transfer-account']);
        }
        try {
            new TransferCredentials("transfer-account\n", 'fixture-secret-value');
            self::fail('A user name with a line feed was accepted');
        } catch (PolicyException $error) {
            // The constructor arguments are marked sensitive: a trace holds placeholders only.
            self::assertSecretFree($error, ['fixture-secret-value', 'transfer-account']);
        }
    }

    public function testAConnectionFailureCarriesAStableCategoryAndNoNativeText(): void
    {
        $failure = new OutboundConnectionException('remote_not_found', 78);
        self::assertSame(['remote_not_found', 78, 'Outbound connection failed: remote_not_found', 0], [$failure->category(), $failure->nativeCode(), $failure->getMessage(), $failure->getCode()]);
        $unknown = new OutboundConnectionException("server said: 550 no such file\r\n");
        self::assertSame(['transfer_failed', 0, 'Outbound connection failed: transfer_failed'], [$unknown->category(), $unknown->nativeCode(), $unknown->getMessage()]);
        self::assertSame(
            ['connect_failed', 'timeout', 'tls_failed', 'authentication_failed', 'host_key_rejected', 'remote_not_found', 'remote_denied', 'size_limit_exceeded', 'transfer_failed'],
            OutboundConnectionException::CATEGORIES,
        );
    }

    public function testEveryTransferErrorNumberHasOneStableCategory(): void
    {
        $expected = array_fill(0, 101, 'transfer_failed');
        foreach ([
            'connect_failed'        => [5, 6, 7],
            'timeout'               => [28],
            'tls_failed'            => [35, 51, 53, 54, 58, 59, 60, 64, 66, 77, 80, 82, 83, 90, 91, 98],
            'authentication_failed' => [67, 94],
            'remote_not_found'      => [19, 78],
            'remote_denied'         => [9, 21, 25, 70, 73],
            'size_limit_exceeded'   => [63],
        ] as $category => $numbers) {
            foreach ($numbers as $number) {
                $expected[$number] = $category;
            }
        }
        $actual = [];
        foreach (array_keys($expected) as $number) {
            $failure         = OutboundConnectionException::forTransferError($number);
            $actual[$number] = $failure->category();
            self::assertSame($number, $failure->nativeCode());
            self::assertSame('Outbound connection failed: ' . $expected[$number], $failure->getMessage());
        }
        self::assertSame($expected, $actual);
        foreach ([-1, 101, 1000, PHP_INT_MAX] as $number) {
            self::assertSame(['transfer_failed', $number], [OutboundConnectionException::forTransferError($number)->category(), OutboundConnectionException::forTransferError($number)->nativeCode()]);
        }
    }

    public function testCredentialsCannotBeCopiedOrCreatedAroundTheConstructor(): void
    {
        $credentials = new TransferCredentials('transfer-account', 'fixture-secret-value');
        try {
            $copy = clone $credentials;
            self::fail('Credentials were cloned: ' . $copy::class);
        } catch (Error $error) {
            self::assertStringContainsString('__clone', $error->getMessage());
        }
        // An instance that never ran the constructor holds nothing and says so.
        $hollow = (new ReflectionClass(TransferCredentials::class))->newInstanceWithoutConstructor();
        foreach ([static fn () => $hollow->username(), static fn () => $hollow->password()] as $read) {
            try {
                $read();
                self::fail('An instance without values returned one');
            } catch (PolicyException $error) {
                self::assertSame('option_forbidden', $error->reasonCode());
            }
        }
    }

    #[DataProvider('refusedPathProbes')]
    public function testARefusedPathIsNotPartOfTheError(Closure $parse): void
    {
        try {
            $parse();
            self::fail('The path was accepted');
        } catch (PolicyException $error) {
            self::assertSame('invalid_target', $error->reasonCode());
            self::assertSecretFree($error, ['customer-4711-probe']);
        }
    }

    public static function refusedPathProbes(): iterable
    {
        yield 'file' => [static fn () => RemotePath::file("/customer-4711-probe/invoice\n.pdf")];
        yield 'file with an empty segment' => [static fn () => RemotePath::file('/customer-4711-probe//invoice.pdf')];
        yield 'directory' => [static fn () => RemotePath::directory("/customer-4711-probe/\x00")];
        yield 'directory with a dot segment' => [static fn () => RemotePath::directory('/customer-4711-probe/../')];
    }

    /** @param list<string> $secrets */
    private static function assertSecretFree(Throwable $error, array $secrets): void
    {
        $rendered = TraceProbe::rendered($error);
        // The rendered text is not printed on failure: it can be megabytes.
        self::assertSame([], array_values(array_filter($secrets, static fn (string $secret): bool => str_contains($rendered, $secret))));
    }
}
