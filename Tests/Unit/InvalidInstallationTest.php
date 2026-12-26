<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Lufox\LfHttpGuard\Tests\Unit;

use Lufox\HttpGuard\PolicyException;
use Lufox\LfHttpGuard\Http\RequestFactoryCompatibility;
use Lufox\LfHttpGuard\Tests\Fixtures\ExtensionContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TYPO3\CMS\Core\Http\RequestFactory;

/**
 * What an administrator learns from the mistakes of different installations: which setting is wrong and what
 * is expected there. TYPO3 stops as before, and nothing repeats a configured value.
 */
final class InvalidInstallationTest extends TestCase
{
    private const PROFILE = [
        'origin'        => 'https://erp.internal.example:8443',
        'allowedCidrs'  => ['10.23.4.12/32'],
        'methods'       => ['GET', 'POST'],
        'redirects'     => 'none',
        'allowLoopback' => false,
        'purpose'       => 'Order reconciliation with the internal ERP',
        'owner'         => 'ERP team',
        'reviewAfter'   => '2027-06-15',
        'expiresAt'     => '2027-09-01T00:00:00Z',
    ];

    private const HOSTS = ['resolver' => ['staticHosts' => ['erp.internal.example' => ['10.23.4.12']]]];

    private const FORMER_KEY = 'nr_http_guard';

    private ?ExtensionContainer $container = null;

    protected function tearDown(): void
    {
        $this->container?->restore();
    }

    /**
     * @param array<string,mixed> $settings
     * @param list<string>        $problems
     */
    #[DataProvider('invalidPolicies')]
    public function testAnInvalidPolicyIsExplainedByEveryMeans(array $settings, array $problems): void
    {
        $message = 'The policy of HTTP Guard is invalid: ' . implode('; ', $problems)
            . ". The policy is in \$GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['lf_http_guard'], usually in config/system/additional.php.";
        $this->assertExplained($settings, $message, $problems);
    }

    /** The releases 0.1.x and 0.2.x of the extension have another name. A policy for them must not lose its effect without a word. */
    public function testAPolicyUnderTheFormerKeyIsExplainedByEveryMeans(): void
    {
        $this->assertExplained(
            ['EXTCONF' => [self::FORMER_KEY => ['schemaVersion' => 1, 'mode' => 'enforce', 'deniedCidrs' => ['203.0.113.0/24']]]],
            "HTTP Guard does not read a policy under its former name. \$GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['" . self::FORMER_KEY . "'] holds options that ['lf_http_guard'] lacks"
                . ' or sets differently: the whole policy. Store them under the new key in the file that sets them: config/system/additional.php or the ext_localconf.php of an extension.'
                . ' Remove the former key if the policy under the new key is already complete.',
            ['the whole policy must be the same under EXTCONF.lf_http_guard, or no longer under EXTCONF.' . self::FORMER_KEY],
        );
    }

    /** @param array<string,mixed> $settings */
    #[DataProvider('invalidRegistrations')]
    public function testAnInvalidRegistrationIsExplainedByEveryMeans(array $settings, string $message): void
    {
        $this->assertExplained($settings, $message, []);
    }

    /**
     * @param array<string,mixed> $settings
     * @param array<string,mixed> $warnings what the commands warn about in addition to a default installation
     * @param string|null         $refused  the HTTP setting of TYPO3 with which no request can pass
     */
    #[DataProvider('acceptedInstallations')]
    public function testAnAcceptedPolicyStartsAndHasNoProblem(array $settings, array $warnings = [], ?string $refused = null): void
    {
        $this->container = (new ExtensionContainer($settings))->boot('scheduler:run');
        $result          = $this->container->diagnostics()->configCheck();
        self::assertSame(0, $result->exitCode);
        self::assertArrayNotHasKey('message', $result->payload);
        self::assertArrayNotHasKey('problems', $result->payload);
        $expected = array_replace(
            [
                'overdueEndpointReviews'           => [],
                'overdueConnectionReviews'         => [],
                'tlsVerificationPolicyNotRequired' => true,
                'expiredEndpoints'                 => [],
                'expiredConnections'               => [],
                'expiringEndpoints'                => [],
                'expiringConnections'              => [],
                'ineffectiveEndpoints'             => [],
                'ineffectiveConnections'           => [],
                'misplacedPolicies'                => [],
            ],
            $warnings,
        );
        self::assertSame($expected, $result->payload['warnings']);
        self::assertSame(isset($settings['EXTCONF']['lf_http_guard']) ? 'EXTCONF.lf_http_guard' : 'default', $result->payload['policySource']);
        $doctor = $this->container->diagnostics()->doctor();
        self::assertSame($expected + ['refusedHttpSettings' => $refused === null ? [] : [$refused]], $doctor->payload['warnings']);
        self::assertSame($refused === null ? 0 : 3, $doctor->exitCode);
        self::assertSame($refused === null, $doctor->payload['protected']);
    }

