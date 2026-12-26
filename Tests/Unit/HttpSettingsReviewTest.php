<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit;

use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Psr7\HttpFactory;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\HttpGuard\Transport\OptionSanitizer;
use Netresearch\NrHttpGuard\Diagnostics\DiagnosticResult;
use Netresearch\NrHttpGuard\Diagnostics\DiagnosticsService;
use Netresearch\NrHttpGuard\Diagnostics\HttpSettingsReview;
use Netresearch\NrHttpGuard\Tests\Fixtures\ExtensionContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Throwable;
use TYPO3\CMS\Core\Http\RequestFactory;

/**
 * The settings in TYPO3_CONF_VARS.HTTP with which no request can pass. Each case also sends a request with
 * them. The policy denies the address of its host, so a request that has passed the check of the settings ends
 * with address_forbidden, and nothing leaves the process.
 */
final class HttpSettingsReviewTest extends TestCase
{
    private const URL = 'https://www.example.org/';

    private const NETWORK = [
        'resolver'    => ['staticHosts' => ['www.example.org' => ['198.51.100.1']]],
        'deniedCidrs' => ['198.51.100.0/24'],
    ];

    private ?ExtensionContainer $container = null;

    protected function tearDown(): void
    {
        $this->container?->restore();
        putenv('https_proxy');
    }

    /**
     * @param array<string,mixed> $http
     * @param list<string>        $refused
     * @param array<string,mixed> $policy
     */
    #[DataProvider('refusedSettings')]
    public function testDoctorNamesTheSettingsWithWhichNoRequestPasses(array $http, string $reason, array $refused, array $policy = []): void
    {
        $doctor = $this->doctor($http, $policy);
        self::assertSame($refused, $doctor->payload['warnings']['refusedHttpSettings']);
        self::assertSame($reason, $doctor->payload['reasonCode']);
        self::assertSame(3, $doctor->exitCode);
        self::assertFalse($doctor->payload['protected']);
        self::assertTrue($doctor->payload['registryValid'], 'The policy and the handlers are valid.');
        self::assertSame(
            'No request can pass with these HTTP settings of TYPO3: ' . implode('; ', $refused)
                . ". They are in \$GLOBALS['TYPO3_CONF_VARS']['HTTP'], usually in config/system/settings.php or config/system/additional.php.",
            $doctor->payload['message'],
        );
        self::assertStringNotContainsString('private', json_encode($doctor->payload, JSON_THROW_ON_ERROR), 'No configured value may appear.');
        self::assertContains($this->failure(), [$reason, 'Guzzle']);
    }

