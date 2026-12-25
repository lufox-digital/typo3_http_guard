<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);
use Lufox\HttpGuard\PolicyEngine;
use Lufox\HttpGuard\PolicyRegistry;
use Lufox\LfHttpGuard\Backend\Controller\ControlCenterController;
use Lufox\LfHttpGuard\Backend\View\ChartPresenter;
use Lufox\LfHttpGuard\Backend\View\ExportPresenter;
use Lufox\LfHttpGuard\Backend\View\Labels;
use Lufox\LfHttpGuard\Backend\View\LabelsInterface;
use Lufox\LfHttpGuard\Backend\View\Links;
use Lufox\LfHttpGuard\Backend\View\LinksInterface;
use Lufox\LfHttpGuard\Backend\View\ListPresenter;
use Lufox\LfHttpGuard\Backend\View\ModuleView;
use Lufox\LfHttpGuard\Backend\View\ModuleViewInterface;
use Lufox\LfHttpGuard\Backend\View\Presenter;
use Lufox\LfHttpGuard\Backend\View\StatePresenter;
use Lufox\LfHttpGuard\Backend\View\Tables;
use Lufox\LfHttpGuard\Backend\View\Wording;
use Lufox\LfHttpGuard\DependencyInjection\DeferredClientPass;
use Lufox\LfHttpGuard\Http\RequestFactoryCompatibility;
use Psr\Http\Message\RequestFactoryInterface;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use TYPO3\CMS\Backend\Template\ModuleTemplateFactory;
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
    $builder->addCompilerPass(new DeferredClientPass(), PassConfig::TYPE_BEFORE_REMOVING);

    // The control center needs the backend package, which this extension does not require.
    // Without it the module classes stay out of the container.
    if (class_exists(ModuleTemplateFactory::class)) {
        foreach ([
            Labels::class,
            Links::class,
            ModuleView::class,
            Wording::class,
            Tables::class,
            ListPresenter::class,
            ChartPresenter::class,
            StatePresenter::class,
            ExportPresenter::class,
            Presenter::class,
            ControlCenterController::class,
        ] as $class) {
            $services->set($class)->autowire()->autoconfigure();
        }
        $services->alias(LabelsInterface::class, Labels::class);
        $services->alias(LinksInterface::class, Links::class);
        $services->alias(ModuleViewInterface::class, ModuleView::class);
    }
};
