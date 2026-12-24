<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Fixtures;

use Netresearch\NrHttpGuard\Backend\View\LinksInterface;

/** Readable addresses: "/view?arguments". */
final class RouteLinks implements LinksInterface
{
    public function to(string $view, array $arguments = []): string
    {
        return '/' . $view . ($arguments === [] ? '' : '?' . http_build_query($arguments));
    }

    public function route(string $view): string
    {
        return 'route.' . $view;
    }
}
