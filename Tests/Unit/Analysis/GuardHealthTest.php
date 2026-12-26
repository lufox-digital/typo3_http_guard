<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit\Analysis;

use DateTimeImmutable;
use GuzzleHttp\ClientInterface;
use LogicException;
use Netresearch\HttpGuard\ClockInterface;
use Netresearch\NrHttpGuard\Analysis\GuardHealth;
use Netresearch\NrHttpGuard\Configuration\ConfigurationLoader;
use Netresearch\NrHttpGuard\Diagnostics\DiagnosticBootState;
use Netresearch\NrHttpGuard\Diagnostics\DiagnosticsService;
use Netresearch\NrHttpGuard\Diagnostics\LegacyConfigurationInventory;
use Netresearch\NrHttpGuard\Http\MiddlewareRegistry;
use Netresearch\NrHttpGuard\Tests\Fixtures\AdapterRuntimeFixture;
use Netresearch\NrHttpGuard\Tests\Fixtures\KnownStatistics;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;
use TYPO3\CMS\Core\Http\Client\GuzzleClientFactory;

final class GuardHealthTest extends TestCase
{
    private const UNKNOWN = [
        'available'                  => true,
        'configurationValid'         => false,
        'mode'                       => '',
        'policyRevision'             => '',
        'protected'                  => false,
        'reasonCode'                 => '',
        'cause'                      => '',
        'tlsVerificationNotRequired' => false,
        'proxyVariables'             => [],
        'refusedHttpSettings'        => [],
    ];

    private mixed $original = null;

    /** @var array<string,string> */
    private array $proxyEnvironment = [];