    /** @return iterable<string,array{array<string,mixed>,list<string>}> */
    public static function invalidPolicies(): iterable
    {
        yield 'unknown-top-level' => [self::policy(['endpoint' => []]), ['endpoint is not an option (possible here: schemaVersion, mode, deniedCidrs, endpoints, connections, resolver, redirects, tls, logging)']];
        yield 'unknown-nested' => [self::policy(['logging' => ['hostmode' => 'plain']]), ['logging.hostmode is not an option (possible here: allowedSampleRate, hostMode, hostHmacKeyEnv, denyRateLimitPerMinute)']];
        yield 'unknown-in-profile' => [self::profile(['allowedCidr' => ['10.23.4.12/32']]), ['endpoints.erp-orders.allowedCidr is not an option (possible here: origin, allowedCidrs, methods, redirects, allowLoopback, purpose, owner, reviewAfter, expiresAt)']];
        yield 'statistics-key-in-policy' => [self::policy(['statisticsEnabled' => '0']), ['statisticsEnabled is not an option (possible here: schemaVersion, mode, deniedCidrs, endpoints, connections, resolver, redirects, tls, logging)']];
        yield 'missing-in-profile' => [self::policy(['endpoints' => ['erp-orders' => array_diff_key(self::PROFILE, ['owner' => 1])]]), ['endpoints.erp-orders.owner is missing and must be a text of 1 to 120 characters in UTF-8 without line breaks or other control characters']];
        foreach (['observe', 'disabled'] as $mode) {
            yield 'unknown-top-level in mode ' . $mode => [self::policy(['mode' => $mode, 'endpoint' => []]), ['endpoint is not an option (possible here: schemaVersion, mode, deniedCidrs, endpoints, connections, resolver, redirects, tls, logging)']];
        }
        yield 'type-mode-bool' => [self::policy(['mode' => true]), ['mode must be enforce, observe or disabled']];
        yield 'type-mode-typo' => [self::policy(['mode' => 'observed']), ['mode must be enforce, observe or disabled']];
        yield 'type-int-as-string' => [self::policy(['redirects' => ['max' => '3']]), ['redirects.max must be an integer from 0 to 10']];
        yield 'type-schemaVersion-string' => [self::policy(['schemaVersion' => '1']), ['schemaVersion must be the integer 1']];
        yield 'type-cidr-string' => [self::profile(['allowedCidrs' => '10.23.4.12/32']), ['endpoints.erp-orders.allowedCidrs must be a list with at least one network']];
        yield 'type-policy-string' => [['EXTCONF' => ['lf_http_guard' => 'enforce']], ['policy must be an array']];
        yield 'range-redirects' => [self::policy(['redirects' => ['max' => 11]]), ['redirects.max must be an integer from 0 to 10']];
        yield 'range-ratelimit' => [self::policy(['logging' => ['denyRateLimitPerMinute' => 0]]), ['logging.denyRateLimitPerMinute must be an integer from 1 to 10000']];
        yield 'range-cidr' => [self::profile(['allowedCidrs' => ['10.0.0.0/8']]), ['endpoints.erp-orders.allowedCidrs#1 must be /24 or narrower for IPv4 and /64 or narrower for IPv6']];
        yield 'range-date' => [self::profile(['reviewAfter' => '2027-02-30']), ['endpoints.erp-orders.reviewAfter must be null or a date such as 2027-06-30']];
        yield 'range-cidr-hostbits' => [self::profile(['allowedCidrs' => ['10.23.4.12/24']]), ['endpoints.erp-orders.allowedCidrs#1 must be a network in short notation without host bits, such as 10.23.4.0/24 or fd00:1234::/64']];
        yield 'contra-loopback' => [self::profile(['allowedCidrs' => ['127.0.0.1/32']]), ['endpoints.erp-orders.allowedCidrs#1 must not be a loopback network, except for a single address (/32 or /128) with allowLoopback set to true']];
        yield 'three mistakes' => [self::policy(['mode' => 'on', 'deniedCidrs' => ['10.0.0.0'], 'tls' => ['requireVerification' => 'yes']]), [
            'mode must be enforce, observe or disabled',
            'deniedCidrs#1 must be a network in short notation without host bits, such as 10.23.4.0/24 or fd00:1234::/64',
            'tls.requireVerification must be true or false',
        ]];
    }

