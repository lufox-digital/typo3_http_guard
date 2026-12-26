<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);
use Netresearch\NrHttpGuard\Backend\Controller\ControlCenterController;
use Netresearch\NrHttpGuard\Backend\View\ChartPresenter;
use Netresearch\NrHttpGuard\Backend\View\ExportPresenter;
use Netresearch\NrHttpGuard\Backend\View\HeaderButtons;
use Netresearch\NrHttpGuard\Backend\View\Labels;
use Netresearch\NrHttpGuard\Backend\View\LabelsInterface;
use Netresearch\NrHttpGuard\Backend\View\Links;
use Netresearch\NrHttpGuard\Backend\View\LinksInterface;
use Netresearch\NrHttpGuard\Backend\View\ListPresenter;
use Netresearch\NrHttpGuard\Backend\View\ModuleView;
use Netresearch\NrHttpGuard\Backend\View\ModuleViewInterface;
use Netresearch\NrHttpGuard\Backend\View\Presenter;
use Netresearch\NrHttpGuard\Backend\View\StatePresenter;
use Netresearch\NrHttpGuard\Backend\View\Tables;
use Netresearch\NrHttpGuard\Backend\View\Wording;
use Netresearch\NrHttpGuard\DependencyInjection\ContainerClientPass;
use Netresearch\NrHttpGuard\Http\ContainerClientFactory;
use Netresearch\NrHttpGuard\Http\RequestFactoryCompatibility;
use Psr\Http\Message\RequestFactoryInterface;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use TYPO3\CMS\Backend\Template\ModuleTemplateFactory;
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

    // The control center needs the backend package, which this extension does not require.
    // Without it the module classes stay out of the container.
    if (class_exists(ModuleTemplateFactory::class)) {
        foreach ([
            Labels::class,
            Links::class,
            HeaderButtons::class,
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
