<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Tests\Unit\Transport;

use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Utils;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\HttpGuard\Transport\OptionSanitizer;
use Netresearch\HttpGuard\Transport\RequestEnvironmentProbe;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use stdClass;

final class OptionSanitizerContractTest extends TestCase
{
    private array $savedProxies = [];

    protected function setUp(): void
    {
        foreach (getenv(null, true) as $name => $value) {
            if (in_array(strtolower((string) $name), ['http_proxy', 'https_proxy', 'all_proxy', 'no_proxy'], true)) {
                $this->savedProxies[$name] = $value;
                putenv((string) $name);
            }
        }
    }

    protected function tearDown(): void
    {
        foreach (getenv(null, true) as $name => $value) {
            if (in_array(strtolower((string) $name), ['http_proxy', 'https_proxy', 'all_proxy', 'no_proxy'], true)) {
                putenv((string) $name);
            }
        }
        foreach ($this->savedProxies as $name => $value) {
            putenv($name . '=' . $value);
        }
    }

    #[DataProvider('validLeafOptions')]
    public function testPreservesEachAllowedLeafOption(array $input): void
    {
        $expected              = $input;
        $expected['proxy']     = '';
        $expected['protocols'] = $input['protocols'] ?? ['http', 'https'];
        self::assertSame($expected, (new OptionSanitizer())->sanitize(new Request('GET', 'https://guard.test'), $input));
    }

    public static function validLeafOptions(): iterable
    {
        yield 'defaults' => [[]];
        foreach (['timeout', 'connect_timeout'] as $name) {
            foreach ([0, 0.0, 0.125, 1, 12.5] as $value) {
                yield $name . ':' . get_debug_type($value) . ':' . $value => [[$name => $value]];
            }
        }
        foreach ([false, true, 'gzip'] as $value) {
            yield 'decoding:' . get_debug_type($value) . ':' . (string) $value => [['decode_content' => $value]];
        }
        foreach ([false, true, 0, 0.0, 0.5, 100] as $value) {
            yield 'expect:' . get_debug_type($value) . ':' . (string) $value => [['expect' => $value]];
        }
        foreach ([true, false, __FILE__] as $value) {
            yield 'verification:' . get_debug_type($value) . ':' . (string) $value => [['verify' => $value]];
        }
        foreach (['cert', 'ssl_key'] as $name) {
            yield $name . ':path' => [[$name => __FILE__]];
            yield $name . ':path-and-passphrase' => [[$name => [__FILE__, 'synthetic-passphrase']]];
        }
        foreach (['cert_type', 'ssl_key_type'] as $name) {
            foreach (['PEM', 'DER', 'P12'] as $value) {
                yield $name . ':' . $value => [[$name => $value]];
            }
        }
        foreach (['v4', 'v6'] as $value) {
            yield 'resolution:' . $value => [['force_ip_resolve' => $value]];
        }
        foreach (['eager', 'wait', 'require_eager', 'require_wait'] as $value) {
            yield 'multiplex:' . $value => [['multiplex' => $value]];
        }
        foreach ([0, 0.0, 0.25, 1000, 86_400_000] as $value) {
            yield 'delay:' . get_debug_type($value) . ':' . $value => [['delay' => $value]];
        }
        foreach ([['http'], ['https'], ['https', 'http']] as $value) {
            yield 'protocols:' . implode(',', $value) => [['protocols' => $value]];
        }
        foreach (['on_headers', 'on_stats', 'on_trailers', 'progress'] as $name) {
            yield $name . ':callable' => [
                [
                    $name => static function (): void {
                        /* Controlled callback identity. */
                    },
                ],
            ];
        }
        foreach (['request_factory', 'response_factory', 'stream_factory', 'uri_factory'] as $name) {
            yield $name . ':PSR-interface' => [[$name => new HttpFactory()]];
        }
        yield 'string sink' => [['sink' => '/synthetic/output']];
        yield 'string sink with a protocol inside' => [['sink' => '/synthetic/ftp://output']];
        yield 'PSR stream sink' => [['sink' => Utils::streamFor('synthetic body')]];
    }

