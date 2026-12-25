<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Http;

use Netresearch\HttpGuard\PolicyEngine;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\HttpGuard\PolicyRegistry;
use Netresearch\HttpGuard\TargetNormalizer;
use Netresearch\NrHttpGuard\Configuration\ConfigurationLoader;
use Netresearch\NrHttpGuard\Diagnostics\DiagnosticBootState;
use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Core\Http\Client\GuzzleClientFactory;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/** Preserve the Core send signature and validate strings before PSR-7 parsing. */
trait RawRequestGuardTrait
{
    private readonly ConfigurationLoader $configuration;
    private readonly RawRequestFactoryRegistration $registration;
    private readonly PolicyEngine $policyEngine;
    private readonly PolicyRegistry $policyRegistry;
    private readonly RequestFactory $originalFactory;
    private readonly string $clientFactoryClass;
    private readonly bool $foreignClientFactory;

    /**
     * The container passes every argument. Code that creates the factory itself passes the one
     * argument of the Core's class, as GeneralUtility::makeInstance(RequestFactory::class, $guzzleFactory)
     * does. Such an object takes the guard from the service of the container and sends with the
     * client factory that it got.
     *
     * The arguments and their order are those of release 0.1.5. Without Composer, TYPO3 creates the
     * services with the container that it cached with that release until somebody flushes the caches.
     */
    public function __construct(
        GuzzleClientFactory $guzzleFactory,
        ?ConfigurationLoader $configuration = null,
        ?RawRequestFactoryRegistration $registration = null,
        ?PolicyEngine $policyEngine = null,
        ?PolicyRegistry $policyRegistry = null,
        ?RequestFactory $originalFactory = null,
    ) {
        $foreign = false;
        if (!$configuration instanceof ConfigurationLoader || !$registration instanceof RawRequestFactoryRegistration || !$policyEngine instanceof PolicyEngine || !$policyRegistry instanceof PolicyRegistry || !$originalFactory instanceof RequestFactory) {
            $service = GeneralUtility::getContainer()->get(RequestFactory::class);
            if (!$service instanceof self) {
                throw new PolicyException('configuration_invalid');
            }
            $configuration   = $service->configuration;
            $registration    = $service->registration;
            $policyEngine    = $service->policyEngine;
            $policyRegistry  = $service->policyRegistry;
            $originalFactory = new RequestFactory($guzzleFactory);
            $foreign         = !in_array($guzzleFactory::class, [GuzzleClientFactory::class, $service->clientFactoryClass], true);
        }
        if ($originalFactory::class !== RequestFactory::class) {
            throw new PolicyException('configuration_invalid');
        }
        $this->configuration        = $configuration;
        $this->registration         = $registration;
        $this->policyEngine         = $policyEngine;
        $this->policyRegistry       = $policyRegistry;
        $this->originalFactory      = $originalFactory;
        $this->clientFactoryClass   = $guzzleFactory::class;
        $this->foreignClientFactory = $foreign;
        parent::__construct($guzzleFactory);
    }

    /** @param array<array-key, mixed> $options */
    public function request(
        string $uri,
        string $method = 'GET',
        array $options = [],
        ?string $context = null,
    ): ResponseInterface {
        try {
            $this->registration->assertValid();
        } catch (PolicyException $error) {
            $mode = $this->configuration->load()->mode;
            if ($mode !== 'enforce' && $this->registration->outstanding()) {
                // Another extension sends it while TYPO3 loads the ext_localconf.php files. Once TYPO3 has booted, the handlers refuse it.
                if ($mode === 'observe' && DiagnosticBootState::$registeredInProcess && ($this->foreignClientFactory || MiddlewareRegistry::guardIsMissing())) {
                    // No handler is there to refuse it.
                    $this->policyEngine->reportDiagnostic($this->policyRegistry->newContext(), 'would_deny', $error->reasonCode());
                }

                return $this->originalFactory->request($uri, $method, $options, $context);
            }
            $this->policyEngine->reportDiagnostic($this->policyRegistry->newContext(), 'deny', $error->reasonCode());
            throw $error;
        }
        $mode = $this->configuration->load()->mode;
        if ($mode !== 'disabled') {
            $target = TargetNormalizer::withoutFragment($uri);
            try {
                $this->judge($target, $mode);
            } catch (PolicyException $error) {
                $this->policyEngine->reportDiagnostic(
                    $this->policyRegistry->newContext(),
                    $mode === 'observe' ? 'would_deny' : 'deny',
                    $error->reasonCode(),
                );
                if ($mode === 'enforce') {
                    throw $error;
                }
            }
            if ($mode === 'enforce') {
                $uri = $target;
            }
        }

        return $this->originalFactory->request($uri, $method, $options, $context);
    }

    private function judge(string $uri, string $mode): void
    {
        if ($this->foreignClientFactory) {
            // Another client factory can leave out the handlers of the guard, and nothing would judge the request.
            throw new PolicyException('configuration_invalid');
        }
        (new TargetNormalizer())->assertRawUri($uri);
        // An extension can replace the handlers after booting, so that nothing would judge the request.
        if ($mode === 'enforce' || DiagnosticBootState::$registeredInProcess && MiddlewareRegistry::guardIsMissing()) {
            MiddlewareRegistry::guardLayers();
        }
    }
}