    /** @return iterable<string,array{0:array<string,mixed>,1:string,2:list<string>,3?:array<string,mixed>}> */
    public static function refusedSettings(): iterable
    {
        $path = 'must be the path of a readable file, or a list of this path and its password';
        $list = [
            'stream'           => [true, 'must be false'],
            'debug'            => [true, 'must be false'],
            'idn_conversion'   => [true, 'must be false'],
            'delay'            => [-1, 'must be an integer or a float with the milliseconds, 0 or more'],
            'timeout'          => [-1, 'must be an integer or a float with the seconds, 0 or more'],
            'connect_timeout'  => ['', 'must be an integer or a float with the seconds, 0 or more'],
            'http_errors'      => ['private', 'must be true or false'],
            'on_headers'       => ['private', 'must be callable'],
            'on_stats'         => ['private', 'must be callable'],
            'on_trailers'      => ['private', 'must be callable'],
            'progress'         => ['private', 'must be callable'],
            'verify'           => ['/private/ca.pem', 'must be true, false or the path of a readable file or directory with CA certificates'],
            'cert'             => ['/private/cert.pem', $path],
            'ssl_key'          => [['/private/key.pem', 'private-password'], $path],
            'cert_type'        => ['private', 'must be PEM, DER or P12'],
            'ssl_key_type'     => ['private', 'must be PEM, DER or P12'],
            'sink'             => [false, 'must be the path of a file, a resource or a stream'],
            'decode_content'   => [1, 'must be true, false or a text'],
            'expect'           => [-1, 'must be true, false or an integer with the bytes, 0 or more'],
            'force_ip_resolve' => ['private', 'must be v4 or v6'],
            'version'          => ['3', 'must be 1.0, 1.1, 2 or 2.0'],
            'cookies'          => ['private', 'must be true, false or a cookie jar'],
            'protocols'        => [['private'], 'must be a list of http and https'],
            'multiplex'        => ['private', 'must be none, eager, wait, require_eager or require_wait'],
            'auth'             => [['private-user', 'private-password', 'private'], 'must be false or a list of a user name, a password and, if needed, basic, digest or ntlm'],
            'curl'             => [[CURLOPT_INTERFACE => 'private'], 'must not be set, because HTTP Guard controls the options of cURL'],
            'request_factory'  => ['private', 'must be a factory of PSR-17'],
            'response_factory' => ['private', 'must be a factory of PSR-17'],
            'stream_factory'   => ['private', 'must be a factory of PSR-17'],
            'uri_factory'      => ['private', 'must be a factory of PSR-17'],
            'retries'          => [1001, 'must be an integer from 0 to 1000'],
            'headers'          => ['private', 'must be an array with the names of headers as keys and texts as values'],
            'query'            => [5, 'must be a text or an array'],
            'base_uri'         => [5, 'must be a URL'],
            'body'             => [['private'], 'must be a value that Guzzle accepts'],
            'json'             => [NAN, 'must be a value that Guzzle accepts'],
            'form_params'      => ['private', 'must be a value that Guzzle accepts'],
            'multipart'        => ['private', 'must be a value that Guzzle accepts'],
            'read_timeout'     => [5, 'is not an option that HTTP Guard accepts'],
            'crypto_method'    => [STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT, 'is not an option that HTTP Guard accepts'],
            'stream_context'   => [[], 'is not an option that HTTP Guard accepts'],
            'userAgent'        => ['private', 'is not an option that HTTP Guard accepts'],
        ];
        foreach ($list as $name => [$value, $expected]) {
            yield $name => [[$name => $value], 'option_forbidden', ['HTTP.' . $name . ' ' . $expected]];
        }
        yield 'a key that is no plain name' => [['timeout' => 5, "private\n" => 1], 'option_forbidden', ['HTTP#6 is not an option that HTTP Guard accepts']];
        yield 'a key that is longer than a name' => [
            [str_repeat('a', 30) => 1, 'private' . str_repeat('a', 24) => 1],
            'option_forbidden',
            ['HTTP.' . str_repeat('a', 30) . ' is not an option that HTTP Guard accepts', 'HTTP#6 is not an option that HTTP Guard accepts'],
        ];
        foreach (['false' => false, 'as the Install Tool stores false' => '0', 'without a value' => null, 'an unreadable file' => '/private/ca.pem'] as $name => $verify) {
            yield 'required TLS verification, ' . $name => [
                ['verify' => $verify],
                'option_forbidden',
                ['HTTP.verify must be true or the path of a readable file or directory with CA certificates, because tls.requireVerification of the policy is true'],
                ['tls' => ['requireVerification' => true]],
            ];
        }
        foreach (['a URL' => 'http://private.example:3128', 'a list' => ['https' => 'http://private.example:3128'], 'false' => false, 'true' => true] as $name => $proxy) {
            yield 'proxy as ' . $name => [['proxy' => $proxy], 'proxy_unsupported', ['HTTP.proxy must be empty, because HTTP Guard supports no proxy']];
        }
        foreach ([
            'max above the limit' => [['max' => 20], ['max must be an integer from 0 to 5, the limit in redirects.max of the policy']],
            'max as a text'       => [['max' => '3'], ['max must be an integer from 0 to 5, the limit in redirects.max of the policy']],
            'strict'              => [['max' => 3, 'strict' => 'private'], ['strict must be true or false']],
            'referer'             => [['referer' => 'private'], ['referer must be true or false']],
            'track_redirects'     => [['track_redirects' => 'private'], ['track_redirects must be true or false']],
            'on_redirect'         => [['on_redirect' => 'private'], ['on_redirect must be callable']],
            'protocols'           => [['protocols' => ['private']], ['protocols must be a list of http and https']],
            'an unknown key'      => [['maximum' => 3], ['maximum is not an option that HTTP Guard accepts']],
            'two of three'        => [['max' => 20, 'strict' => true, 'referer' => 'private'], ['max must be an integer from 0 to 5, the limit in redirects.max of the policy', 'referer must be true or false']],
        ] as $name => [$value, $refused]) {
            yield 'redirects: ' . $name => [['allow_redirects' => $value], 'redirect_forbidden', array_map(static fn (string $text): string => 'HTTP.allow_redirects.' . $text, $refused)];
        }
        yield 'redirects: neither a list nor a switch' => [['allow_redirects' => 'private'], 'redirect_forbidden', ['HTTP.allow_redirects must be true, false or an array']];
        yield 'redirects: a key that is no plain name' => [['allow_redirects' => ['strict' => true, "private\n" => 1]], 'redirect_forbidden', ['HTTP.allow_redirects#2 is not an option that HTTP Guard accepts']];
        yield 'redirects: none are permitted' => [
            ['allow_redirects' => ['strict' => false, 'max' => 3]],
            'redirect_forbidden',
            ['HTTP.allow_redirects.max must be 0, the limit in redirects.max of the policy'],
            ['redirects' => ['max' => 0]],
        ];
        yield 'redirects: Guzzle adds a max above the limit' => [
            ['allow_redirects' => ['strict' => true]],
            'redirect_forbidden',
            ['HTTP.allow_redirects.max must be an integer from 0 to 3, the limit in redirects.max of the policy'],
            ['redirects' => ['max' => 3]],
        ];
        yield 'several' => [
            ['debug' => true, 'stream' => true, 'proxy' => 'http://private.example:3128', 'timeout' => 10],
            'proxy_unsupported',
            ['HTTP.proxy must be empty, because HTTP Guard supports no proxy', 'HTTP.debug must be false', 'HTTP.stream must be false'],
        ];
        yield 'several, and a request fails at the redirects first' => [
            ['proxy' => 'http://private.example:3128', 'userAgent' => 'private', 'allow_redirects' => ['max' => 20]],
            'redirect_forbidden',
            [
                'HTTP.proxy must be empty, because HTTP Guard supports no proxy',
                'HTTP.userAgent is not an option that HTTP Guard accepts',
                'HTTP.allow_redirects.max must be an integer from 0 to 5, the limit in redirects.max of the policy',
            ],
        ];
        yield 'only together' => [
            ['form_params' => ['a' => 'private'], 'multipart' => [['name' => 'a', 'contents' => 'private']]],
            'option_forbidden',
            ['HTTP must be a set of options that Guzzle and HTTP Guard accept together'],
        ];
    }