    #[DataProvider('invalidOptions')]
    public function testMalformedOptionIsDeniedBeforeLeafConstruction(array $input, string $reason): void
    {
        $this->expectException(PolicyException::class);
        $this->expectExceptionMessage($reason);
        (new OptionSanitizer())->sanitize(new Request('GET', 'https://guard.test'), $input);
    }

    #[DataProvider('filesByUrl')]
    public function testAnFtpUrlInPlaceOfAFileIsRefusedWithoutAConnection(string $name, callable $value): void
    {
        $timeout = ini_set('default_socket_timeout', '1');
        $server  = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($server);
        try {
            $reason = null;
            try {
                (new OptionSanitizer())->sanitize(new Request('GET', 'https://guard.test'), [$name => $value('ftp://' . stream_socket_get_name($server, false) . '/folder/file')]);
            } catch (PolicyException $refused) {
                $reason = $refused->reasonCode();
            }
            [$read, $write, $except] = [[$server], null, null];
            self::assertSame(['option_forbidden', 0], [$reason, stream_select($read, $write, $except, 0)]);
        } finally {
            fclose($server);
            ini_set('default_socket_timeout', (string) $timeout);
        }
    }

    public static function filesByUrl(): iterable
    {
        // Guzzle keeps the sink of a request with a digest login under the last name.
        foreach (['verify', 'cert', 'ssl_key', 'sink', '__guzzle_auth_original_sink'] as $name) {
            yield $name => [$name, static fn (string $url): string => $url];
            yield $name . ' with TLS in capital letters' => [$name, static fn (string $url): string => str_replace('ftp:', 'FTPS:', $url)];
        }
        foreach (['cert', 'ssl_key'] as $name) {
            yield $name . ' with a passphrase' => [$name, static fn (string $url): array => [$url, 'x']];
        }
    }

    #[DataProvider('schemesOfOtherStreamWrappers')]
    public function testAUrlOfAnotherStreamWrapperIsRefusedWithoutACall(string $scheme): void
    {
        $wrapper = new class {
            public static int $calls = 0;

            public mixed $context;

            public function url_stat(): false
            {
                ++self::$calls;

                return false;
            }
        };
        $wrapper::$calls = 0;
        self::assertTrue(stream_wrapper_register(strtolower($scheme), $wrapper::class));
        try {
            $reason = null;
            try {
                (new OptionSanitizer())->sanitize(new Request('GET', 'https://guard.test'), ['verify' => $scheme . '://host/ca.pem']);
            } catch (PolicyException $refused) {
                $reason = $refused->reasonCode();
            }
            self::assertSame(['option_forbidden', 0], [$reason, $wrapper::$calls]);
        } finally {
            stream_wrapper_unregister(strtolower($scheme));
        }
    }

    /** For PHP a scheme has at least two characters: letters, digits, plus signs, dots and hyphens. */
    public static function schemesOfOtherStreamWrappers(): iterable
    {
        foreach (['sftp', 'SFTP', 'ssh2.sftp', 'z9', 'a+b-c'] as $scheme) {
            yield $scheme => [$scheme];
        }
    }

    #[DataProvider('pathsThatLookLikeAUrl')]
    public function testAPathThatOnlyLooksLikeAUrlStaysAFile(string $folder, bool $absolute): void
    {
        $previous = (string) getcwd();
        $root     = sys_get_temp_dir() . '/http-guard-path-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($root . '/' . $folder . '/authorities', 0o700, true));
        try {
            self::assertTrue(chdir($root));
            $path = ($absolute ? $root . '/' : '') . $folder . '//authorities';
            self::assertSame($path, (new OptionSanitizer())->sanitize(new Request('GET', 'https://guard.test'), ['verify' => $path])['verify']);
        } finally {
            chdir($previous);
            rmdir($root . '/' . $folder . '/authorities');
            rmdir($root . '/' . $folder);
            rmdir($root);
        }
    }

    public static function pathsThatLookLikeAUrl(): iterable
    {
        yield 'drive of Windows' => ['C:', false];
        yield 'folder with the name of a scheme' => ['ftp:', true];
    }

