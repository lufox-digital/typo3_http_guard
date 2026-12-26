<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Lufox\LfHttpGuard\Tests\Fixtures;

use Lufox\HttpGuard\ConnectionClientFactoryInterface;
use Lufox\HttpGuard\EndpointClientFactoryInterface;
use Lufox\HttpGuard\PublicFetchClientInterface;
use TYPO3\CMS\Core\Http\RequestFactory;

/** A service that needs everything HTTP Guard offers, such as a listener of the event that ends the boot. */
final readonly class ServiceOfAnotherExtension
{
    public function __construct(
        public RequestFactory $requestFactory,
        public EndpointClientFactoryInterface $endpointClients,
        public PublicFetchClientInterface $publicFetch,
        public ConnectionClientFactoryInterface $connections,
    ) {}
}
