<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Backend\View;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/** @internal Renders a control center template into a backend module response. */
interface ModuleViewInterface
{
    /**
     * @param string              $template  template below Resources/Private/Templates, without suffix
     * @param array<string,mixed> $variables values for the template; the template escapes every one of them
     */
    public function render(ServerRequestInterface $request, string $template, ViewHeader $header, array $variables): ResponseInterface;
}