    public static function invalidOptions(): iterable
    {
        foreach (['timeout', 'connect_timeout', 'expect'] as $name) {
            foreach ([-1, -0.125, INF, -INF, NAN, '1', [], new stdClass()] as $i => $value) {
                yield $name . ':bad:' . $i => [[$name => $value], 'option_forbidden'];
            }
        }
        foreach (['synchronous', 'http_errors'] as $name) {
            foreach ([0, 'false', [], null] as $i => $value) {
                yield $name . ':bad:' . $i => [[$name => $value], 'option_forbidden'];
            }
        }
        foreach (['on_headers', 'on_stats', 'on_trailers', 'progress'] as $name) {
            yield $name . ':noncallable' => [[$name => new stdClass()], 'option_forbidden'];
        }
        foreach (['cert', 'ssl_key'] as $name) {
            foreach ([
                false,
                null,
                new stdClass(),
                [],
                [__FILE__],
                [__FILE__, 'x', 'y'],
                [0, 'x'],
                [__FILE__, 0],
                [1 => __FILE__, 2 => 'x'],
                '/nonexistent/guard-fixture',
                __FILE__ . "\0",
                [__FILE__ . "\0", 'x'],
            ] as $i => $value) {
                yield $name . ':bad:' . $i => [[$name => $value], 'option_forbidden'];
            }
        }
        foreach ([
            'cert_type',
            'ssl_key_type',
            'force_ip_resolve',
            'multiplex',
            'decode_content',
            'sink',
            'request_factory',
            'response_factory',
            'stream_factory',
            'uri_factory',
        ] as $name) {
            yield $name . ':object' => [[$name => new stdClass()], 'option_forbidden'];
        }
        foreach ([null, 0, [], new stdClass(), '/nonexistent/guard-fixture', __FILE__ . "\0"] as $i => $value) {
            yield 'verify:bad:' . $i => [['verify' => $value], 'option_forbidden'];
        }
        foreach ([true, 0, [], new stdClass()] as $i => $value) {
            yield 'cookies:bad:' . $i => [['cookies' => $value], 'option_forbidden'];
        }
        foreach ([false, [], ['ftp'], ['https', 'ftp'], [1 => 'https'], [new stdClass()], ['HTTPS'], [1]] as $i => $value) {
            yield 'protocols:bad:' . $i => [['protocols' => $value], 'option_forbidden'];
        }
        foreach (['stream', 'debug', 'idn_conversion'] as $name) {
            foreach ([true, 0, 'false', []] as $i => $value) {
                yield $name . ':bad:' . $i => [[$name => $value], 'option_forbidden'];
            }
        }
        foreach ([-1, -0.25, INF, NAN, '0', true, []] as $i => $value) {
            yield 'delay:bad:' . $i => [['delay' => $value], 'option_forbidden'];
        }
        foreach ([false, 1, [], new stdClass()] as $i => $value) {
            yield 'sink:bad:' . $i => [['sink' => $value], 'option_forbidden'];
            yield 'sink of a digest login:bad:' . $i => [['__guzzle_auth_original_sink' => $value], 'option_forbidden'];
        }
        foreach (['__redirect_count' => 5, '__guzzle_digest_retries' => 2, 'retries' => 1000] as $name => $max) {
            foreach ([-1, $max + 1, 0.0, '0'] as $i => $value) {
                yield $name . ':bad:' . $i => [[$name => $value], 'option_forbidden'];
            }
        }
        foreach ([false, 0, 'http://synthetic-proxy:8080', ['http' => 'synthetic']] as $i => $value) {
            yield 'proxy:bad:' . $i => [['proxy' => $value], 'proxy_unsupported'];
        }
        yield 'numeric option key' => [[0 => true], 'option_forbidden'];
        yield 'untrusted handler without expected identity' => [['handler' => HandlerStack::create()], 'option_forbidden'];
        yield 'explicit null handler is not absence' => [['handler' => null], 'option_forbidden'];
        foreach (['3', '3.0', 3, 3.0, 1, '1', 1.5, NAN, '', null, false, [], new stdClass()] as $i => $value) {
            yield 'version:bad:' . $i => [['version' => $value], 'option_forbidden'];
        }
        foreach ([
            true,
            'basic',
            [],
            ['user'],
            ['user', 'pass', 'basic', 'extra'],
            [0, 'pass'],
            ['user', 0],
            ['user', 'pass', 'kerberos'],
            [1 => 'user', 2 => 'pass'],
        ] as $i => $value) {
            yield 'auth:bad:' . $i => [['auth' => $value], 'option_forbidden'];
        }
    }

