<?php

/*
 * SPDX-License-Identifier: MIT
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Client;

use Closure;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use Netresearch\HttpGuard\EndpointClientFactoryInterface;
use Netresearch\HttpGuard\GuardConfig;
use Netresearch\HttpGuard\PolicyEngine;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\HttpGuard\PolicyRegistry;
use Netresearch\HttpGuard\PublicFetchClientInterface;
use Netresearch\HttpGuard\Transport\BoundaryMiddleware;
use Netresearch\HttpGuard\Transport\GuardedTransferFactory;
use Netresearch\HttpGuard\Transport\InvocationRegistry;
use Netresearch\HttpGuard\Transport\TerminalGuardMiddleware;
use Netresearch\HttpGuard\Transport\TransferDriver;
use Psr\Http\Client\ClientInterface;
use ReflectionFunction;
use ReflectionProperty;

/** @internal */
final readonly class GuardedClientFactory implements EndpointClientFactoryInterface
{
    public function __construct(
        private PolicyEngine $engine,
        private GuardConfig $config,
        private PolicyRegistry $registry,
        private ?ClientStackProviderInterface $stackProvider = null,
    ) {
        if ($registry->configuration() !== $config) {
            throw new PolicyException('configuration_invalid');
        }
    }

    public function middlewarePair(?string $endpointId = null, bool $publicFetch = false): MiddlewarePair
    {
        $context     = $this->registry->newContext($endpointId);
        $driver      = new TransferDriver();
        $invocations = new InvocationRegistry();
        $boundary    = new BoundaryMiddleware($this->engine, $this->config, $this->registry, $context, $invocations, $publicFetch);
        $terminal    = new TerminalGuardMiddleware(
            $this->engine,
            $this->config,
            $context,
            $invocations,
            new GuardedTransferFactory($this->engine, $context, $driver),
        );

        return new MiddlewarePair($boundary, $terminal, $driver, $context);
    }

    /** @param array<string,mixed> $defaultOptions */
    public function createTransport(array $defaultOptions = [], ?string $endpointId = null): GuardedClientBinding
    {
        return $this->build($defaultOptions, $endpointId, false);
    }

    public function forEndpoint(string $configuredEndpointId): ClientInterface
    {
        return new Psr18Client($this->createTransport([], $configuredEndpointId));
    }

    public function publicFetch(): PublicFetchClientInterface
    {
        return new PublicFetchClient($this->build([], null, true), $this->config->data['redirects']['max']);
    }

    /** @param array<string,mixed> $options */
    private function build(array $options, ?string $endpointId, bool $publicFetch): GuardedClientBinding
    {
        foreach ([
            'handler',
            'transport_sharing',
            'curl',
            'curl_multi',
            'stream_context',
            'nr_http_guard_context',
            'nr_http_guard_grant',
            'nr_http_guard_envelope',
            'nr_http_guard_invocation',
            '_curl_retries',
        ] as $key) {
            if (array_key_exists($key, $options) && $this->config->mode === 'enforce') {
                throw new PolicyException('option_forbidden');
            }
        }
        $pair     = $this->middlewarePair($endpointId, $publicFetch);
        $provider = ($this->stackProvider ?? new DefaultStackProvider())->create($pair->boundary, $pair->terminal);
        $entries  = self::stackEntries($provider->stack);
        self::assertPosition($entries, $pair, $provider->outerMiddleware);
        $assertion = static function () use ($provider, $pair, $entries): void {
            ($provider->registryAssertion ?? static function (): void {})();
            if (self::stackEntries($provider->stack) !== $entries) {
                throw new PolicyException('configuration_invalid', 'The handlers of the client have changed since HTTP Guard created it.');
            }
            self::assertPosition($entries, $pair, $provider->outerMiddleware);
        };
        $pair->boundary->setRegistryAssertion($assertion);
        $pair->terminal->setRegistryAssertion($assertion);
        $profile  = $this->config->mode === 'enforce' ? $this->registry->validateContext($pair->context) : null;
        $defaults = $provider->defaultOptions;
        unset($defaults['handler'], $defaults['allowed_hosts']);
        if ($publicFetch) {
            foreach ([
                'auth',
                'cookies',
                'cert',
                'ssl_key',
                'cert_type',
                'ssl_key_type',
                'headers',
                'body',
                'json',
                'form_params',
                'multipart',
                'query',
                'base_uri',
                'sink',
            ] as $key) {
                unset($defaults[$key]);
            }
            $defaults['cookies'] = false;
            $defaults['headers'] = [];
        }
        if ($this->config->mode === 'enforce' && !array_key_exists('allow_redirects', $defaults)) {
            $defaults['allow_redirects'] = $profile instanceof \Netresearch\HttpGuard\EndpointProfile && $profile->redirects === 'none' ? false : ['max' => $this->config->data['redirects']['max'], 'strict' => false, 'protocols' => ['http', 'https']];
        }
        if ($this->config->mode === 'observe' && !array_key_exists('allow_redirects', $defaults)) {
            $max = $endpointId !== null && $this->config->data['endpoints'][$endpointId]['redirects'] === 'none' ? 0 : $this->config->data['redirects']['max'];
            if ($max < 5) {
                // Observe mode keeps following as Guzzle does by default, where enforce mode follows fewer redirects.
                $defaults['allow_redirects'] = \Netresearch\HttpGuard\Transport\ObservedRequest::markDefaultRedirects($max);
            }
        }
        if ($this->config->mode === 'enforce') {
            $defaults['idn_conversion'] = false;
        }
        $config            = array_replace($defaults, $options);
        $config['handler'] = $provider->stack;

        return new GuardedClientBinding(new Client($config), $pair->driver, $pair->context);
    }

    /**
     * @param HandlerStack<covariant callable(\Psr\Http\Message\RequestInterface, array<array-key,mixed>): \GuzzleHttp\Promise\PromiseInterface> $stack
     *
     * @return list<array{callable(mixed...):mixed,string|null}>
     */
    private static function stackEntries(HandlerStack $stack): array
    {
        // Guzzle has no public way to read the entries. RuntimeSupport checks that this one works.
        $entries    = (new ReflectionProperty(HandlerStack::class, 'stack'))->getValue($stack);
        $unreadable = 'HTTP Guard cannot read the handlers of the client: their list does not have the form that Guzzle gives it.';
        if (!is_array($entries) || !array_is_list($entries)) {
            throw new PolicyException('configuration_invalid', $unreadable);
        }
        $inventory = [];
        foreach ($entries as $entry) {
            if (!is_array($entry) || !array_is_list($entry) || count($entry) !== 2 || !is_callable($entry[0]) || $entry[1] !== null && !is_string($entry[1])) {
                throw new PolicyException('configuration_invalid', $unreadable);
            }
            $inventory[] = [$entry[0], $entry[1]];
        }

        return $inventory;
    }

    /**
     * @param list<array{callable(mixed...):mixed,string|null}> $entries
     * @param array<string,class-string>                        $outerMiddleware
     */
    private static function assertPosition(array $entries, MiddlewarePair $pair, array $outerMiddleware): void
    {
        $boundaries    = 0;
        $terminals     = 0;
        $boundaryIndex = null;
        $terminalIndex = null;
        foreach ($entries as $index => $entry) {
            if ($entry[0] instanceof BoundaryMiddleware) {
                ++$boundaries;
                if ($entry[0] === $pair->boundary) {
                    $boundaryIndex = $index;
                }
            }
            if ($entry[0] instanceof TerminalGuardMiddleware) {
                ++$terminals;
                if ($entry[0] === $pair->terminal) {
                    $terminalIndex = $index;
                }
            }
        }
        if ($boundaries !== 1 || $terminals !== 1 || $boundaryIndex === null || $terminalIndex !== array_key_last($entries) || $boundaryIndex >= $terminalIndex) {
            throw self::misplaced($entries);
        }
        $defaults = self::defaultEntries();
        $prefix   = array_slice($entries, 0, $boundaryIndex);
        // One middleware that the provider named stays before our boundary. Its own rules apply as well.
        if (count($prefix) === count($defaults) + 1) {
            [$middleware, $name] = array_pop($prefix);
            if (!is_object($middleware) || ($outerMiddleware[$name ?? ''] ?? null) !== $middleware::class) {
                throw self::misplaced($entries);
            }
        }
        if (count($prefix) !== count($defaults)) {
            throw self::misplaced($entries);
        }
        foreach ($defaults as $index => $expected) {
            $actual = $prefix[$index];
            if ($actual[1] !== $expected[1] || !$actual[0] instanceof Closure || !$expected[0] instanceof Closure) {
                throw self::misplaced($entries);
            }
            $a = new ReflectionFunction($actual[0]);
            $b = new ReflectionFunction($expected[0]);
            if ([$a->getFileName(), $a->getStartLine(), $a->getEndLine()] !== [$b->getFileName(), $b->getStartLine(), $b->getEndLine()]) {
                throw self::misplaced($entries);
            }
        }
    }

    /** @return list<array{callable(mixed...):mixed,string|null}> */
    private static function defaultEntries(): array
    {
        return self::stackEntries(
            HandlerStack::create(
                static function (): never {
                    throw new PolicyException('configuration_invalid');
                },
            ),
        );
    }

    /** @param list<array{callable(mixed...):mixed,string|null}> $entries */
    private static function misplaced(array $entries): PolicyException
    {
        return new PolicyException(
            'configuration_invalid',
            'The handlers of the client have to be the default ones of Guzzle (' . self::names(self::defaultEntries())
                . '), the first one of HTTP Guard, any others and the last one of HTTP Guard. They are: ' . self::names($entries) . '.',
        );
    }

    /** @param list<array{callable(mixed...):mixed,string|null}> $entries */
    private static function names(array $entries): string
    {
        $names = [];
        foreach ($entries as [, $name]) {
            // A name that is not plain could hold a value.
            $names[] = $name !== null && preg_match('~^[A-Za-z0-9][A-Za-z0-9_./\\\\-]{0,99}$~D', $name) === 1 ? $name : '?';
        }

        return implode(', ', $names);
    }
}
