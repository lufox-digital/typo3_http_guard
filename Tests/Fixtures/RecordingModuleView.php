<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Fixtures;

use GuzzleHttp\Psr7\Response;
use Netresearch\NrHttpGuard\Backend\View\ModuleViewInterface;
use Netresearch\NrHttpGuard\Backend\View\ViewHeader;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/** Keeps what a controller asked the module view to render. */
final class RecordingModuleView implements ModuleViewInterface
{
    /** @var list<array{request:ServerRequestInterface,template:string,header:ViewHeader,variables:array<string,mixed>}> */
    public array $rendered = [];

    public function render(ServerRequestInterface $request, string $template, ViewHeader $header, array $variables): ResponseInterface
    {
        $this->rendered[] = ['request' => $request, 'template' => $template, 'header' => $header, 'variables' => $variables];

        return new Response(200, ['Content-Type' => 'text/html; charset=utf-8'], 'rendered ' . $template);
    }
}
