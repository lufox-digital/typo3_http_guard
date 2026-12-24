<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Analysis;

use Netresearch\NrHttpGuard\Statistics\CallerResolver;
use Throwable;
use TYPO3\CMS\Core\Package\PackageManager;

/** @internal Tells what kind of code a recorded caller label stands for. */
final class CallerCatalog
{
    /** @var array<string,array{0:string,1:string}> */
    private array $described = [];

    public function __construct(private readonly PackageManager $packageManager) {}

    /** @return array{0:string,1:string} SubjectReport::KIND_* value and the package title, if any */
    public function describe(string $label): array
    {
        return $this->described[$label] ??= $this->lookup($label);
    }

    /** @return array{0:string,1:string} */
    private function lookup(string $label): array
    {
        if ($label === '' || $label === CallerResolver::UNKNOWN) {
            return [SubjectReport::KIND_UNKNOWN, ''];
        }
        if ($label === CallerResolver::PROJECT) {
            return [SubjectReport::KIND_PROJECT, ''];
        }
        if (str_contains($label, '/')) {
            return [SubjectReport::KIND_LIBRARY, ''];
        }
        try {
            if ($this->packageManager->isPackageActive($label)) {
                $metaData = $this->packageManager->getPackage($label)->getPackageMetaData();

                return [
                    $metaData->isFrameworkType() ? SubjectReport::KIND_CORE : SubjectReport::KIND_EXTENSION,
                    (string) $metaData->getTitle(),
                ];
            }
        } catch (Throwable) {
            // The package manager cannot describe the label: it is shown as an extension without a title.
        }

        return [SubjectReport::KIND_EXTENSION, ''];
    }
}
