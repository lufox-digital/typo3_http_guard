<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Backend\View;

use TYPO3\CMS\Backend\Routing\UriBuilder;

/** @internal Addresses of the module routes, built by the backend so that they carry the route token. */
final readonly class Links implements LinksInterface
{
    public const MODULE = 'system_httpguard';

    public function __construct(private UriBuilder $uriBuilder) {}

    public function to(string $view, array $arguments = []): string
    {
        return (string) $this->uriBuilder->buildUriFromRoute($this->route($view), $arguments);
    }

    public function route(string $view): string
    {
        return $view === self::VIEW_OVERVIEW ? self::MODULE : self::MODULE . '.' . $view;
    }
}
