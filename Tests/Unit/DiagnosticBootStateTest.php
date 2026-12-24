<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit;

use GuzzleHttp\Psr7\Request;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\NrHttpGuard\Diagnostics\DiagnosticBootState;
use Netresearch\NrHttpGuard\EventListener\RegisterGuardListener;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TYPO3\CMS\Core\Core\Event\BootCompletedEvent;

final class DiagnosticBootStateTest extends TestCase
{
    private mixed $globals;
    private array $argv;

    protected function setUp(): void
    {
        $this->globals = $GLOBALS['TYPO3_CONF_VARS'] ?? null;
        $this->argv    = $_SERVER['argv'];
    }

    protected function tearDown(): void
    {
        $_SERVER['argv'] = $this->argv;
        if ($this->globals === null) {
            unset($GLOBALS['TYPO3_CONF_VARS']);
        } else {
            $GLOBALS['TYPO3_CONF_VARS'] = $this->globals;
        }
    }

    /** @param list<mixed> $arguments */
    #[DataProvider('invocations')]
    public function testOnlyTheDiagnosticCommandsAndTheCacheFlushAreEligible(bool $eligible, array $arguments): void
    {
        self::assertSame($eligible, (new DiagnosticBootState())->isDiagnosticInvocation(['typo3', ...$arguments]));
    }

    /** @return iterable<string,array{bool,list<mixed>}> */
    public static function invocations(): iterable
    {
        $eligible = [
            'http-guard:doctor', 'http-guard:config-check', 'http-guard:policy-check https://example.org/', 'http-guard:legacy-report', 'cache:flush',
            'http-guard:connection-check erp-files --no-dns', '--quiet http-guard:connection-check erp-files', 'http-guard:conn erp-files',
            '--quiet http-guard:doctor', '-v cache:flush --group pages', 'http-guard:doctor --help', 'http-guard:config-check scheduler:run',
            // The console completes each part of a name. Several commands match the last two, and it runs none of them.
            'http-guard:doc', 'http-guard:conf', 'http-guard:pol', 'http-guard:legacy', 'http-g:doctor', 'h:d', 'HTTP-Guard:Doctor', 'cache:f', 'c:flush',
            'http-guard:', 'cache:',
            'help http-guard:doctor', '--no-ansi help -v cache:fl',
        ];
        $refused = [
            '', '--help', 'help', 'help scheduler:run', 'help help http-guard:doctor', 'list', 'cache:warmup', 'scheduler:run', 'extension:setup', 'setup',
            'scheduler:run http-guard:doctor', 'scheduler:run help http-guard:doctor',
            'http-guard:unknown', 'http-guard:doctors', 'http-guard:statistics-prune', 'http-guard', 'cache', 'cache:flush:pages', 'cache:flushtags', 'flush',
            'xhttp-guard:doctor', '.*:.*', 'http.guard:doctor', '{:flush', 'cache:flus*',
        ];
        foreach ([[true, $eligible], [false, $refused]] as [$expected, $lines]) {
            foreach ($lines as $line) {
                yield 'typo3 ' . $line => [$expected, $line === '' ? [] : explode(' ', $line)];
            }
        }
        yield 'line break after the name' => [false, ["http-guard:doctor\n"]];
        yield 'argument that is no text' => [false, ['http-guard:doctor', 1]];
    }

    public function testAnArgumentListWithKeysIsNoInvocation(): void
    {
        self::assertFalse((new DiagnosticBootState())->isDiagnosticInvocation([0 => 'typo3', 2 => 'http-guard:doctor']));
        self::assertFalse((new DiagnosticBootState())->isDiagnosticInvocation([]));
    }

    public function testDiagnosticFailureLeavesAFirstDenialBeforeAnyLeaf(): void
    {
        $_SERVER['argv'] = ['typo3', '--no-interaction', 'http-guard:doctor'];
        $state           = new DiagnosticBootState();
        $listener        = new RegisterGuardListener(
            static function (): never {
                throw new PolicyException('configuration_invalid');
            },
            $state,
        );
        $listener(new BootCompletedEvent(false));
        self::assertSame('configuration_invalid', $state->failureReason);
        $leafCalls = 0;
        $first     = array_values($GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler'])[0];
        $handler   = $first(
            static function () use (&$leafCalls): void {
                ++$leafCalls;
            },
        );
        try {
            $handler(new Request('GET', 'http://guard.test/a'), []);
            self::fail('expected first denial');
        } catch (PolicyException $exception) {
            self::assertSame('configuration_invalid', $exception->reasonCode());
        }
        self::assertSame(0, $leafCalls);
    }

    public function testOrdinaryBootstrapStillThrows(): void
    {
        $_SERVER['argv'] = ['typo3', 'cache:warmup'];
        $listener        = new RegisterGuardListener(
            static function (): never {
                throw new PolicyException('configuration_invalid');
            },
            new DiagnosticBootState(),
        );
        $this->expectException(PolicyException::class);
        $listener(new BootCompletedEvent(false));
    }

    public function testPolicyFailuresAreNotAcceptedAsDiagnosticBootstrapFailures(): void
    {
        $_SERVER['argv'] = ['typo3', 'http-guard:doctor'];
        $listener        = new RegisterGuardListener(
            static function (): never {
                throw new PolicyException('grant_invalid');
            },
            new DiagnosticBootState(),
        );
        $this->expectException(PolicyException::class);
        $listener(new BootCompletedEvent(false));
    }
}
