<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Tests\Unit\Policy;

use Netresearch\HttpGuard\{PolicyException, WireDnsQuery};
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class WireDnsQueryTest extends TestCase
{
    public function testUdpTruncationRetriesCompleteLengthPrefixedTcp(): void
    {
        // Trusted PHP binary and committed DNS responder argv; no request-controlled executable.
        // nosemgrep: php.lang.security.exec-use.exec-use
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/Fixtures/DnsTruncationResponder.php'],
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        fclose($pipes[0]);
        try {
            stream_set_timeout($pipes[1], 3);
            $readyLine = fgets($pipes[1]);
            self::assertIsString($readyLine);
            $ready = json_decode($readyLine, true, 512, JSON_THROW_ON_ERROR);
            self::assertSame('ready', $ready['status']);
            self::assertIsInt($ready['port']);
            $answer = (new WireDnsQuery(['127.0.0.1'], $ready['port'], 1))->query('api.example.', 1);
            self::assertTrue($answer->complete);
            self::assertSame('8.8.8.8', $answer->records[0]['ip']);
            $resultLine = fgets($pipes[1]);
            $stderr     = stream_get_contents($pipes[2]);
            self::assertIsString($resultLine, $stderr);
            $result = json_decode($resultLine, true, 512, JSON_THROW_ON_ERROR);
            self::assertSame('complete', $result['status']);
            self::assertTrue($result['udpTcpQueryIdentical']);
            self::assertTrue($result['lengthPrefixedResponse']);
            fclose($pipes[1]);
            fclose($pipes[2]);
            self::assertSame(0, proc_close($process), $stderr);
        } finally {
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            if (is_resource($process)) {
                proc_terminate($process);
                proc_close($process);
            }
        }
    }

    public function testALostDatagramIsRepeatedOnTheSameSocket(): void
    {
        $this->assertResolved('silence', 'answer');
    }

    public function testAForgedAnswerFromAnotherPortIsNotAccepted(): void
    {
        $this->assertResolved('other-port', 'answer');
    }

    public function testAForgedAnswerFromAnotherAddressIsNotAccepted(): void
    {
        if (PHP_OS_FAMILY !== 'Linux') {
            self::markTestSkipped('Needs a second loopback address');
        }
        $this->assertResolved('other-address', 'answer');
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testAHandledSignalDoesNotEndTheWaitForTheAnswer(): void
    {
        $signals = 0;
        $async   = pcntl_async_signals(true);
        pcntl_signal(SIGUSR1, static function () use (&$signals): void {
            ++$signals;
        });
        try {
            $this->assertResolved('signal');
        } finally {
            pcntl_signal(SIGUSR1, SIG_DFL);
            pcntl_async_signals($async);
        }
        self::assertSame(1, $signals);
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testAnExceptionOfTheSignalHandlerEndsTheWait(): void
    {
        $failure = new RuntimeException('time limit of the job');
        $async   = pcntl_async_signals(true);
        pcntl_signal(SIGUSR1, static fn () => throw $failure);
        try {
            $this->assertResolved('signal');
            self::fail('The exception of the signal handler was lost');
        } catch (RuntimeException $caught) {
            self::assertSame($failure, $caught);
        } finally {
            pcntl_signal(SIGUSR1, SIG_DFL);
            pcntl_async_signals($async);
        }
    }

    /** Asks a name server that treats the datagrams in the given way (see the fixture), the last one with the answer. */
    private function assertResolved(string ...$replies): void
    {
        // Trusted PHP binary and committed DNS responder argv; no request-controlled executable.
        // nosemgrep: php.lang.security.exec-use.exec-use
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/Fixtures/DnsDatagramResponder.php', ...$replies],
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        try {
            stream_set_timeout($pipes[1], 3);
            $ready = json_decode((string) fgets($pipes[1]), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame('ready', $ready['status']);
            $answer = (new WireDnsQuery(['127.0.0.1'], $ready['port'], 1))->query('api.example.', 1);
            self::assertSame(['203.0.115.7'], array_column($answer->records, 'ip'));
            self::assertSame(
                ['status' => 'complete', 'differentDatagrams' => 1, 'differentPeers' => 1],
                json_decode((string) fgets($pipes[1]), true, 512, JSON_THROW_ON_ERROR),
            );
        } finally {
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            proc_terminate($process);
            proc_close($process);
        }
    }

    public function testAQuestionWithoutAnswerIsSentThreeTimesFromOnePort(): void
    {
        $udp = stream_socket_server('udp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND);
        self::assertIsResource($udp);
        $name = stream_socket_get_name($udp, false);
        $sent = [];
        try {
            try {
                (new WireDnsQuery(['127.0.0.1'], (int) substr($name, strrpos($name, ':') + 1), 0.05))->query('api.example.', 1);
                self::fail('A question without an answer produced a resolution');
            } catch (PolicyException $e) {
                self::assertSame('resolution_unverified', $e->reasonCode());
            }
            stream_set_blocking($udp, false);
            while (is_string($datagram = stream_socket_recvfrom($udp, 65535, 0, $peer)) && $datagram !== '') {
                $sent[$peer][] = $datagram;
            }
        } finally {
            fclose($udp);
        }
        self::assertCount(1, $sent);
        $datagrams = reset($sent);
        self::assertCount(3, $datagrams);
        self::assertCount(1, array_unique($datagrams));
    }

    public function testNumericNameserverAndBoundedConfigurationAreMandatory(): void
    {
        foreach ([[], ['resolver.example'], ['127.0.0.1%eth0'], ['1.1.1.1', '8.8.8.8', '9.9.9.9', '4.4.4.4']] as $servers) {
            try {
                new WireDnsQuery($servers);
                self::fail('Bad resolver config accepted');
            } catch (PolicyException $e) {
                self::assertSame('configuration_invalid', $e->reasonCode());
            }
        }
    }

    public function testDnsBlackholeHasMeasuredQueryBudgetAndNoNativeFallback(): void
    {
        $udp = stream_socket_server('udp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND);
        self::assertIsResource($udp);
        $name    = stream_socket_get_name($udp, false);
        $port    = (int) substr($name, strrpos($name, ':') + 1);
        $started = hrtime(true);
        try {
            (new WireDnsQuery(['127.0.0.1'], $port, 0.05))->query('blackhole.example.', 1);
            self::fail('blackhole resolved');
        } catch (PolicyException $e) {
            self::assertSame('resolution_unverified', $e->reasonCode());
        } finally {
            fclose($udp);
        }
        $seconds = (hrtime(true) - $started) / 1000000000.0;
        self::assertGreaterThanOrEqual(0.04, $seconds);
        self::assertLessThan(0.5, $seconds);
    }

    public function testDefaultNameserverConfigurationIsOnlyNeededAtActualDnsQuery(): void
    {
        $query = new WireDnsQuery(resolvConfPath: '/definitely-nonexistent-http-guard-resolv.conf');
        self::assertInstanceOf(\Netresearch\HttpGuard\DnsQueryInterface::class, $query);
        try {
            $query->query('safe.example.', 1);
            self::fail('Missing resolver configuration accepted');
        } catch (PolicyException $e) {
            self::assertSame('configuration_invalid', $e->reasonCode());
        }
    }
}
