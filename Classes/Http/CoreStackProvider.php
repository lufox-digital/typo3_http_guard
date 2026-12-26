<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Lufox\LfHttpGuard\Http;

use GuzzleHttp\HandlerStack;
use Lufox\HttpGuard\Client\ClientStackConfiguration;
use Lufox\HttpGuard\Client\ClientStackProviderInterface;
use Lufox\HttpGuard\PolicyException;
use Lufox\HttpGuard\Transport\BoundaryMiddleware;
use Lufox\HttpGuard\Transport\TerminalGuardMiddleware;
use TYPO3\CMS\Core\Http\Client\AllowedHostsMiddleware;
use TYPO3\CMS\Core\Http\Client\GuzzleClientFactory;

/** @internal */
final readonly class CoreStackProvider implements ClientStackProviderInterface
{
    public function __construct(
        private GuzzleClientFactory $coreFactory,
        private MiddlewareRegistry $registry,
        private string $context = 'lf_http_guard',
    ) {}

    public function create(BoundaryMiddleware $boundary, TerminalGuardMiddleware $terminal): ClientStackConfiguration
    {
        $registered = $this->registry->binding();
        $client     = $this->coreFactory->getClient($this->context);
        if (!$client instanceof \GuzzleHttp\Client) {
            throw new PolicyException('configuration_invalid', RegistrationMessage::client($client));
        }
        $defaults      = $client->getConfig();
        $originalStack = $defaults['handler'] ?? null;
        if (!$originalStack instanceof HandlerStack) {
            throw new PolicyException('configuration_invalid', RegistrationMessage::client($client));
        }
        $stack = clone $originalStack;
        $stack->before(MiddlewareRegistry::BOUNDARY, $boundary, MiddlewareRegistry::BOUNDARY);
        $stack->remove($registered->boundary);
        $stack->before(MiddlewareRegistry::TERMINAL, $terminal, MiddlewareRegistry::TERMINAL);
        $stack->remove($registered->terminal);
        $defaults['handler'] = $stack;

        return new ClientStackConfiguration(
            $stack,
            $defaults,
            $this->registry->assertValid(...),
            // The Core adds it for a context that the setting HTTP.allowed_hosts names.
            ['typo3_allowed_hosts' => AllowedHostsMiddleware::class],
        );
    }
}
