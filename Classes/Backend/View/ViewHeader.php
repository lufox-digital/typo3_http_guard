<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Backend\View;

/** @internal The title of a view, its address for the reload button, what a bookmark of it opens, and its exports. */
final readonly class ViewHeader
{
    /**
     * @param string               $title      name of the module
     * @param string               $view       name of the view
     * @param string               $url        address of the view with its filters
     * @param string               $route      backend route of the view
     * @param array<string,string> $arguments  filters of the view
     * @param array<string,string> $exports    name of a file format => address of the download
     * @param string               $exportHelp what the files contain
     */
    public function __construct(
        public string $title,
        public string $view,
        public string $url,
        public string $route,
        public array $arguments = [],
        public array $exports = [],
        public string $exportHelp = '',
    ) {}
}
