<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Http;

use Closure;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use Netresearch\HttpGuard\ClockInterface;
use Netresearch\HttpGuard\GuardConfig;
use Netresearch\HttpGuard\PolicyEngine;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\HttpGuard\PolicyRegistry;
use Netresearch\HttpGuard\Transport\BoundaryMiddleware;
use Netresearch\HttpGuard\Transport\TerminalGuardMiddleware;
use Netresearch\NrHttpGuard\Configuration\ConfigurationLoader;
use Netresearch\NrHttpGuard\Diagnostics\DiagnosticBootState;
use Netresearch\NrHttpGuard\Service\LibraryServiceFactory;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use TYPO3\CMS\Core\Http\Client\GuzzleClientFactory;

/**
 * Creates the HTTP clients of the TYPO3 Core for the container.
 *
 * A client keeps the handlers that are registered when it is created, and the container hands the same
 * one to everybody who asks for GuzzleHttp\ClientInterface or Psr\Http\Client\ClientInterface. If a
 * service needs it before the guard is registered, for example in an ext_localconf.php, every later user
 * in the same process would send without the guard. A client from this factory therefore looks up the
 * layers of the guard with each request. All other handlers are the ones that TYPO3 gives the client.
 */
final class ContainerClientFactory
{
    /** @var array<string, array{PolicyEngine, PolicyRegistry}> by the revision of the policy */
    private array $early = [];

    /**
     * @param Closure(): PolicyEngine   $policyEngine
     * @param Closure(): PolicyRegistry $policyRegistry
     */
    public function __construct(
        private readonly DiagnosticBootState $boot,
        private readonly LibraryServiceFactory $services,
        private readonly ClockInterface $clock,
        private readonly Closure $policyEngine,
        private readonly Closure $policyRegistry,
    ) {}

    public function create(GuzzleClientFactory $factory, ?string ...$arguments): ClientInterface
    {
        $client = $factory->getClient(...$arguments);
        $stack  = $client instanceof Client ? $client->getConfig('handler') : null;
        if (!$client instanceof Client || !$stack instanceof HandlerStack) {
            throw new PolicyException('configuration_invalid');
        }
        $boundary = fn (callable $next): Closure => $this->layer(0, $next);
        $terminal = fn (callable $next): Closure => $this->layer(1, $next);
        $handlers = self::setting('handler');
        $others   = is_array($handlers) ? array_diff(array_keys($handlers), [MiddlewareRegistry::BOUNDARY, MiddlewareRegistry::TERMINAL]) : [];
        $stack->remove(MiddlewareRegistry::BOUNDARY);
        $stack->remove(MiddlewareRegistry::TERMINAL);
        if ($others === []) {
            $stack->push($boundary, MiddlewareRegistry::BOUNDARY);
        } else {
            $stack->before((string) reset($others), $boundary, MiddlewareRegistry::BOUNDARY);
        }
        $stack->push($terminal, MiddlewareRegistry::TERMINAL);
        $default = $client->getConfig('allow_redirects');
        $former  = self::setting('allow_redirects');
        $stack->unshift(fn (callable $next): Closure => $this->redirects($next, $default, $former), 'nr/http-guard-redirects');

        return $client;
    }

    /**
     * @param 0|1                                                                   $position in MiddlewareRegistry::guardLayers()
     * @param callable(RequestInterface, array<array-key, mixed>): PromiseInterface $next
     *
     * @return Closure(RequestInterface, array<array-key, mixed>): PromiseInterface
     */
    private function layer(int $position, callable $next): Closure
    {
        return function (RequestInterface $request, array $options) use ($next, $position): PromiseInterface {
            try {
                $layer = $this->layers($position)[$position] ?? null;
            } catch (PolicyException $error) {
                return Create::rejectionFor($error);
            }

            return ($layer === null ? $next : $layer($next))($request, $options);
        };
    }

    /**
     * The guard adapts the redirect setting of TYPO3 to the policy when it is registered. A client that
     * exists already has the former setting, which the policy may refuse. The value false stays: sendRequest() and
     * callers that follow no redirect pass it, and it cannot be told apart from a former setting of false.
     *
     * @param callable(RequestInterface, array<array-key, mixed>): PromiseInterface $next
     *
     * @return Closure(RequestInterface, array<array-key, mixed>): PromiseInterface
     */
    private function redirects(callable $next, mixed $default, mixed $former): Closure
    {
        return static function (RequestInterface $request, array $options) use ($next, $default, $former): PromiseInterface {
            $present = self::setting('allow_redirects');
            $value   = $options['allow_redirects'] ?? null;
            if ($present !== $former && $value !== false && $value === $default) {
                $options['allow_redirects'] = $present;
            }

            return $next($request, $options);
        };
    }

    /**
     * The registered layers of the guard. Without them nothing judges the request, so enforce mode refuses it. Observe
     * mode sends it and reports once, in the first layer, what enforce mode would refuse. While TYPO3 still boots, it
     * sends without a report. The registered policy decides about the mode, whatever the configuration says later.
     *
     * @param 0|1 $position
     *
     * @return array{BoundaryMiddleware, TerminalGuardMiddleware}|null
     */
    private function layers(int $position): ?array
    {
        try {
            return MiddlewareRegistry::guardLayers();
        } catch (PolicyException $error) {
            $policy  = $this->boot->registered ? ($this->policyRegistry)()->configuration() : (new ConfigurationLoader())->load();
            $enforce = $policy->mode === 'enforce';
            if (!$enforce && ($policy->mode !== 'observe' || $position !== 0 || !DiagnosticBootState::$registeredInProcess)) {
                return null;
            }
            [$engine, $registry] = $this->boot->registered
                ? [($this->policyEngine)(), ($this->policyRegistry)()]
                : $this->early[$policy->revision] ??= $this->engine($policy);
            $engine->reportDiagnostic($registry->newContext(), $enforce ? 'deny' : 'would_deny', $error->reasonCode());

            return $enforce ? throw $error : null;
        }
    }

    /**
     * The services of the guard keep their policy and their log writers until the process ends. An early request
     * must not create them, because TYPO3 may still load an ext_localconf.php that sets one or the other.
     *
     * @return array{PolicyEngine, PolicyRegistry}
     */
    private function engine(GuardConfig $policy): array
    {
        $services = $this->services->withOwnLoggers();
        $registry = $services->registry($policy, $this->clock);

        return [
            $services->engine($services->resolver($policy, $this->clock), $registry, $this->clock, $services->reporter($policy, $this->clock)),
            $registry,
        ];
    }

    private static function setting(string $name): mixed
    {
        $configuration = $GLOBALS['TYPO3_CONF_VARS'] ?? null;
        $http          = is_array($configuration) ? $configuration['HTTP'] ?? null : null;

        return is_array($http) ? $http[$name] ?? null : null;
    }
}
