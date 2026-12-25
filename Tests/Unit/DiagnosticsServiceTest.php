<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Lufox\LfHttpGuard\Tests\Unit;

use DateTimeImmutable;
use LogicException;
use Lufox\HttpGuard\ClockInterface;
use Lufox\LfHttpGuard\Configuration\ConfigurationLoader;
use Lufox\LfHttpGuard\Diagnostics\DiagnosticBootState;
use Lufox\LfHttpGuard\Diagnostics\DiagnosticsService;
use Lufox\LfHttpGuard\Diagnostics\LegacyConfigurationInventory;
use Lufox\LfHttpGuard\Http\MiddlewareRegistry;
use Lufox\LfHttpGuard\Tests\Fixtures\KnownStatistics;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TYPO3\CMS\Core\Http\Client\GuzzleClientFactory;

final class DiagnosticsServiceTest extends TestCase
{
    private mixed $original;
    private array $proxyEnvironment = [];

    protected function setUp(): void
    {
        $layer                      = static fn (callable $next): callable => $next;
        $this->original             = $GLOBALS['TYPO3_CONF_VARS'] ?? null;
        $GLOBALS['TYPO3_CONF_VARS'] = ['HTTP' => ['verify' => true, 'handler' => [MiddlewareRegistry::BOUNDARY => $layer, MiddlewareRegistry::TERMINAL => $layer]]];
        foreach (getenv(null, true) ?: [] as $key => $value) {
            if (in_array(strtolower((string) $key), ['http_proxy', 'https_proxy', 'all_proxy', 'no_proxy'], true)) {
                $this->proxyEnvironment[$key] = $value;
                putenv($key);
            }
        }
    }

    protected function tearDown(): void
    {
        if ($this->original === null) {
            unset($GLOBALS['TYPO3_CONF_VARS']);
        } else {
            $GLOBALS['TYPO3_CONF_VARS'] = $this->original;
        }
        foreach (getenv(null, true) ?: [] as $key => $value) {
            if (in_array(strtolower((string) $key), ['http_proxy', 'https_proxy', 'all_proxy', 'no_proxy'], true)) {
                putenv($key);
            }
        }
        foreach ($this->proxyEnvironment as $key => $value) {
            putenv($key . '=' . $value);
        }
    }

    private function service(): DiagnosticsService
    {
        $clock = new class implements ClockInterface {
            public function now(): DateTimeImmutable
            {
                return new DateTimeImmutable('2026-10-09T12:00:00Z');
            }

            public function monotonic(): float
            {
                return 0.0;
            }
        };

        return new DiagnosticsService(
            new ConfigurationLoader(),
            new DiagnosticBootState(),
            new LegacyConfigurationInventory(),
            static fn () => new class {
                public function assertValid(): void {}
            },
            static fn () => throw new LogicException('Forbidden raw syntax reached policy engine'),
            static fn () => throw new LogicException('Forbidden raw syntax reached registry'),
            $clock,
            new GuzzleClientFactory(),
            static fn (): KnownStatistics => new KnownStatistics(),
        );
    }

    #[DataProvider('forbiddenRawTargets')]
    public function testRawSyntaxRejectsBeforePsr7CanEraseIt(string $url): void
    {
        $result = $this->service()->policyCheck($url, noDns: true);
        self::assertSame(2, $result->exitCode);
        self::assertSame('invalid_target', $result->payload['reasonCode']);
        self::assertFalse($result->payload['httpSent']);
    }

    public static function forbiddenRawTargets(): iterable
    {
        yield 'backslash' => ['http://guard.test:8080/a\b'];
        yield 'backslash before a fragment' => ['http://guard.test:8080/a\b#fragment'];
        yield 'space' => ['http://guard.test:8080/a b'];
        yield 'nothing but a fragment' => ['#http://guard.test:8080/a'];
    }

    public function testOverdueReviewWarnsWithoutDisablingConfiguredProfile(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['lf_http_guard'] = [
            'endpoints' => [
                'past-review' => [
                    'origin'       => 'https://erp.test',
                    'allowedCidrs' => ['10.23.5.12/32'],
                    'methods'      => ['POST'],
                    'purpose'      => 'Synthetic fixture',
                    'owner'        => 'Test maintainers',
                    'reviewAfter'  => '2026-10-08',
                ],
                'future-review' => [
                    'origin'       => 'https://other.test',
                    'allowedCidrs' => ['10.23.5.13/32'],
                    'methods'      => ['POST'],
                    'purpose'      => 'Synthetic fixture',
                    'owner'        => 'Test maintainers',
                    'reviewAfter'  => '2026-10-10',
                ],
            ],
        ];
        $service = $this->service();
        $config  = $service->configCheck();
        self::assertSame(0, $config->exitCode);
        self::assertSame(['past-review'], $config->payload['warnings']['overdueEndpointReviews']);
        self::assertSame(2, $config->payload['endpointCount']);
        $doctor = $service->doctor();
        self::assertSame(0, $doctor->exitCode);
        self::assertTrue($doctor->payload['protected']);
        self::assertSame(['past-review'], $doctor->payload['warnings']['overdueEndpointReviews']);
    }

    public function testDoctorReportsMixedCaseNoProxyAsUnsupportedWithoutValues(): void
    {
        putenv('No_PrOxY=synthetic-secret-proxy-exclusion');
        $doctor = $this->service()->doctor();
        self::assertSame(3, $doctor->exitCode);
        self::assertFalse($doctor->payload['protected']);
        self::assertSame('proxy_unsupported', $doctor->payload['reasonCode']);
        self::assertSame(['No_PrOxY'], $doctor->payload['proxy']['processVariablesPresent']);
        self::assertStringNotContainsString(
            'synthetic-secret-proxy-exclusion',
            json_encode($doctor->payload, JSON_THROW_ON_ERROR),
        );
    }
}
