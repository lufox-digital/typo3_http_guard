<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit;

use Netresearch\HttpGuard\DecisionReporterInterface;
use Netresearch\NrHttpGuard\Backend\Controller\ControlCenterController;
use Netresearch\NrHttpGuard\Backend\View\LabelsInterface;
use Netresearch\NrHttpGuard\Statistics\DecisionRecorder;
use Netresearch\NrHttpGuard\Statistics\RecordingDecisionReporter;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionNamedType;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;
use TYPO3\CMS\Backend\Template\ModuleTemplateFactory;

/** composer.json only suggests typo3/cms-backend: the guard must work in an installation without it. */
#[CoversNothing]
final class ServicesWithoutBackendTest extends TestCase
{
    public function testWithTheBackendPackageTheModuleIsRegistered(): void
    {
        $container = $this->services();
        self::assertTrue($container->hasDefinition(ControlCenterController::class));
        self::assertTrue($container->hasAlias(LabelsInterface::class));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testWithoutTheBackendPackageOnlyTheModuleIsMissing(): void
    {
        foreach (spl_autoload_functions() as $loader) {
            spl_autoload_unregister($loader);
            spl_autoload_register(static function (string $class) use ($loader): void {
                if (preg_match('/^(TYPO3\\\\CMS\\\\(Backend|Fluid)|TYPO3Fluid)\\\\/', $class) !== 1) {
                    $loader($class);
                }
            });
        }
        self::assertFalse(class_exists(ModuleTemplateFactory::class));

        $container = $this->services();
        self::assertFalse($container->hasDefinition(ControlCenterController::class));
        self::assertFalse($container->hasAlias(LabelsInterface::class));
        self::assertSame(RecordingDecisionReporter::class, (string) $container->getAlias(DecisionReporterInterface::class));
        self::assertTrue($container->hasDefinition(DecisionRecorder::class));

        // No service that is left needs a class of the missing packages.
        foreach ($container->getDefinitions() as $id => $definition) {
            $class = $definition->getClass() ?? $id;
            // The loader marks what the YAML file excludes as abstract.
            if ($definition->isAbstract() || !str_starts_with($class, 'Netresearch\\')) {
                continue;
            }
            self::assertTrue(class_exists($class), $class);
            foreach ((new ReflectionClass($class))->getConstructor()?->getParameters() ?? [] as $parameter) {
                $type = $parameter->getType();
                if ($type instanceof ReflectionNamedType && !$type->isBuiltin()) {
                    self::assertTrue(class_exists($type->getName()) || interface_exists($type->getName()), $class . ' needs ' . $type->getName());
                }
            }
        }
    }

    /** The definitions as TYPO3 loads them: first the PHP file, then the YAML file. */
    private function services(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $locator   = new FileLocator(dirname(__DIR__, 2) . '/Configuration');
        (new PhpFileLoader($container, $locator))->load('Services.php');
        (new YamlFileLoader($container, $locator))->load('Services.yaml');

        return $container;
    }
}