    #[DataProvider('validatedControls')]
    public function testValidatedHigherLevelControlsNeverReachTheLeaf(array $input): void
    {
        self::assertSame(
            ['proxy' => '', 'protocols' => ['http', 'https']],
            (new OptionSanitizer())->sanitize(new Request('GET', 'https://guard.test'), $input),
        );
    }

    public static function validatedControls(): iterable
    {
        foreach (['synchronous', 'http_errors'] as $name) {
            yield $name . ':false' => [[$name => false]];
            yield $name . ':true' => [[$name => true]];
        }
        foreach (['__redirect_count' => 5, '__guzzle_digest_retries' => 2, 'retries' => 1000] as $name => $max) {
            foreach ([0, 1, $max] as $value) {
                yield $name . ':' . $value => [[$name => $value]];
            }
        }
        foreach (['1.0', '1.1', '2', '2.0', 2, 1.0, 1.1, 2.0] as $i => $value) {
            yield 'version:' . $i => [['version' => $value]];
        }
        foreach (['', null, []] as $i => $value) {
            yield 'direct proxy:' . $i => [['proxy' => $value]];
        }
        yield 'switched off' => [['stream' => false, 'debug' => false, 'idn_conversion' => false]];
        yield 'multiplexing switched off, which every attempt with its own handler is' => [['multiplex' => 'none']];
        yield 'allowed hosts from the settings of TYPO3' => [['allowed_hosts' => ['webhook' => ['hooks.example.org']]]];
        yield 'path that Guzzle 8 keeps during a digest login' => [['__guzzle_auth_original_sink' => '/synthetic/output']];
        yield 'stream that Guzzle 8 keeps during a digest login' => [['__guzzle_auth_original_sink' => Utils::streamFor('synthetic body')]];
        yield 'cookie jar' => [['cookies' => new CookieJar()]];
        yield 'higher layer basic authentication' => [['auth' => ['synthetic-user', 'synthetic-pass', 'basic']]];
        yield 'unspecified authentication mode' => [['auth' => ['synthetic-user', 'synthetic-pass']]];
        yield 'base URI cannot reroute a resolved request' => [['base_uri' => 'https://ignored.test']];
    }

    /** A request names a version of its own, which counts when no option replaces it. */
    public function testTheVersionOfTheRequestIsCheckedAsWell(): void
    {
        self::assertSame(['proxy' => '', 'protocols' => ['http', 'https']], (new OptionSanitizer())->sanitize(new Request('GET', 'https://guard.test', version: '1.0'), []));
        $this->expectExceptionObject(new PolicyException('option_forbidden'));
        (new OptionSanitizer())->sanitize(new Request('GET', 'https://guard.test', version: '3'), []);
    }

    #[DataProvider('redirectSettings')]
    public function testRedirectSettingsRespectThePolicyLimit(mixed $settings, bool $allowed): void
    {
        if (!$allowed) {
            $this->expectException(PolicyException::class);
            $this->expectExceptionMessage('redirect_forbidden');
        }
        (new OptionSanitizer())->assertRedirects($settings);
        if ($allowed) {
            self::assertTrue($allowed);
        }
    }

