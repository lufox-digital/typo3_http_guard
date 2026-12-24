<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit\Analysis;

use DateTimeImmutable;
use LogicException;
use Netresearch\HttpGuard\ClockInterface;
use Netresearch\NrHttpGuard\Analysis\GuardHealth;
use Netresearch\NrHttpGuard\Configuration\ConfigurationLoader;
use Netresearch\NrHttpGuard\Diagnostics\DiagnosticBootState;
use Netresearch\NrHttpGuard\Diagnostics\DiagnosticsService;
use Netresearch\NrHttpGuard\Diagnostics\LegacyConfigurationInventory;
use Netresearch\NrHttpGuard\Tests\Fixtures\KnownStatistics;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

final class GuardHealthTest extends TestCase
{
    private const UNKNOWN = [
        'available'                  => true,
        'configurationValid'         => false,
        'mode'                       => '',
        'policyRevision'             => '',
        'protected'                  => false,
        'reasonCode'                 => '',
        'overdueReviews'             => [],
        'tlsVerificationNotRequired' => false,
        'proxyVariables'             => [],
    ];

    private mixed $original = null;

    /** @var array<string,string> */
    private array $proxyEnvironment = [];

    protected function setUp(): void
    {
        $this->original             = $GLOBALS['TYPO3_CONF_VARS'] ?? null;
        $GLOBALS['TYPO3_CONF_VARS'] = [];
        foreach (self::proxyVariables() as $key => $value) {
            $this->proxyEnvironment[$key] = $value;
            putenv($key);
        }
    }

    protected function tearDown(): void
    {
        if ($this->original === null) {
            unset($GLOBALS['TYPO3_CONF_VARS']);
        } else {
            $GLOBALS['TYPO3_CONF_VARS'] = $this->original;
        }
        foreach (array_keys(self::proxyVariables()) as $key) {
            putenv($key);
        }
        foreach ($this->proxyEnvironment as $key => $value) {
            putenv($key . '=' . $value);
        }
    }

    public function testADefaultInstallationIsProtectedAndDoesNotRequireCertificateVerification(): void
    {
        $service = $this->service();
        $report  = (new GuardHealth($service))->report();
        self::assertSame(
            [
                'available'                  => true,
                'configurationValid'         => true,
                'mode'                       => 'enforce',
                'policyRevision'             => $service->doctor()->payload['policyRevision'],
                'protected'                  => true,
                'reasonCode'                 => '',
                'overdueReviews'             => [],
                'tlsVerificationNotRequired' => true,
                'proxyVariables'             => [],
            ],
            $report,
        );
        self::assertMatchesRegularExpression('/^\S+$/', $report['policyRevision']);
    }

