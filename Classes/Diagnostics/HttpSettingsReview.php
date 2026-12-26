<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Diagnostics;

use Closure;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Netresearch\HttpGuard\GuardConfig;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\HttpGuard\Transport\ObservedRequest;
use Netresearch\HttpGuard\Transport\OptionSanitizer;
use Netresearch\NrHttpGuard\Configuration\GlobalHttpDefaults;
use Psr\Http\Message\RequestInterface;
use Throwable;
use TYPO3\CMS\Core\Http\Client\GuzzleClientFactory;

/**
 * Finds the settings in $GLOBALS['TYPO3_CONF_VARS']['HTTP'] with which no request can pass in enforce mode.
 *
 * The Core and Guzzle create a request with the settings as they do for every request, and it ends at the same
 * check of its options as every request, without an address and without a connection. The handlers of the
 * installation do not run. A text names a setting and what is expected there, never its value.
 *
 * @internal
 */
final readonly class HttpSettingsReview
{
    private const GUZZLE = 'Guzzle';

    /** Always passes: a setting that is judged on its own is added to it. */
    private const NEUTRAL = ['verify' => true, 'proxy' => null, 'allow_redirects' => false];

    /** What an option has to be. The rules themselves are the ones of OptionSanitizer and of Guzzle. */
    private const EXPECTED = [
        'cookies'          => 'must be true, false or a cookie jar',
        'http_errors'      => 'must be true or false',
        'decode_content'   => 'must be true, false or a text',
        'verify'           => 'must be true, false or the path of a readable file or directory with CA certificates',
        'idn_conversion'   => 'must be false',
        'timeout'          => 'must be an integer or a float with the seconds, 0 or more',
        'connect_timeout'  => 'must be an integer or a float with the seconds, 0 or more',
        'synchronous'      => 'must be true or false',
        'on_headers'       => 'must be callable',
        'on_stats'         => 'must be callable',
        'on_trailers'      => 'must be callable',
        'progress'         => 'must be callable',
        'sink'             => 'must be the path of a file, a resource or a stream',
        'cert'             => 'must be the path of a readable file, or a list of this path and its password',
        'ssl_key'          => 'must be the path of a readable file, or a list of this path and its password',
        'cert_type'        => 'must be PEM, DER or P12',
        'ssl_key_type'     => 'must be PEM, DER or P12',
        'force_ip_resolve' => 'must be v4 or v6',
        'expect'           => 'must be true, false or an integer with the bytes, 0 or more',
        'stream'           => 'must be false',
        'delay'            => 'must be an integer or a float with the milliseconds, 0 or more',
        'proxy'            => 'must be empty, because HTTP Guard supports no proxy',
        'auth'             => 'must be false or a list of a user name, a password and, if needed, basic, digest or ntlm',
        'request_factory'  => 'must be a factory of PSR-17',
        'response_factory' => 'must be a factory of PSR-17',
        'stream_factory'   => 'must be a factory of PSR-17',
        'uri_factory'      => 'must be a factory of PSR-17',
        'multiplex'        => 'must be none, eager, wait, require_eager or require_wait',
        'protocols'        => 'must be a list of http and https',
        'retries'          => 'must be an integer from 0 to 1000',
        'version'          => 'must be 1.0, 1.1, 2 or 2.0',
        'base_uri'         => 'must be a URL',
        'curl'             => 'must not be set, because HTTP Guard controls the options of cURL',
        'debug'            => 'must be false',
        'headers'          => 'must be an array with the names of headers as keys and texts as values',
        'query'            => 'must be a text or an array',
        'body'             => 'must be a value that Guzzle accepts',
        'json'             => 'must be a value that Guzzle accepts',
        'form_params'      => 'must be a value that Guzzle accepts',
        'multipart'        => 'must be a value that Guzzle accepts',
    ];

    private const EXPECTED_REDIRECTS = [
        'strict'          => 'must be true or false',
        'referer'         => 'must be true or false',
        'track_redirects' => 'must be true or false',
        'on_redirect'     => 'must be callable',
        'protocols'       => 'must be a list of http and https',
    ];

    /** The part of the policy that judges options, in enforce mode. */
    private GuardConfig $rules;

    public function __construct(GuardConfig $config)
    {
        $this->rules = GuardConfig::fromArray(['redirects' => $config->data['redirects'], 'tls' => $config->data['tls']]);
    }

    /**
     * The reason for which a request is refused, if a proxy is one of the causes, and the settings to blame. Null
     * if the settings let a request pass.
     *
     * @param array<string,mixed> $http
     *
     * @return array{reasonCode: string, proxy: bool, settings: non-empty-list<string>}|null
     */
    public function refusal(array $http): ?array
    {
        // The Core turns off the verification of certificates if this setting is missing.
        $http += ['verify' => null];
        // Observe mode keeps a default where enforce mode installs one that follows fewer redirects.
        $redirects = ObservedRequest::redirectsInEnforceMode($http['allow_redirects'] ?? null);
        if ($redirects !== null) {
            $http['allow_redirects'] = $redirects;
        }
        $http   = (new GlobalHttpDefaults())->apply($http, $this->rules);
        $reason = $this->judge($http);
        if ($reason === null) {
            return null;
        }
        $settings = [];
        $proxy    = false;
        $position = 0;
        foreach ($http as $name => $value) {
            ++$position;
            if ($this->judge([$name => $value] + self::NEUTRAL) === null) {
                continue;
            }
            $proxy = $proxy || $name === 'proxy';
            if ($reason === self::GUZZLE) {
                $reason = match ($name) {
                    'proxy'           => 'proxy_unsupported',
                    'allow_redirects' => 'redirect_forbidden',
                    default           => 'option_forbidden',
                };
            }
            array_push($settings, ...($name === 'allow_redirects' ? $this->redirects($value) : [$this->name('HTTP', $name, $position) . ' ' . $this->expected($name)]));
        }

        if (!array_key_exists('proxy', $http) && $this->judge(array_diff_key(self::NEUTRAL, ['proxy' => null])) !== null) {
            $proxy      = true;
            $settings[] = 'HTTP.proxy is missing and must be empty, because Guzzle otherwise takes a proxy from the server variables';
        }

        return [
            'reasonCode' => $reason === self::GUZZLE ? 'option_forbidden' : $reason,
            'proxy'      => $proxy,
            'settings'   => $settings === [] ? ['HTTP must be a set of options that Guzzle and HTTP Guard accept together'] : $settings,
        ];
    }

    private function expected(string $name): string
    {
        if ($name === 'verify' && $this->rules->data['tls']['requireVerification']) {
            return 'must be true or the path of a readable file or directory with CA certificates, because tls.requireVerification of the policy is true';
        }

        return self::EXPECTED[$name] ?? 'is not an option that HTTP Guard accepts';
    }

    /** @return non-empty-list<string> */
    private function redirects(mixed $redirects): array
    {
        if (!is_array($redirects)) {
            return ['HTTP.allow_redirects must be true, false or an array'];
        }
        $max      = $this->rules->data['redirects']['max'];
        $limit    = ($max === 0 ? 'must be 0' : 'must be an integer from 0 to ' . $max) . ', the limit in redirects.max of the policy';
        $settings = [];
        $position = 0;
        foreach ($redirects as $name => $value) {
            ++$position;
            // Without a maximum, Guzzle adds its own, which can be above the limit.
            if ($this->judge(['allow_redirects' => [$name => $value] + ['max' => 0]] + self::NEUTRAL) !== null) {
                $settings[] = $this->name('HTTP.allow_redirects', (string) $name, $position) . ' '
                    . ($name === 'max' ? $limit : self::EXPECTED_REDIRECTS[$name] ?? 'is not an option that HTTP Guard accepts');
            }
        }

        return $settings === [] ? ['HTTP.allow_redirects.max ' . $limit] : $settings;
    }

    /** A key that is no plain name, or longer than one, could hold a value: its position stands for it, as in the policy. */
    private function name(string $path, string $name, int $position): string
    {
        return $path . (preg_match('/^[A-Za-z_][A-Za-z0-9_-]{0,29}$/D', $name) === 1 ? '.' . $name : '#' . $position);
    }

    /**
     * @param array<string,mixed> $http
     *
     * @return string|null the reason code of HTTP Guard, or "Guzzle" if it does not even create the request
     */
    private function judge(array $http): ?string
    {
        $configuration = $GLOBALS['TYPO3_CONF_VARS'];
        try {
            $GLOBALS['TYPO3_CONF_VARS'] = ['HTTP' => ['handler' => ['nr/http-guard-review' => $this->check()]] + $http] + (is_array($configuration) ? $configuration : []);
            $client                     = (new GuzzleClientFactory())->getClient();
        } catch (Throwable) {
            return self::GUZZLE;
        } finally {
            $GLOBALS['TYPO3_CONF_VARS'] = $configuration;
        }
        try {
            $client->request('GET', 'https://www.example.org/');
        } catch (Throwable $exception) {
            return $exception instanceof PolicyException ? $exception->reasonCode() : self::GUZZLE;
        }

        return null;
    }

    /**
     * The handler of the request. It never calls the next one, which would send the request.
     *
     * @return Closure(callable(RequestInterface, array<array-key,mixed>): PromiseInterface): (Closure(RequestInterface, array<array-key,mixed>): PromiseInterface)
     */
    private function check(): Closure
    {
        $sanitizer = new OptionSanitizer($this->rules->data['redirects']['max'], $this->rules->data['tls']['requireVerification']);

        return static fn (callable $next): Closure => static function (RequestInterface $request, array $options) use ($sanitizer): PromiseInterface {
            $sanitizer->assertRedirects($options['allow_redirects'] ?? false);
            $handler = $options['handler'] ?? null;
            $sanitizer->sanitize($request, $options, $handler instanceof \GuzzleHttp\HandlerStack ? $handler : null);

            return Create::promiseFor(new Response(204));
        };
    }
}
