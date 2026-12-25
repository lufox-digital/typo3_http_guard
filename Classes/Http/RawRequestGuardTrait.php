<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Http;

use Closure;
use GuzzleHttp\Psr7\Request;
use Netresearch\HttpGuard\PolicyEngine;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\HttpGuard\PolicyRegistry;
use Netresearch\HttpGuard\TargetNormalizer;
use Netresearch\NrHttpGuard\Configuration\ConfigurationLoader;
use Psr\Http\Message\ResponseInterface;
use Throwable;
use TYPO3\CMS\Core\Http\Client\GuzzleClientFactory;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/** Preserve the Core send signature and validate strings before PSR-7 parsing. */
trait RawRequestGuardTrait
{
    private readonly ConfigurationLoader $configuration;
    private readonly RawRequestFactoryRegistration $registration;
    /** @var Closure(): PolicyEngine */
    private readonly Closure $policyEngine;
    /** @var Closure(): PolicyRegistry */
    private readonly Closure $policyRegistry;
    private readonly RequestFactory $originalFactory;
    private readonly string $clientFactoryClass;
    private readonly bool $foreignClientFactory;

    /**
     * The container passes every argument. Code that creates the factory itself passes the one
     * argument of the Core's class, as GeneralUtility::makeInstance(RequestFactory::class, $guzzleFactory)
     * does. Such an object takes the guard from the service of the container and sends with the
     * client factory that it got.
     *
     * An invalid policy refuses the requests of this object, not its construction: a service that needs it
     * would otherwise keep the diagnostic commands from starting.
     *
     * @param (Closure(): PolicyEngine)|null   $policyEngine
     * @param (Closure(): PolicyRegistry)|null $policyRegistry
     */
    public function __construct(
        GuzzleClientFactory $guzzleFactory,
        ?ConfigurationLoader $configuration = null,
        ?RawRequestFactoryRegistration $registration = null,
        ?Closure $policyEngine = null,
        ?Closure $policyRegistry = null,
        ?RequestFactory $originalFactory = null,
    ) {
        $foreign = false;
        if (!$configuration instanceof ConfigurationLoader || !$registration instanceof RawRequestFactoryRegistration || !$policyEngine instanceof Closure || !$policyRegistry instanceof Closure || !$originalFactory instanceof RequestFactory) {
            $service = GeneralUtility::getContainer()->get(RequestFactory::class);
            if (!$service instanceof self) {
                throw new PolicyException('configuration_invalid', RegistrationMessage::factory($service, self::class));
            }
            $configuration   = $service->configuration;
            $registration    = $service->registration;
            $policyEngine    = $service->policyEngine;
            $policyRegistry  = $service->policyRegistry;
            $originalFactory = new RequestFactory($guzzleFactory);
            $foreign         = !in_array($guzzleFactory::class, [GuzzleClientFactory::class, $service->clientFactoryClass], true);
        }
        if ($originalFactory::class !== RequestFactory::class) {
            throw new PolicyException('configuration_invalid', RegistrationMessage::original($originalFactory));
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
            if ($this->registration->outstanding() && $this->configuration->load()->mode !== 'enforce') {
                // Another extension sends it while TYPO3 loads the ext_localconf.php files. Once TYPO3 has booted, the handlers refuse it.
                return $this->originalFactory->request($uri, $method, $options, $context);
            }
            $this->report('deny', $error, $uri);
            throw $error;
        }
        $mode = $this->configuration->load()->mode;
        if ($mode !== 'disabled') {
            $target = TargetNormalizer::withoutFragment($uri);
            try {
                if ($this->foreignClientFactory) {
                    // Another client factory can leave out the handlers of the guard, and nothing would judge the request.
                    throw new PolicyException('configuration_invalid', RegistrationMessage::clientFactory($this->clientFactoryClass));
                }
                (new TargetNormalizer())->assertRawUri($target);
                if ($mode === 'enforce') {
                    // An extension can replace the handlers after booting. Without them nothing would judge the request.
                    MiddlewareRegistry::guardLayers();
                }
            } catch (PolicyException $error) {
                $this->report($mode === 'observe' ? 'would_deny' : 'deny', $error, $uri);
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

    /** The event names the server, unless the guard cannot read the URL. */
    private function report(string $decision, PolicyException $error, string $uri): void
    {
        $target = null;
        try {
            $url        = TargetNormalizer::withoutFragment($uri);
            $normalizer = new TargetNormalizer();
            $normalizer->assertRawUri($url);
            $target = $normalizer->named(new Request('GET', $url));
        } catch (Throwable) {
            // The refusal itself says what is wrong.
        }
        ($this->policyEngine)()->reportDiagnostic(($this->policyRegistry)()->newContext(), $decision, $error->reasonCode(), $target);
    }
}