    public static function redirectSettings(): iterable
    {
        yield 'disabled' => [false, true];
        yield 'default' => [true, true];
        yield 'zero limit' => [['max' => 0], true];
        yield 'exact limit' => [['max' => 5], true];
        yield 'over limit' => [['max' => 6], false];
        yield 'negative limit' => [['max' => -1], false];
        yield 'float limit' => [['max' => 0.0], false];
        yield 'string limit' => [['max' => '5'], false];
        yield 'invalid setting type' => ['true', false];
        yield 'unknown setting' => [['unknown' => false], false];
        foreach (['strict', 'referer', 'track_redirects'] as $name) {
            yield $name . ':valid' => [[$name => false], true];
            yield $name . ':invalid' => [[$name => 0], false];
        }
        yield 'redirect callback' => [
            [
                'on_redirect' => static function (): void {
                    /* Synthetic identity callback. */
                },
            ],
            true,
        ];
        yield 'invalid redirect callback' => [['on_redirect' => 0], false];
        yield 'web redirects' => [['protocols' => ['http', 'https']], true];
        yield 'non-web redirect' => [['protocols' => ['https', 'ftp']], false];
        yield 'non-list redirect protocols' => [['protocols' => [1 => 'https']], false];
    }

    public function testExpectedHandlerCannotDisappear(): void
    {
        $this->expectException(PolicyException::class);
        $this->expectExceptionMessage('option_forbidden');
        (new OptionSanitizer())->sanitize(new Request('GET', 'https://guard.test'), [], HandlerStack::create());
    }

    public function testRequiredVerificationPreservesTrueAndReadableCertificate(): void
    {
        foreach ([true, __FILE__] as $value) {
            self::assertSame(
                $value,
                (new OptionSanitizer(requireVerification: true))->sanitize(
                    new Request('GET', 'https://guard.test'),
                    ['verify' => $value],
                )['verify'],
            );
        }
    }

    public function testAResourceSinkRetainsItsIdentity(): void
    {
        $stream = fopen('php://temp', 'w+b');
        self::assertIsResource($stream);
        try {
            self::assertSame(
                $stream,
                (new OptionSanitizer())->sanitize(new Request('GET', 'https://guard.test'), ['sink' => $stream])['sink'],
            );
        } finally {
            fclose($stream);
        }
    }

    public function testAbsentRedirectsDoNotRequestTheSdkDefaultFiveHops(): void
    {
        self::assertSame(
            ['proxy' => '', 'protocols' => ['http', 'https']],
            (new OptionSanitizer(maxRedirects: 0))->sanitize(new Request('GET', 'https://guard.test')),
        );
    }

    public function testRequiredTlsVerificationDoesNotNeedAnExplicitCallerOverride(): void
    {
        self::assertSame(
            ['proxy' => '', 'protocols' => ['http', 'https']],
            (new OptionSanitizer(requireVerification: true))->sanitize(new Request('GET', 'https://guard.test')),
        );
    }

    public function testEnablingSdkDefaultRedirectsExceedsASmallerPolicyLimit(): void
    {
        $this->expectException(PolicyException::class);
        $this->expectExceptionMessage('redirect_forbidden');
        (new OptionSanitizer(maxRedirects: 4))->assertRedirects(true);
    }

