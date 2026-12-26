<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Http;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\HandlerStack;
use InvalidArgumentException;
use Netresearch\HttpGuard\Client\GuardedClientFactory;
use Netresearch\HttpGuard\Client\MiddlewarePair;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\HttpGuard\Transport\BoundaryMiddleware;
use Netresearch\HttpGuard\Transport\TerminalGuardMiddleware;
use Netresearch\NrHttpGuard\Configuration\ConfigurationLoader;
use WeakMap;
use WeakReference;

/** @internal */
final class MiddlewareRegistry
{
    public const BOUNDARY         = BoundaryMiddleware::NAME;
    public const TERMINAL         = TerminalGuardMiddleware::NAME;
    private ?MiddlewarePair $pair = null;
    /** @var WeakMap<BoundaryMiddleware, WeakReference<self>>|null what this PHP process registered, and through which object */
    private static ?WeakMap $registrations = null;

    public function __construct(
        private readonly GuardedClientFactory $globalFactory,
        private readonly \Netresearch\HttpGuard\GuardConfig $config,
        private readonly \Netresearch\NrHttpGuard\Configuration\GlobalHttpDefaults $defaults,
        private readonly RawRequestFactoryRegistration $rawFactory,
        /** What has loaded the policy; missing in a container of a former release, see RawRequestGuardTrait */
        private readonly ?ConfigurationLoader $loader = null,
    ) {}

    /**
     * TYPO3 has completed booting. It can do so again in the same process, after ext_localconf.php of
     * every extension ran once more: "typo3 setup" with the same container, the scheduler task
     * "language:update" with a second one. The handlers of the first boot are still registered then.
     */
    public function bootCompleted(): void
    {
        $pair = $this->pair ?? $this->registeredInThisProcess();
        if ($pair instanceof MiddlewarePair) {
            $this->renew($pair);
            $this->pair = $pair;

            return;
        }
        $this->register();
    }

    /**
     * The registered handlers when another container of this process registered them for the same
     * policy. Both containers then use them: new ones would make the first container refuse every request.
     */
    private function registeredInThisProcess(): ?MiddlewarePair
    {
        $handlers = self::httpConfiguration()['handler'] ?? null;
        $boundary = is_array($handlers) ? $handlers[self::BOUNDARY] ?? null : null;
        if (!$boundary instanceof BoundaryMiddleware) {
            return null;
        }
        $registry = (self::$registrations[$boundary] ?? null)?->get();

        return $registry instanceof self && $registry->config->revision === $this->config->revision ? $registry->pair : null;
    }

    /** Whether the configuration of TYPO3 still holds the policy that this object registers. */
    private function policyIsCurrent(): bool
    {
        return $this->loader?->isCurrent() ?? (new ConfigurationLoader())->load()->revision === $this->config->revision;
    }

    /**
     * Accepts only the given registration, for the policy it was made for. The other handlers are
     * judged and placed as on the first boot.
     */
    private function renew(MiddlewarePair $pair): void
    {
        $this->rawFactory->assertValid();
        $registry = self::httpConfiguration()['handler'] ?? null;
        if (!is_array($registry) || ($registry[self::BOUNDARY] ?? null) !== $pair->boundary || ($registry[self::TERMINAL] ?? null) !== $pair->terminal) {
            throw new PolicyException('configuration_invalid', RegistrationMessage::handlers($registry));
        }
        if (!$this->policyIsCurrent()) {
            throw new PolicyException('configuration_invalid', RegistrationMessage::CHANGED_POLICY);
        }
        unset($registry[self::BOUNDARY], $registry[self::TERMINAL]);
        $this->assertForeignHandlers($registry);
        $this->storeHttpConfiguration($this->defaults->apply(self::httpConfiguration(), $this->config));
        $this->storeRegistry([self::BOUNDARY => $pair->boundary] + $registry + [self::TERMINAL => $pair->terminal]);
    }

    public function register(): void
    {
        $this->rawFactory->assertValid();
        $registry = self::httpConfiguration()['handler'] ?? [];
        if ($this->pair instanceof MiddlewarePair || !is_array($registry) || array_key_exists(self::BOUNDARY, $registry) || array_key_exists(self::TERMINAL, $registry)) {
            throw new PolicyException('configuration_invalid', RegistrationMessage::handlers($registry));
        }
        if (!$this->policyIsCurrent()) {
            // The decisions would follow the policy from before the change.
            throw new PolicyException('configuration_invalid', RegistrationMessage::EARLY_POLICY);
        }
        $this->assertForeignHandlers($registry);
        $pair      = $this->createPair();
        $assertion = fn (): null => $this->assertRegistry();
        $pair->boundary->setRegistryAssertion($assertion);
        $pair->terminal->setRegistryAssertion($assertion);
        $this->pair = $pair;
        $this->storeRegistry([self::BOUNDARY => $pair->boundary] + $registry + [self::TERMINAL => $pair->terminal]);
        $this->assertValid();
        self::$registrations ??= new WeakMap();
        self::$registrations[$pair->boundary] = WeakReference::create($this);
    }