    /** @return iterable<string,array{array<string,mixed>,string}> */
    public static function invalidRegistrations(): iterable
    {
        foreach (['enforce', 'observe', 'disabled'] as $mode) {
            yield 'http-handler-invalid in mode ' . $mode => [
                self::policy(['mode' => $mode]) + ['HTTP' => ['handler' => ['x' => 'not callable']]],
                "\$GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler']['x'] is not callable.",
            ];
            yield 'xclass-foreign in mode ' . $mode => [
                self::policy(['mode' => $mode]) + ['SYS' => ['Objects' => [RequestFactory::class => ['className' => 'Vendor\Foreign\RequestFactory']]]],
                "\$GLOBALS['TYPO3_CONF_VARS']['SYS']['Objects'][" . RequestFactory::class . "::class]['className'] is Vendor\Foreign\RequestFactory. It has to be "
                    . RequestFactoryCompatibility::replacementClass() . ': another extension or the configuration replaces the request factory too.',
            ];
        }
    }

    /** @return iterable<string,array{0: array<string,mixed>, 1?: array<string,mixed>, 2?: string}> */
    public static function acceptedInstallations(): iterable
    {
        yield 'ok-default' => [[]];
        yield 'ok-profile' => [self::profile()];
        yield 'missing-schemaVersion' => [['EXTCONF' => ['lf_http_guard' => ['mode' => 'enforce']]]];
        yield 'expired-profile' => [self::profile(['expiresAt' => '2026-01-01T00:00:00Z', 'reviewAfter' => null]), ['expiredEndpoints' => ['erp-orders']]];
        yield 'expiring-profile' => [self::profile(['expiresAt' => '2027-01-15T00:00:00Z', 'reviewAfter' => null]), ['expiringEndpoints' => ['erp-orders']]];
        yield 'expired-review' => [self::profile(['reviewAfter' => '2026-01-01']), ['overdueEndpointReviews' => ['erp-orders']]];
        yield 'contra-static-outside-cidr' => [
            self::profile([], ['resolver' => ['staticHosts' => ['erp.internal.example' => ['10.99.0.1']]]]),
            ['ineffectiveEndpoints' => ['endpoints.erp-orders.allowedCidrs does not contain every address that resolver.staticHosts names for the host in origin']],
        ];
        yield 'contra-denied-covers-allowed' => [
            self::profile([], ['deniedCidrs' => ['10.0.0.0/8']]),
            ['ineffectiveEndpoints' => ['endpoints.erp-orders.allowedCidrs contains only networks that deniedCidrs or HTTP Guard itself refuses']],
        ];
        yield 'contra-loopback-true-no-cidr' => [self::profile(['allowLoopback' => true])];
        yield 'contra-review-after-expiry' => [
            self::profile(['reviewAfter' => '2030-01-01']),
            ['ineffectiveEndpoints' => ['endpoints.erp-orders.reviewAfter is too late: the profile expires before the warning about the review']],
        ];
        yield 'contra-redirect-max-zero' => [self::profile(['redirects' => 'same-origin'], ['redirects' => ['max' => 0]])];
        yield 'contra-http-origin-tls' => [self::profile(['origin' => 'http://erp.internal.example:8080'], ['tls' => ['requireVerification' => true]]), ['tlsVerificationPolicyNotRequired' => false]];
        yield 'contra-metadata-cidr' => [
            self::profile(['origin' => 'http://169.254.169.254', 'allowedCidrs' => ['169.254.169.254/32']]),
            ['ineffectiveEndpoints' => ['endpoints.erp-orders.allowedCidrs contains only networks that deniedCidrs or HTTP Guard itself refuses']],
        ];
        yield 'hash-without-key' => [self::policy(['logging' => ['hostMode' => 'hash', 'hostHmacKeyEnv' => 'HTTP_GUARD_LOG_KEY_NOT_SET']])];
        $proxy = 'HTTP.proxy must be empty, because HTTP Guard supports no proxy';
        yield 'http-proxy' => [self::policy() + ['HTTP' => ['proxy' => 'http://proxy.example:3128']], [], $proxy];
        yield 'http-proxy-false' => [self::policy() + ['HTTP' => ['proxy' => false]], [], $proxy];
        yield 'http-verify-false' => [
            self::policy(['tls' => ['requireVerification' => true]]) + ['HTTP' => ['verify' => false]],
            ['tlsVerificationPolicyNotRequired' => false],
            'HTTP.verify must be true or the path of a readable file or directory with CA certificates, because tls.requireVerification of the policy is true',
        ];
        yield 'http-debug' => [self::policy() + ['HTTP' => ['debug' => true]], [], 'HTTP.debug must be false'];
        yield 'http-stream' => [self::policy() + ['HTTP' => ['stream' => true]], [], 'HTTP.stream must be false'];
        yield 'http-curl' => [self::policy() + ['HTTP' => ['curl' => [CURLOPT_INTERFACE => 'eth0']]], [], 'HTTP.curl must not be set, because HTTP Guard controls the options of cURL'];
        yield 'http-unknown-option' => [self::policy() + ['HTTP' => ['userAgent' => 'x']], [], 'HTTP.userAgent is not an option that HTTP Guard accepts'];
        yield 'http-redirects-20' => [
            self::policy() + ['HTTP' => ['allow_redirects' => ['max' => 20]]],
            [],
            'HTTP.allow_redirects.max must be an integer from 0 to 5, the limit in redirects.max of the policy',
        ];
        yield 'policy-in-EXTENSIONS' => [
            ['EXTENSIONS' => ['lf_http_guard' => ['mode' => 'observe', 'logging' => ['hostMode' => 'plain']]]],
            ['misplacedPolicies' => ['EXTENSIONS.lf_http_guard']],
        ];
        yield 'policy-also-under-the-former-key' => [
            ['EXTCONF' => self::policy()['EXTCONF'] + [self::FORMER_KEY => ['schemaVersion' => 1, 'mode' => 'enforce']]],
            ['misplacedPolicies' => ['EXTCONF.' . self::FORMER_KEY]],
        ];
        yield 'policy-key-typo' => [
            ['EXTCONF' => ['lf-http-guard' => ['schemaVersion' => 1, 'mode' => 'observe']]],
            ['misplacedPolicies' => ['EXTCONF.lf-http-guard']],
        ];
    }

