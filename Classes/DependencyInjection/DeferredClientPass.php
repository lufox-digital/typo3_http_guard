<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\DependencyInjection;

use GuzzleHttp\Client;
use Netresearch\NrHttpGuard\Http\ContainerClientCheck;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use TYPO3\CMS\Core\Http\Client\GuzzleClientFactory;

/**
 * Lets the container create an HTTP client of the TYPO3 Core with its first request.
 *
 * The client keeps the handlers that are registered when it is created, and the container hands the
 * same one to everybody who asks for GuzzleHttp\ClientInterface or Psr\Http\Client\ClientInterface. If a
 * service needed it before the guard was registered, for example in an ext_localconf.php, every later
 * user in the same process would send without the guard.
 *
 * The pass has to run when decorations and aliases are resolved. A service that another factory
 * creates stays as it is: a lazy service has to return an object of exactly the declared class.
 *
 * @internal
 */
final class DeferredClientPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        foreach ($container->getDefinitions() as $definition) {
            if ($definition->getClass() === Client::class && $this->isCreatedByTheCore($definition, $container)) {
                $definition->setLazy(true);
                $definition->setConfigurator($definition->getConfigurator() ?? [new Reference(ContainerClientCheck::class), 'assertRegistered']);
            }
        }
    }

    private function isCreatedByTheCore(Definition $client, ContainerBuilder $container): bool
    {
        $factory = $client->getFactory();
        $service = is_array($factory) ? $factory[0] : null;

        return $service instanceof Reference && $container->findDefinition((string) $service)->getClass() === GuzzleClientFactory::class;
    }
}