    /**
     * @param array<string,mixed> $http
     * @param array<string,mixed> $policy
     */
    #[DataProvider('acceptedSettings')]
    public function testDoctorAcceptsWhatARequestAccepts(array $http, array $policy = []): void
    {
        $doctor = $this->doctor($http, $policy);
        self::assertSame([], $doctor->payload['warnings']['refusedHttpSettings']);
        self::assertNull($doctor->payload['reasonCode']);
        self::assertSame(0, $doctor->exitCode);
        self::assertTrue($doctor->payload['protected']);
        self::assertArrayNotHasKey('message', $doctor->payload);
        self::assertSame('address_forbidden', $this->failure());
    }

    /** @return iterable<string,array{0:array<string,mixed>,1?:array<string,mixed>}> */
    public static function acceptedSettings(): iterable
    {
        yield 'the default of the Core' => [[
            'allow_redirects' => ['max' => 5, 'strict' => false],
            'cert'            => null,
            'connect_timeout' => 10,
            'proxy'           => null,
            'ssl_key'         => null,
            'timeout'         => 0,
            'verify'          => true,
            'version'         => '1.1',
            'headers'         => ['User-Agent' => 'TYPO3'],
        ]];
        foreach ([
            'stream'           => false,
            'debug'            => false,
            'idn_conversion'   => false,
            'delay'            => 100,
            'timeout'          => 2.5,
            'connect_timeout'  => 0,
            'http_errors'      => false,
            'on_headers'       => 'strlen',
            'on_stats'         => 'strlen',
            'on_trailers'      => 'strlen',
            'progress'         => 'strlen',
            'verify'           => __FILE__,
            'cert'             => __FILE__,
            'ssl_key'          => [__FILE__, 'password'],
            'cert_type'        => 'DER',
            'ssl_key_type'     => 'P12',
            'sink'             => '/nonexistent/file',
            'decode_content'   => 'gzip',
            'expect'           => 1024,
            'force_ip_resolve' => 'v4',
            'version'          => '2.0',
            'cookies'          => true,
            'protocols'        => ['https'],
            'multiplex'        => 'eager',
            'auth'             => ['user', 'password', 'digest'],
            'retries'          => 3,
            'headers'          => ['X-Shop' => 'a'],
            'query'            => ['a' => 'b'],
            'base_uri'         => 'https://www.example.org/',
            'body'             => 'text',
            'json'             => ['a' => 'b'],
            'form_params'      => ['a' => 'b'],
            'multipart'        => [['name' => 'a', 'contents' => 'b']],
            'proxy'            => '',
            'allow_redirects'  => false,
            'allowed_hosts'    => ['webhooks' => ['*.example.org']],
        ] as $name => $value) {
            yield $name => [[$name => $value]];
        }
        yield 'verify as the Install Tool stores it' => [['verify' => '1'], ['tls' => ['requireVerification' => true]]];
        yield 'verify off without a rule of the policy' => [['verify' => false]];
        yield 'a directory with certificates' => [['verify' => __DIR__]];
        yield 'an empty list of proxies' => [['proxy' => []]];
        yield 'multiplexing switched off' => [['multiplex' => 'none']];
        yield 'factories' => [array_fill_keys(['request_factory', 'response_factory', 'stream_factory', 'uri_factory'], new HttpFactory())];
        yield 'a cookie jar' => [['cookies' => new CookieJar()]];
        yield 'an unknown option without a value' => [['userAgent' => null]];
        yield 'own redirects' => [['allow_redirects' => ['max' => 2, 'strict' => true, 'referer' => true, 'protocols' => ['https'], 'on_redirect' => 'strlen', 'track_redirects' => true]]];
        foreach ([0, 3, 5, 10] as $max) {
            foreach (['no setting' => [], 'true' => ['allow_redirects' => true], 'the default' => ['allow_redirects' => ['max' => 5, 'strict' => false]]] as $name => $http) {
                yield sprintf('redirects.max %d with %s', $max, $name) => [$http, ['redirects' => ['max' => $max]]];
            }
        }
    }

