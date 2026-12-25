<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);
use Netresearch\HttpGuard\PolicyEngine;
use Netresearch\HttpGuard\PolicyRegistry;
use Netresearch\NrHttpGuard\DependencyInjection\ContainerClientPass;
use Netresearch\NrHttpGuard\Http\RequestFactoryCompatibility;
use Psr\Http\Message\RequestFactoryInterface;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use TYPO3\CMS\Core\Http\RequestFactory;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service_closure;

return static function (ContainerConfigurator $container, ContainerBuilder $builder): void {
    $services    = $container->services();
    $replacement = RequestFactoryCompatibility::replacementClass();
    $inner       = $replacement . '.inner';
    $services
        ->set($replacement)
        ->decorate(RequestFactory::class, $inner)
        ->autowire()
        ->autoconfigure()
        ->public()
        ->arg('$policyEngine', service_closure(PolicyEngine::class))
        ->arg('$policyRegistry', service_closure(PolicyRegistry::class))
        ->arg('$originalFactory', service($inner));
    $services->alias(RequestFactoryInterface::class, $replacement)->public();
    $builder->addCompilerPass(new ContainerClientPass(), PassConfig::TYPE_BEFORE_REMOVING);
};