    /**
     * The start of TYPO3 fails with the message, which its exception handler logs, and the diagnostic
     * commands print the same one.
     *
     * @param array<string,mixed> $settings
     * @param list<string>        $problems
     */
    private function assertExplained(array $settings, string $message, array $problems): void
    {
        $this->container = new ExtensionContainer($settings);
        try {
            $this->container->boot('scheduler:run');
            self::fail('TYPO3 has to stop with this configuration.');
        } catch (PolicyException $exception) {
            self::assertSame('configuration_invalid', $exception->reasonCode());
            self::assertSame('Outbound HTTP policy: configuration_invalid. ' . $message, $exception->getMessage());
        }
        foreach (['config-check', 'doctor', 'policy-check'] as $command) {
            $diagnostics = $this->container->boot('http-guard:' . $command)->diagnostics();
            $result      = match ($command) {
                'config-check' => $diagnostics->configCheck(),
                'doctor'       => $diagnostics->doctor(),
                'policy-check' => $diagnostics->policyCheck('https://www.example.org/'),
            };
            self::assertSame(3, $result->exitCode);
            self::assertSame('configuration_invalid', $result->payload['reasonCode']);
            self::assertSame($message, $result->payload['message']);
            self::assertSame($problems, $result->payload['problems']);
        }
        self::assertSame($message, $this->container->boot('http-guard:legacy-report')->diagnostics()->legacyReport()->payload['message']);
    }

    /**
     * @param array<string,mixed> $options
     *
     * @return array<string,mixed>
     */
    private static function policy(array $options = []): array
    {
        return ['EXTCONF' => ['lf_http_guard' => $options + ['schemaVersion' => 1, 'mode' => 'enforce']]];
    }

    /**
     * @param array<string,mixed> $fields
     * @param array<string,mixed> $options
     *
     * @return array<string,mixed>
     */
    private static function profile(array $fields = [], array $options = []): array
    {
        return self::policy($options + self::HOSTS + ['endpoints' => ['erp-orders' => $fields + self::PROFILE]]);
    }
}