    /**
     * Enforce mode would refuse the requests that the other modes send: the warning says so before the mode
     * changes. Only a proxy ends the command with an error in every mode, as before.
     */
    public function testTheOtherModesOnlyWarn(): void
    {
        foreach (['observe', 'disabled'] as $mode) {
            foreach ([0, 3, 5] as $max) {
                $policy = ['mode' => $mode, 'redirects' => ['max' => $max]];
                $doctor = $this->doctor([], $policy);
                self::assertSame([2, null, []], [$doctor->exitCode, $doctor->payload['reasonCode'], $doctor->payload['warnings']['refusedHttpSettings']]);
                $doctor = $this->doctor(['allow_redirects' => ['max' => 5, 'strict' => false], 'debug' => true], $policy);
                self::assertSame([2, null, ['HTTP.debug must be false']], [$doctor->exitCode, $doctor->payload['reasonCode'], $doctor->payload['warnings']['refusedHttpSettings']]);
                self::assertArrayNotHasKey('message', $doctor->payload);
                $doctor = $this->doctor(['proxy' => 'http://private.example:3128'], $policy);
                self::assertSame([3, 'proxy_unsupported', ['HTTP.proxy must be empty, because HTTP Guard supports no proxy']], [$doctor->exitCode, $doctor->payload['reasonCode'], $doctor->payload['warnings']['refusedHttpSettings']]);
                self::assertStringStartsWith('No request can pass in enforce mode', $doctor->payload['message']);
                $doctor = $this->doctor(['proxy' => 'http://private.example:3128', 'allow_redirects' => ['max' => 20]], $policy);
                self::assertSame([3, 'proxy_unsupported'], [$doctor->exitCode, $doctor->payload['reasonCode']], 'The redirects stop a request before the proxy does.');
                self::assertCount(2, $doctor->payload['warnings']['refusedHttpSettings']);
            }
        }
    }

