<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Backend\View;

/** @internal Builds the addresses of the control center views. */
interface LinksInterface
{
    public const VIEW_OVERVIEW     = 'overview';
    public const VIEW_EXTENSIONS   = 'extensions';
    public const VIEW_DESTINATIONS = 'destinations';
    public const VIEW_VIOLATIONS   = 'violations';
    public const VIEW_PROFILES     = 'profiles';
    public const VIEW_EXPORT       = 'export';

    /** The views that list rows and can be exported. */
    public const LISTS = [self::VIEW_EXTENSIONS, self::VIEW_DESTINATIONS, self::VIEW_VIOLATIONS, self::VIEW_PROFILES];

    /**
     * Address of a view, with the request token the backend expects.
     *
     * @param self::VIEW_*         $view
     * @param array<string,string> $arguments
     */
    public function to(string $view, array $arguments = []): string;

    /**
     * Name of the backend route of a view.
     *
     * @param self::VIEW_* $view
     */
    public function route(string $view): string;
}