    public function testProcessProxyInventoryIncludesEveryNonemptyNameWithoutValues(): void
    {
        putenv('HTTP_PROXY=synthetic-secret-one');
        putenv('https_proxy=synthetic-secret-two');
        putenv('NO_PROXY=');
        self::assertEqualsCanonicalizing(['HTTP_PROXY', 'https_proxy'], OptionSanitizer::processProxyNames());
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAVariableOfTheRequestIsNotAProxyVariableOfTheProcess(): void
    {
        require_once __DIR__ . '/Fixtures/RequestEnvironment.php';
        // PHP-FPM lists the request header "Proxy" as HTTP_PROXY, although the process has no such
        // variable. A client must not be able to have the outbound requests refused that way.
        RequestEnvironmentProbe::$requestVariables = ['HTTP_PROXY' => 'http://client.invalid:8080', 'all_proxy' => 'socks5://client.invalid:1080'];
        self::assertSame([], OptionSanitizer::processProxyNames());
        self::assertSame('', (new OptionSanitizer())->sanitize(new Request('GET', 'https://guard.test'))['proxy']);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testTheRequestListAnswersLikePhpForEveryPrefixOfHttpProxy(): void
    {
        require_once __DIR__ . '/Fixtures/RequestEnvironment.php';
        // PHP-FPM answers a lookup that is not local from the request first, except for a name that is a
        // prefix of HTTP_PROXY in any letter case; such a name is looked up in the process only.
        RequestEnvironmentProbe::$requestVariables = [
            'HTTP_PROXY'  => 'http://header.invalid:1',
            'http_proxy'  => 'http://lower.invalid:1',
            'Http'        => 'prefix',
            'HTTP_PROXYS' => 'longer',
            'ALL_PROXY'   => 'socks5://param.invalid:1',
        ];
        self::assertFalse(\Netresearch\HttpGuard\Transport\getenv('HTTP_PROXY'));
        self::assertFalse(\Netresearch\HttpGuard\Transport\getenv('http_proxy'));
        self::assertFalse(\Netresearch\HttpGuard\Transport\getenv('Http'));
        self::assertSame('longer', \Netresearch\HttpGuard\Transport\getenv('HTTP_PROXYS'));
        self::assertSame('socks5://param.invalid:1', \Netresearch\HttpGuard\Transport\getenv('ALL_PROXY'));
        foreach (array_keys(RequestEnvironmentProbe::$requestVariables) as $name) {
            self::assertFalse(\Netresearch\HttpGuard\Transport\getenv($name, true));
        }
        putenv('http_proxy=http://process.invalid:1');
        self::assertSame('http://process.invalid:1', \Netresearch\HttpGuard\Transport\getenv('http_proxy'));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAProxyVariableOfTheProcessCountsWhateverTheListSays(): void
    {
        require_once __DIR__ . '/Fixtures/RequestEnvironment.php';
        putenv('HTTPS_PROXY=http://proxy.invalid:3128');
        putenv('nO_pRoXy=localhost');
        // An empty request variable of the same name replaces the value in the list.
        RequestEnvironmentProbe::$requestVariables = ['HTTPS_PROXY' => '', 'nO_pRoXy' => ''];
        self::assertEqualsCanonicalizing(['HTTPS_PROXY', 'nO_pRoXy'], OptionSanitizer::processProxyNames());
        // The lower-case and the upper-case spelling are looked up even when the list leaves them
        // out, and every value except the empty one counts, also one PHP would read as false.
        RequestEnvironmentProbe::$requestVariables = [];
        RequestEnvironmentProbe::$unlisted         = ['HTTPS_PROXY', 'nO_pRoXy', 'all_proxy'];
        putenv('all_proxy=0');
        // Windows finds a variable under every spelling, so a proposed spelling reveals no_proxy there as well.
        $windows = PHP_OS_FAMILY === 'Windows';
        self::assertEqualsCanonicalizing($windows ? ['https_proxy', 'all_proxy', 'no_proxy'] : ['HTTPS_PROXY', 'all_proxy'], OptionSanitizer::processProxyNames());
        // Elsewhere both spellings of a name are variables of their own, and each one is named.
        putenv('https_proxy=http://lower.invalid:3128');
        self::assertEqualsCanonicalizing($windows ? ['https_proxy', 'all_proxy', 'no_proxy'] : ['HTTPS_PROXY', 'https_proxy', 'all_proxy'], OptionSanitizer::processProxyNames());
        $this->expectException(PolicyException::class);
        $this->expectExceptionMessage('proxy_unsupported');
        (new OptionSanitizer())->sanitize(new Request('GET', 'https://guard.test'));
    }

    /**
     * Windows finds a variable under every spelling of its name. Each variable is named once, as the list
     * of the process spells it, and the spellings the guard proposes besides add no name of their own.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testOnWindowsEachProxyVariableIsNamedOnce(): void
    {
        require_once __DIR__ . '/Fixtures/RequestEnvironment.php';
        // Before the first lookup of the constant in this process, which the namespace answers from now on.
        define('Netresearch\\HttpGuard\\Transport\\PHP_OS_FAMILY', 'Windows');
        RequestEnvironmentProbe::$windows = true;
        putenv('Https_Proxy=http://proxy.invalid:3128');
        putenv('NO_PROXY=localhost');
        self::assertSame(['Https_Proxy', 'NO_PROXY'], OptionSanitizer::processProxyNames());
        $this->expectException(PolicyException::class);
        $this->expectExceptionMessage('proxy_unsupported');
        (new OptionSanitizer())->sanitize(new Request('GET', 'https://guard.test'));
    }
}