    public function testAProxyOfTheProcessIsNamedAndHidesTheSettings(): void
    {
        $this->doctor(['debug' => true]);
        putenv('https_proxy=http://private.example:3128');
        $doctor = $this->container?->diagnostics()->doctor();
        self::assertNotNull($doctor);
        self::assertSame(3, $doctor->exitCode);
        self::assertSame('proxy_unsupported', $doctor->payload['reasonCode']);
        self::assertNull($doctor->payload['warnings']['refusedHttpSettings'], 'Every setting would be refused here.');
        self::assertSame(
            'The environment of this process names a proxy in https_proxy, and HTTP Guard supports no proxy. The HTTP settings of TYPO3 are only checked without it.',
            $doctor->payload['message'],
        );
        self::assertStringNotContainsString('private', json_encode($doctor->payload, JSON_THROW_ON_ERROR));
    }

    /** The Core has an empty setting for the proxy, which keeps Guzzle from looking for another one. */
    public function testAMissingProxySettingIsNamedWhenGuzzleFindsAProxy(): void
    {
        $server  = $_SERVER;
        $missing = ['HTTP.proxy is missing and must be empty, because Guzzle otherwise takes a proxy from the server variables'];
        foreach ([[true, 'enforce', [], 0], [false, 'enforce', $missing, 3], [false, 'observe', $missing, 3], [false, 'disabled', $missing, 3]] as [$setting, $mode, $refused, $exitCode]) {
            $_SERVER['HTTPS_PROXY'] = 'http://private.example:3128';
            try {
                $this->container?->restore();
                $this->container = new ExtensionContainer(['EXTCONF' => ['nr_http_guard' => ['mode' => $mode] + self::NETWORK]]);
                if (!$setting) {
                    unset($GLOBALS['TYPO3_CONF_VARS']['HTTP']['proxy']);
                }
                $doctor = $this->container->boot('http-guard:doctor')->diagnostics()->doctor();
                self::assertSame($exitCode, $doctor->exitCode);
                self::assertSame($refused, $doctor->payload['warnings']['refusedHttpSettings']);
                self::assertSame($setting ? null : 'proxy_unsupported', $doctor->payload['reasonCode']);
                self::assertStringNotContainsString('private', json_encode($doctor->payload, JSON_THROW_ON_ERROR));
                if ($mode === 'enforce') {
                    self::assertSame($setting ? 'address_forbidden' : 'proxy_unsupported', $this->failure());
                }
            } finally {
                $_SERVER = $server;
            }
        }
    }

    public function testAMissingProxySettingIsNotToBlameWithoutAProxy(): void
    {
        $this->container = new ExtensionContainer(['EXTCONF' => ['nr_http_guard' => self::NETWORK], 'HTTP' => ['debug' => true]]);
        unset($GLOBALS['TYPO3_CONF_VARS']['HTTP']['proxy']);
        $payload = $this->container->boot('http-guard:doctor')->diagnostics()->doctor()->payload;
        self::assertSame(['HTTP.debug must be false'], $payload['warnings']['refusedHttpSettings']);
    }

