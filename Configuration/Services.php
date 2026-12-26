<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);
use Netresearch\NrHttpGuard\DependencyInjection\ContainerClientPass;
use Netresearch\NrHttpGuard\Http\ContainerClientFactory;
use Netresearch\NrHttpGuard\Http\RequestFactoryCompatibility;
use Psr\Http\Message\RequestFactoryInterface;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use TYPO3\CMS\Core\Http\RequestFactory;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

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
        ->arg('$originalFactory', service($inner));
    $services->alias(RequestFactoryInterface::class, $replacement)->public();
    $builder->addCompilerPass(new ContainerClientPass(), PassConfig::TYPE_BEFORE_REMOVING);
    // The doctor command looks for this name: a container from the files of an earlier version, without the pass, does not have it.
    $services->alias('nr_http_guard.guarded_clients', ContainerClientFactory::class)->public();
};
