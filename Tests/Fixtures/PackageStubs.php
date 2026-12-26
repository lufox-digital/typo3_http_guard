<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Fixtures;

use TYPO3\CMS\Core\Package\Exception\UnknownPackageException;
use TYPO3\CMS\Core\Package\MetaData;
use TYPO3\CMS\Core\Package\PackageInterface;
use TYPO3\CMS\Core\Package\PackageManager;

/** Package manager doubles for tests that attribute or describe callers. */
trait PackageStubs
{
    /**
     * @param array<string,array{path:string,framework?:bool,title?:string}> $packages package key => definition
     */
    private function packageManager(array $packages): PackageManager
    {
        $instances = [];
        foreach ($packages as $key => $definition) {
            $metaData = new MetaData($key);
            $metaData->setPackageType(($definition['framework'] ?? false) ? 'typo3-cms-framework' : 'typo3-cms-extension');
            $metaData->setTitle($definition['title'] ?? null);
            $package = $this->createStub(PackageInterface::class);
            $package->method('getPackageKey')->willReturn($key);
            $package->method('getPackagePath')->willReturn(rtrim($definition['path'], '/') . '/');
            $package->method('getPackageMetaData')->willReturn($metaData);
            $instances[$key] = $package;
        }
        $manager = $this->createStub(PackageManager::class);
        $manager->method('getActivePackages')->willReturn($instances);
        $manager->method('isPackageActive')->willReturnCallback(static fn (mixed $key): bool => is_string($key) && isset($instances[$key]));
        $manager->method('getPackage')->willReturnCallback(
            static fn (mixed $key): PackageInterface => is_string($key) && isset($instances[$key])
                ? $instances[$key]
                : throw new UnknownPackageException('Package is not available', 1764000000),
        );

        return $manager;
    }
}