    /** @param array<array-key, mixed> $handlers */
    private function assertForeignHandlers(array $handlers): void
    {
        foreach ($handlers as $middleware) {
            if (!is_callable($middleware) || $middleware instanceof BoundaryMiddleware || $middleware instanceof TerminalGuardMiddleware) {
                throw new PolicyException('configuration_invalid', RegistrationMessage::handlers($handlers));
            }
        }
    }

    private function assertRegistry(): null
    {
        $this->assertValid();

        return null;
    }

    public function assertValid(): void
    {
        $this->rawFactory->assertValid();
        [$boundary, $terminal] = self::guardLayers();
        if (!$this->pair instanceof MiddlewarePair || $boundary !== $this->pair->boundary || $terminal !== $this->pair->terminal) {
            throw new PolicyException('configuration_invalid', RegistrationMessage::handlers(self::httpConfiguration()['handler'] ?? null));
        }
    }

    /**
     * The two registered guard layers, provided one comes first and the other one last. Whether
     * they belong to this object is not checked here: each layer asks the object that registered it
     * on every request, also when the request comes from another container of the process.
     *
     * @return array{BoundaryMiddleware, TerminalGuardMiddleware}
     */
    public static function guardLayers(): array
    {
        $registry = self::httpConfiguration()['handler'] ?? null;
        if (!is_array($registry)) {
            throw new PolicyException('configuration_invalid', RegistrationMessage::handlers($registry));
        }
        $boundary = $registry[self::BOUNDARY] ?? null;
        $terminal = $registry[self::TERMINAL] ?? null;
        if (!$boundary instanceof BoundaryMiddleware || !$terminal instanceof TerminalGuardMiddleware || array_key_first($registry) !== self::BOUNDARY || array_key_last($registry) !== self::TERMINAL) {
            throw new PolicyException('configuration_invalid', RegistrationMessage::handlers($registry));
        }
        foreach ($registry as $key => $middleware) {
            $layer = $middleware instanceof BoundaryMiddleware || $middleware instanceof TerminalGuardMiddleware;
            if (!is_callable($middleware) || $layer && $key !== self::BOUNDARY && $key !== self::TERMINAL) {
                throw new PolicyException('configuration_invalid', RegistrationMessage::handlers($registry));
            }
        }

        return [$boundary, $terminal];
    }

    /** Whether another extension has replaced the whole list: nothing judges a request then. A handler of the guard that is still there refuses it. */
    public static function guardIsMissing(): bool
    {
        $registry = self::httpConfiguration()['handler'] ?? null;
        foreach (is_array($registry) ? $registry : [] as $middleware) {
            if ($middleware instanceof BoundaryMiddleware || $middleware instanceof TerminalGuardMiddleware) {
                return false;
            }
        }

        return true;
    }

    /** Whether a client contains the handlers of the guard. A project can put a class of its own in place of the client factory of the Core. */
    public static function guards(ClientInterface $client): bool
    {
        $stack = $client instanceof Client ? $client->getConfig('handler') : null;
        if (!$stack instanceof HandlerStack) {
            return false;
        }
        $copy = clone $stack;
        try {
            foreach ([self::BOUNDARY, self::TERMINAL] as $layer) {
                $copy->before($layer, static fn (callable $next): callable => $next);
            }
        } catch (InvalidArgumentException) {
            return false;
        }

        return true;
    }

    public function binding(): MiddlewarePair
    {
        $this->assertValid();
        if (!$this->pair instanceof MiddlewarePair) {
            throw new PolicyException('configuration_invalid');
        }

        return $this->pair;
    }

    private function createPair(): MiddlewarePair
    {
        $this->storeHttpConfiguration($this->defaults->apply(self::httpConfiguration(), $this->config));

        return $this->globalFactory->middlewarePair();
    }

    /**
     * The section HTTP of TYPO3_CONF_VARS.
     *
     * @return array<string, mixed>
     */
    public static function httpConfiguration(): array
    {
        $configuration = $GLOBALS['TYPO3_CONF_VARS'] ?? null;
        if (!is_array($configuration)) {
            throw new PolicyException('configuration_invalid', RegistrationMessage::HTTP);
        }
        $http = $configuration['HTTP'] ?? null;
        if (!is_array($http)) {
            throw new PolicyException('configuration_invalid', RegistrationMessage::HTTP);
        }
        $validated = [];
        foreach ($http as $key => $value) {
            if (!is_string($key)) {
                throw new PolicyException('configuration_invalid', RegistrationMessage::HTTP);
            }
            $validated[$key] = $value;
        }

        return $validated;
    }

    /** @param array<string, mixed> $http */
    private function storeHttpConfiguration(array $http): void
    {
        $configuration = $GLOBALS['TYPO3_CONF_VARS'] ?? null;
        if (!is_array($configuration)) {
            throw new PolicyException('configuration_invalid', RegistrationMessage::HTTP);
        }
        $configuration['HTTP']      = $http;
        $GLOBALS['TYPO3_CONF_VARS'] = $configuration;
    }

    /** @param array<array-key, mixed> $registry */
    private function storeRegistry(array $registry): void
    {
        $http            = self::httpConfiguration();
        $http['handler'] = $registry;
        $this->storeHttpConfiguration($http);
    }
}
