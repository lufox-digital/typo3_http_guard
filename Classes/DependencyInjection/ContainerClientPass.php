<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\DependencyInjection;

use Netresearch\NrHttpGuard\Http\ContainerClientFactory;
use Symfony\Component\DependencyInjection\Compiler\AbstractRecursivePass;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use TYPO3\CMS\Core\Http\Client\GuzzleClientFactory;

/**
 * Lets HTTP Guard create the HTTP clients that the container gets from the client factory of the TYPO3 Core.
 *
 * The pass has to run when decorations and aliases are resolved. The factory decides and not the class that the
 * definition names, because a project may name an interface there. A service that another factory creates stays as it is.
 *
 * @internal
 */
final class ContainerClientPass extends AbstractRecursivePass
{
    protected bool $skipScalars = true;

    protected function processValue(mixed $value, bool $isRoot = false): mixed
    {
        $value   = parent::processValue($value, $isRoot);
        $factory = $value instanceof Definition ? $this->factoryOfTheCore($value) : null;
        if ($factory !== null) {
            $value
                ->setFactory([new Reference(ContainerClientFactory::class), 'create'])
                ->setArguments([$factory, ...array_values($value->getArguments())]);
        }

        return $value;
    }

    private function factoryOfTheCore(Definition $client): Reference|Definition|null
    {
        $factory = $client->getFactory();
        $service = is_array($factory) ? $factory[0] : null;
        if (!$service instanceof Reference && !$service instanceof Definition) {
            return null;
        }
        // A service that nobody uses may name a factory that does not exist. Symfony removes it after this pass.
        $definition = $service instanceof Reference && $this->container?->has((string) $service) === true
            ? $this->container->findDefinition((string) $service)
            : $service;

        return $definition instanceof Definition && ltrim((string) $definition->getClass(), '\\') === GuzzleClientFactory::class ? $service : null;
    }
}
