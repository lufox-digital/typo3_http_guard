<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Backend\View;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Backend\Template\ModuleTemplateFactory;

/** The backend module template of TYPO3 13 and 14. */
final readonly class ModuleView implements ModuleViewInterface
{
    public function __construct(private ModuleTemplateFactory $moduleTemplateFactory) {}

    public function render(ServerRequestInterface $request, string $template, string $title, array $variables): ResponseInterface
    {
        $view = $this->moduleTemplateFactory->create($request);
        $view->setTitle($title);
        $view->assignMultiple($variables);

        return $view->renderResponse($template);
    }
}
