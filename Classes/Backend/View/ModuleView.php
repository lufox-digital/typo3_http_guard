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

/**
 * The backend module template of TYPO3 13 and 14.
 *
 * TYPO3 closed its template classes for doubles, so only the functional tests run this class. It
 * stays out of the mutation measurement for this reason and holds nothing that decides anything.
 *
 * @internal
 */
final readonly class ModuleView implements ModuleViewInterface
{
    public function __construct(
        private ModuleTemplateFactory $moduleTemplateFactory,
        private HeaderButtons $buttons,
    ) {}

    public function render(ServerRequestInterface $request, string $template, ViewHeader $header, array $variables): ResponseInterface
    {
        $view      = $this->moduleTemplateFactory->create($request);
        $component = $view->getDocHeaderComponent();
        $view->setTitle($header->title, $header->view);
        $this->buttons->add($component->getButtonBar(), $component, $header);
        $view->assignMultiple($variables);

        return $view->renderResponse($template);
    }
}
