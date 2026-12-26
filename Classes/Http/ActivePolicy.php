<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Http;

use Closure;
use Netresearch\HttpGuard\ClockInterface;
use Netresearch\HttpGuard\GuardConfig;
use Netresearch\HttpGuard\PolicyEngine;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\HttpGuard\PolicyRegistry;
use Netresearch\HttpGuard\SystemClock;
use Netresearch\HttpGuard\Target;
use Netresearch\NrHttpGuard\Configuration\ConfigurationLoader;
use Netresearch\NrHttpGuard\Diagnostics\DiagnosticBootState;
use Netresearch\NrHttpGuard\Service\LibraryServiceFactory;
use TYPO3\CMS\Core\Log\LogManager;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * The policy and the decision log for the HTTP clients of TYPO3, which code can use before the guard is registered.
 *
 * The services of the guard keep their policy and their log writers until the process ends. A request that an
 * extension sends in its ext_localconf.php must not create them, because TYPO3 may still load a file that sets
 * one or the other.
 *
 * @internal
 */
final class ActivePolicy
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

    /** The container of a former release has created these services already, so no request comes too early for them. */
    public static function ofFormerContainer(PolicyEngine $engine, PolicyRegistry $registry): self
    {
        $boot             = new DiagnosticBootState();
        $boot->registered = true;

        return new self(
            $boot,
            new LibraryServiceFactory(GeneralUtility::makeInstance(LogManager::class)),
            new SystemClock(),
            static fn (): PolicyEngine => $engine,
            static fn (): PolicyRegistry => $registry,
        );
    }

    public function load(): GuardConfig
    {
        return $this->boot->registered ? ($this->policyRegistry)()->configuration() : (new ConfigurationLoader())->load();
    }

    /**
     * @param 'allow'|'deny'|'would_deny'|'unverifiable' $decision
     * @param Target|null                                $target   the server, unless nothing can name it
     */
    public function report(string $decision, PolicyException $error, ?Target $target = null): void
    {
        [$engine, $registry] = $this->boot->registered ? [($this->policyEngine)(), ($this->policyRegistry)()] : $this->early();
        $engine->reportDiagnostic($registry->newContext(), $decision, $error->reasonCode(), $target);
    }

    /** @return array{PolicyEngine, PolicyRegistry} */
    private function early(): array
    {
        $policy = $this->load();
        if (!isset($this->early[$policy->revision])) {
            $services                       = $this->services->withOwnLoggers();
            $registry                       = $services->registry($policy, $this->clock);
            $engine                         = $services->engine($services->resolver($policy, $this->clock), $registry, $this->clock, $services->reporter($policy, $this->clock));
            $this->early[$policy->revision] = [$engine, $registry];
        }

        return $this->early[$policy->revision];
    }
}
