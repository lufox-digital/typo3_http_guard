<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Http;

use GuzzleHttp\Psr7\Request;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\HttpGuard\TargetNormalizer;
use Psr\Http\Message\ResponseInterface;
use Throwable;
use TYPO3\CMS\Core\Http\Client\GuzzleClientFactory;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/** @internal Preserve the Core send signature and validate strings before PSR-7 parsing. */
trait RawRequestGuardTrait
{
    private readonly ActivePolicy $policy;
    private readonly RawRequestFactoryRegistration $registration;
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
     */
    public function __construct(
        GuzzleClientFactory $guzzleFactory,
        ?ActivePolicy $policy = null,
        ?RawRequestFactoryRegistration $registration = null,
        ?RequestFactory $originalFactory = null,
    ) {
        $foreign = false;
        if (!$policy instanceof ActivePolicy || !$registration instanceof RawRequestFactoryRegistration || !$originalFactory instanceof RequestFactory) {
            $service = GeneralUtility::getContainer()->get(RequestFactory::class);
            if (!$service instanceof self) {
                throw new PolicyException('configuration_invalid', RegistrationMessage::factory($service, self::class));
            }
            $policy          = $service->policy;
            $registration    = $service->registration;
            $originalFactory = new RequestFactory($guzzleFactory);
            $foreign         = !in_array($guzzleFactory::class, [GuzzleClientFactory::class, $service->clientFactoryClass], true);
        }
        if ($originalFactory::class !== RequestFactory::class) {
            throw new PolicyException('configuration_invalid', RegistrationMessage::original($originalFactory));
        }
        $this->policy               = $policy;
        $this->registration         = $registration;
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
            $mode = $this->registration->outstanding() ? $this->policy->load()->mode : 'enforce';
            if ($mode !== 'enforce') {
                // Another extension sends it while TYPO3 loads the ext_localconf.php files. Once TYPO3 has booted, the handlers refuse and report it.
                if ($mode === 'observe' && ($this->foreignClientFactory || MiddlewareRegistry::guardIsMissing())) {
                    // No handler is there to do so.
                    $this->report('would_deny', $error, $uri);
                }

                return $this->originalFactory->request($uri, $method, $options, $context);
            }
            $this->report('deny', $error, $uri);
            throw $error;
        }
        $mode = $this->policy->load()->mode;
        if ($mode !== 'disabled') {
            $target = TargetNormalizer::withoutFragment($uri);
            try {
                $this->judge($target, $mode);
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

    /**
     * The event names the server, unless the guard cannot read the URL.
     *
     * @param 'allow'|'deny'|'would_deny'|'unverifiable' $decision
     */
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
        $this->policy->report($decision, $error, $target);
    }

    private function judge(string $uri, string $mode): void
    {
        if ($this->foreignClientFactory) {
            // Another client factory can leave out the handlers of the guard, and nothing would judge the request.
            throw new PolicyException('configuration_invalid', RegistrationMessage::clientFactory($this->clientFactoryClass));
        }
        (new TargetNormalizer())->assertRawUri($uri);
        // Before the registration, or after an extension has replaced the handlers, nothing would judge the request.
        if ($mode === 'enforce' || MiddlewareRegistry::guardIsMissing()) {
            MiddlewareRegistry::guardLayers();
        }
    }
}