    protected function setUp(): void
    {
        $this->original             = $GLOBALS['TYPO3_CONF_VARS'] ?? null;
        $GLOBALS['TYPO3_CONF_VARS'] = ['HTTP' => ['verify' => true, 'handler' => self::handlers()]];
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
                'cause'                      => '',
                'tlsVerificationNotRequired' => true,
                'proxyVariables'             => [],
                'refusedHttpSettings'        => [],
            ],
            $report,
        );
        self::assertMatchesRegularExpression('/^\S+$/', $report['policyRevision']);
    }

    public function testObserveModeAndOptionalTlsVerificationAreReported(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard'] = [
            'mode' => 'observe',
            'tls'  => ['requireVerification' => false],
        ];
        $report = (new GuardHealth($this->service()))->report();
        unset($report['policyRevision']);
        self::assertSame(
            [
                'available'                  => true,
                'configurationValid'         => true,
                'mode'                       => 'observe',
                'protected'                  => false,
                'reasonCode'                 => '',
                'cause'                      => '',
                'tlsVerificationNotRequired' => true,
                'proxyVariables'             => [],
                'refusedHttpSettings'        => [],
            ],
            $report,
        );
    }

    public function testAnInvalidConfigurationIsReportedWithItsReason(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard'] = ['mode' => 'sometimes'];

        $cause = 'The policy of HTTP Guard is invalid: mode must be enforce, observe or disabled. The policy is in '
            . "\$GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard'], usually in config/system/additional.php.";
        self::assertSame(array_replace(self::UNKNOWN, ['reasonCode' => 'configuration_invalid', 'cause' => $cause]), (new GuardHealth($this->service()))->report());
    }

    /** The policy and the handlers are valid then, but nothing judges a request, or none can be sent. */
    #[DataProvider('clients')]
    public function testClientsWithoutTheGuardAreReportedWithTheirCause(array $http, string $cause, array $settings): void
    {
        foreach (['enforce', 'observe', 'disabled'] as $mode) {
            $GLOBALS['TYPO3_CONF_VARS'] = ['EXTCONF' => ['nr_http_guard' => ['mode' => $mode]], 'HTTP' => $http + ['verify' => true]];
            $report                     = (new GuardHealth($this->service()))->report();
            self::assertSame(
                [false, $mode, false, 'configuration_invalid', $settings],
                [$report['configurationValid'], $report['mode'], $report['protected'], $report['reasonCode'], $report['refusedHttpSettings']],
            );
            self::assertStringStartsWith($cause, $report['cause']);
        }
    }

    /** @return iterable<string,array{array<string,mixed>,string,list<string>}> */
    public static function clients(): iterable
    {
        // The registry of this test accepts everything, so this is what a client factory of the project leaves out.
        yield 'the clients have no handlers' => [['handler' => []], 'The service ' . GuzzleClientFactory::class . ' is of the type ' . GuzzleClientFactory::class . '. Its clients do not contain the handlers', []];
        yield 'TYPO3 can create no client' => [['handler' => ['broken' => 'no callable']], 'TYPO3 cannot create an HTTP client, so every request fails in every mode.', []];
    }

    /** @param list<string> $settings */
    #[DataProvider('modes')]
    public function testTheHttpSettingsThatBlockEveryRequestAreNamedWithoutTheirValues(string $mode, string $reason, array $settings): void
    {
        $GLOBALS['TYPO3_CONF_VARS'] = [
            'EXTCONF' => ['nr_http_guard' => ['mode' => $mode]],
            'HTTP'    => ['verify' => true, 'handler' => self::handlers(), 'debug' => '/secret/trace.log', 'allow_redirects' => ['strict' => 'secret']],
        ];
        $report = (new GuardHealth($this->service()))->report();
        self::assertSame([true, false, $reason, $settings], [$report['configurationValid'], $report['protected'], $report['reasonCode'], $report['refusedHttpSettings']]);
        self::assertStringNotContainsString('secret', json_encode($report, JSON_THROW_ON_ERROR));
    }

    /** @return iterable<string,array{string,string,list<string>}> */
    public static function modes(): iterable
    {
        $settings = ['HTTP.debug', 'HTTP.allow_redirects.strict'];
        // Guzzle 8 stops at the first wrong option. Guzzle 7 checks none, and the guard starts with the redirects.
        yield 'enforce' => ['enforce', ClientInterface::MAJOR_VERSION === 7 ? 'redirect_forbidden' : 'option_forbidden', $settings];
        yield 'observe' => ['observe', '', $settings];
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
                'message'        => 'The module has a text of its own for this.',
                'warnings'       => ['tlsVerificationPolicyNotRequired' => true, 'refusedHttpSettings' => ['HTTP.debug must be false', 'HTTP.proxy']],
                'proxy'          => ['processVariablesPresent' => ['HTTP_PROXY', 'no_proxy']],
            ],
            [
                'configurationValid'         => true,
                'mode'                       => 'enforce',
                'policyRevision'             => 'rev',
                'protected'                  => true,
                'reasonCode'                 => 'proxy_unsupported',
                'tlsVerificationNotRequired' => true,
                'proxyVariables'             => ['HTTP_PROXY', 'no_proxy'],
                'refusedHttpSettings'        => ['HTTP.debug', 'HTTP.proxy'],
            ],
        ];
        yield 'truthy values are not statements' => [
            [
                'registryValid'  => 1,
                'mode'           => ['enforce'],
                'policyRevision' => 7,
                'protected'      => 'yes',
                'reasonCode'     => null,
                'message'        => ['A handler was changed.'],
                'warnings'       => ['tlsVerificationPolicyNotRequired' => 1, 'refusedHttpSettings' => 'HTTP.debug must be false'],
                'proxy'          => ['processVariablesPresent' => 'HTTP_PROXY'],
            ],
            [],
        ];
        yield 'the cause of clients without the guard' => [
            ['registryValid' => true, 'mode' => 'observe', 'reasonCode' => 'configuration_invalid', 'message' => 'The clients leave out the guard.'],
            ['mode' => 'observe', 'reasonCode' => 'configuration_invalid', 'cause' => 'The clients leave out the guard.'],
        ];
        yield 'the cause of a changed registration' => [
            ['registryValid' => false, 'reasonCode' => 'configuration_invalid', 'message' => 'A handler was changed.', 'problems' => []],
            ['reasonCode' => 'configuration_invalid', 'cause' => 'A handler was changed.'],
        ];
        yield 'sections of the wrong type' => [['warnings' => 'tlsVerificationPolicyNotRequired', 'proxy' => true, 'registryValid' => 'true', 'protected' => 1], []];
        yield 'only texts are listed, in their order and renumbered' => [
            [
                'warnings' => ['tlsVerificationPolicyNotRequired' => false],
                'proxy'    => ['processVariablesPresent' => [3 => 'no_proxy', 'x' => 5, 1 => 'ALL_PROXY', 2 => null, 4 => ['b'], 5 => new stdClass(), 6 => true, 7 => '']],
            ],
            ['proxyVariables' => ['no_proxy', 'ALL_PROXY', '']],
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

    /** @return array<string,callable> */
    private static function handlers(): array
    {
        $layer = static fn (callable $next): callable => $next;

        return [MiddlewareRegistry::BOUNDARY => $layer, MiddlewareRegistry::TERMINAL => $layer];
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
            new GuzzleClientFactory(),
            AdapterRuntimeFixture::currentContainer(),
            static fn (): KnownStatistics => new KnownStatistics(),
        );
    }
}