    public function testObserveModeOverdueReviewsAndOptionalTlsVerificationAreReported(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard'] = [
            'mode'      => 'observe',
            'tls'       => ['requireVerification' => false],
            'endpoints' => [
                'past-review' => [
                    'origin'       => 'https://erp.test',
                    'allowedCidrs' => ['10.23.5.12/32'],
                    'methods'      => ['POST'],
                    'purpose'      => 'Synthetic fixture',
                    'owner'        => 'Test maintainers',
                    'reviewAfter'  => '2026-10-08',
                ],
                'older-review' => [
                    'origin'       => 'https://crm.test',
                    'allowedCidrs' => ['10.23.5.14/32'],
                    'methods'      => ['GET'],
                    'purpose'      => 'Synthetic fixture',
                    'owner'        => 'Test maintainers',
                    'reviewAfter'  => '2026-01-01',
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
        $report  = (new GuardHealth($service))->report();
        self::assertSame($service->doctor()->payload['warnings']['overdueEndpointReviews'], $report['overdueReviews']);
        self::assertEqualsCanonicalizing(['past-review', 'older-review'], $report['overdueReviews']);
        unset($report['policyRevision'], $report['overdueReviews']);
        self::assertSame(
            [
                'available'                  => true,
                'configurationValid'         => true,
                'mode'                       => 'observe',
                'protected'                  => false,
                'reasonCode'                 => '',
                'tlsVerificationNotRequired' => true,
                'proxyVariables'             => [],
            ],
            $report,
        );
    }

    public function testAnInvalidConfigurationIsReportedWithItsReason(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard'] = ['mode' => 'sometimes'];

        self::assertSame(array_replace(self::UNKNOWN, ['reasonCode' => 'configuration_invalid']), (new GuardHealth($this->service()))->report());
    }

    public function testAProxyOfTheProcessIsNamedWithoutItsValue(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard'] = ['tls' => ['requireVerification' => true]];
        putenv('HTTPS_PROXY=http://user:secret@proxy.invalid:3128');
        $report = (new GuardHealth($this->service()))->report();
        self::assertFalse($report['tlsVerificationNotRequired']);

        self::assertSame(['HTTPS_PROXY'], $report['proxyVariables']);
        self::assertSame([true, false, 'proxy_unsupported'], [$report['configurationValid'], $report['protected'], $report['reasonCode']]);
        self::assertStringNotContainsString('secret', json_encode($report, JSON_THROW_ON_ERROR));
    }

    public function testAFailingDiagnosticIsReportedAsUnavailableAndNeverAsProtected(): void
    {
        $health = new GuardHealth($this->service(static fn () => throw new LogicException('registry cannot be built')));

        self::assertSame(array_replace(self::UNKNOWN, ['available' => false]), $health->report());
        self::assertSame(array_keys(self::UNKNOWN), array_keys($health->report()));
    }

    /** @return iterable<string,array{0:array<array-key,mixed>,1:array<string,mixed>}> */
    public static function payloads(): iterable
    {
        yield 'nothing stated' => [[], []];
        yield 'everything stated' => [
            [
                'registryValid'  => true,
                'mode'           => 'enforce',
                'policyRevision' => 'rev',
                'protected'      => true,
                'reasonCode'     => 'proxy_unsupported',
                'warnings'       => ['overdueEndpointReviews' => ['a', 'b'], 'tlsVerificationPolicyNotRequired' => true],
                'proxy'          => ['processVariablesPresent' => ['HTTP_PROXY', 'no_proxy']],
            ],
            [
                'configurationValid'         => true,
                'mode'                       => 'enforce',
                'policyRevision'             => 'rev',
                'protected'                  => true,
                'reasonCode'                 => 'proxy_unsupported',
                'overdueReviews'             => ['a', 'b'],
                'tlsVerificationNotRequired' => true,
                'proxyVariables'             => ['HTTP_PROXY', 'no_proxy'],
            ],
        ];
        yield 'truthy values are not statements' => [
            [
                'registryValid'  => 1,
                'mode'           => ['enforce'],
                'policyRevision' => 7,
                'protected'      => 'yes',
                'reasonCode'     => null,
                'warnings'       => ['overdueEndpointReviews' => 'a', 'tlsVerificationPolicyNotRequired' => 1],
                'proxy'          => ['processVariablesPresent' => 'HTTP_PROXY'],
            ],
            [],
        ];
        yield 'sections of the wrong type' => [['warnings' => 'overdueEndpointReviews', 'proxy' => true, 'registryValid' => 'true', 'protected' => 1], []];
        yield 'only texts are listed, in their order and renumbered' => [
            [
                'warnings' => ['overdueEndpointReviews' => [3 => 'c', 'x' => 5, 1 => 'a', 2 => null, 4 => ['b'], 5 => new stdClass(), 6 => ''], 'tlsVerificationPolicyNotRequired' => false],
                'proxy'    => ['processVariablesPresent' => [true, 'ALL_PROXY']],
            ],
            ['overdueReviews' => ['c', 'a', ''], 'proxyVariables' => ['ALL_PROXY']],
        ];
        yield 'false stays false' => [['registryValid' => false, 'protected' => false, 'warnings' => ['tlsVerificationPolicyNotRequired' => false]], []];
    }

    /**
     * @param array<array-key,mixed> $payload
     * @param array<string,mixed>    $expected
     */
    #[DataProvider('payloads')]
    public function testOnlyWhatTheDiagnosticStatesInTheExpectedFormIsTakenOver(array $payload, array $expected): void
    {
        self::assertSame(array_replace(self::UNKNOWN, $expected), GuardHealth::interpret($payload));
        self::assertSame(array_replace(self::UNKNOWN, $expected, ['available' => false]), GuardHealth::interpret($payload, false));
    }

    /** @return array<string,string> */
    private static function proxyVariables(): array
    {
        $variables = [];
        foreach (getenv() as $key => $value) {
            if (in_array(strtolower((string) $key), ['http_proxy', 'https_proxy', 'all_proxy', 'no_proxy'], true)) {
                $variables[(string) $key] = $value;
            }
        }

        return $variables;
    }

    /** @param (callable(): object)|null $registry */
    private function service(?callable $registry = null): DiagnosticsService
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
            $registry ?? static fn () => new class {
                public function assertValid(): void {}
            },
            static fn () => throw new LogicException('Forbidden raw syntax reached policy engine'),
            static fn () => throw new LogicException('Forbidden raw syntax reached registry'),
            $clock,
            static fn (): KnownStatistics => new KnownStatistics(),
        );
    }
}