    /** The Core turns off the verification of certificates without this setting, which the policy forbids here. */
    public function testAMissingSettingForCertificatesIsNamed(): void
    {
        $this->container = new ExtensionContainer(['EXTCONF' => ['nr_http_guard' => ['tls' => ['requireVerification' => true]] + self::NETWORK]]);
        unset($GLOBALS['TYPO3_CONF_VARS']['HTTP']['verify']);
        $payload = $this->container->boot('http-guard:doctor')->diagnostics()->doctor()->payload;
        self::assertSame(
            ['HTTP.verify must be true or the path of a readable file or directory with CA certificates, because tls.requireVerification of the policy is true'],
            $payload['warnings']['refusedHttpSettings'],
        );
        self::assertSame('option_forbidden', $payload['reasonCode']);
    }

    /** The check must not run a handler, which could send something, and leaves the configuration as it was. */
    public function testNoHandlerRunsAndNothingChanges(): void
    {
        $calls  = 0;
        $doctor = $this->doctor(['debug' => true, 'handler' => ['project/counter' => static function (callable $next) use (&$calls): callable {
            ++$calls;

            return $next;
        }]]);
        self::assertSame(['HTTP.debug must be false'], $doctor->payload['warnings']['refusedHttpSettings']);
        self::assertSame(0, $calls);
        self::assertSame([], $this->container?->events);
        // The Core cannot even create a client with the second setting.
        foreach (['debug' => true, 'base_uri' => 5] as $name => $value) {
            $diagnostics = $this->diagnostics([$name => $value]);
            $before      = $GLOBALS['TYPO3_CONF_VARS'];
            self::assertStringStartsWith('HTTP.' . $name . ' must be ', $diagnostics->doctor()->payload['warnings']['refusedHttpSettings'][0]);
            self::assertSame($before, $GLOBALS['TYPO3_CONF_VARS']);
        }
    }

    /** A new option of the check needs a text here, and one that is gone has to go here too. */
    public function testEveryOptionOfTheCheckHasAText(): void
    {
        $known = (new ReflectionClass(OptionSanitizer::class))->getConstant('KNOWN');
        $texts = (new ReflectionClass(HttpSettingsReview::class))->getConstant('EXPECTED');
        self::assertIsArray($known);
        self::assertIsArray($texts);
        // The Core and Guzzle set or remove these themselves, and the texts on redirects are separate.
        $other = ['handler', 'allowed_hosts', '__redirect_count', '__guzzle_digest_retries', '__guzzle_auth_original_sink', 'allow_redirects'];
        self::assertSame([], array_values(array_diff($known, array_keys($texts), $other)));
        self::assertSame(['headers', 'query', 'body', 'json', 'form_params', 'multipart'], array_values(array_diff(array_keys($texts), $known)), 'Guzzle has used these before the check.');
        foreach (array_keys($texts) as $name) {
            self::assertArrayHasKey($name, iterator_to_array(self::refusedSettings()) + ['synchronous' => true, 'proxy' => true]);
        }
    }

    /**
     * @param array<string,mixed> $http
     * @param array<string,mixed> $policy
     */
    private function doctor(array $http, array $policy = []): DiagnosticResult
    {
        return $this->diagnostics($http, $policy)->doctor();
    }

    /**
     * @param array<string,mixed> $http
     * @param array<string,mixed> $policy
     */
    private function diagnostics(array $http, array $policy = []): DiagnosticsService
    {
        $this->container?->restore();
        $this->container = (new ExtensionContainer(['EXTCONF' => ['nr_http_guard' => $policy + self::NETWORK], 'HTTP' => $http]))->boot('http-guard:doctor');

        return $this->container->diagnostics();
    }

    /** What stops a request that the Core sends with these settings. */
    private function failure(): string
    {
        $factory = $this->container?->services->get(RequestFactory::class);
        self::assertInstanceOf(RequestFactory::class, $factory);
        try {
            $factory->request(self::URL);
        } catch (PolicyException $exception) {
            return $exception->reasonCode();
        } catch (Throwable) {
            return 'Guzzle';
        }

        return 'nothing';
    }
}
