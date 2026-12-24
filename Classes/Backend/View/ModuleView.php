<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Backend\View;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Backend\Template\Components\ButtonBar;
use TYPO3\CMS\Backend\Template\Components\Buttons\Action\ShortcutButton;
use TYPO3\CMS\Backend\Template\Components\Buttons\DropDown\DropDownItem;
use TYPO3\CMS\Backend\Template\Components\Buttons\DropDownButton;
use TYPO3\CMS\Backend\Template\Components\Buttons\LinkButton;
use TYPO3\CMS\Backend\Template\Components\DocHeaderComponent;
use TYPO3\CMS\Backend\Template\ModuleTemplateFactory;
use TYPO3\CMS\Core\Imaging\IconFactory;
use TYPO3\CMS\Core\Imaging\IconSize;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/** @internal The backend module template of TYPO3 13 and 14. */
final readonly class ModuleView implements ModuleViewInterface
{
    public function __construct(
        private ModuleTemplateFactory $moduleTemplateFactory,
        private IconFactory $icons,
        private LabelsInterface $labels,
    ) {}

    public function render(ServerRequestInterface $request, string $template, ViewHeader $header, array $variables): ResponseInterface
    {
        $view = $this->moduleTemplateFactory->create($request);
        $view->setTitle($header->title, $header->view);
        $this->buttons($view->getDocHeaderComponent(), $header);
        $view->assignMultiple($variables);

        return $view->renderResponse($template);
    }

    /**
     * Export, reload and bookmark. TYPO3 14 draws the last two itself and only wants to know what
     * to bookmark; in TYPO3 13 a module adds them.
     */
    private function buttons(DocHeaderComponent $component, ViewHeader $header): void
    {
        $bar = $component->getButtonBar();
        if ($header->exports !== []) {
            $bar->addButton($this->exports($header), ButtonBar::BUTTON_POSITION_LEFT, 1);
        }
        $name = $header->title . ': ' . $header->view;
        if ($this->announce($component, $header, $name)) {
            return;
        }
        $reload = GeneralUtility::makeInstance(LinkButton::class)
            ->setHref($header->url)
            ->setTitle($this->labels->get('button.reload'))
            ->setIcon($this->icons->getIcon('actions-refresh', IconSize::SMALL));
        $bookmark = GeneralUtility::makeInstance(ShortcutButton::class)
            ->setRouteIdentifier($header->route)
            ->setDisplayName($name)
            ->setArguments($header->arguments);
        $bar->addButton($reload, ButtonBar::BUTTON_POSITION_RIGHT);
        $bar->addButton($bookmark, ButtonBar::BUTTON_POSITION_RIGHT);
    }

    /** Tells TYPO3 14 what a bookmark of the view opens; TYPO3 13 has no such method. */
    private function announce(object $component, ViewHeader $header, string $name): bool
    {
        if (!method_exists($component, 'setShortcutContext')) {
            return false;
        }
        $component->setShortcutContext($header->route, $name, $header->arguments);

        return true;
    }

    private function exports(ViewHeader $header): DropDownButton
    {
        $button = GeneralUtility::makeInstance(DropDownButton::class)
            ->setLabel($this->labels->get('export.button'))
            ->setTitle($header->exportHelp)
            ->setIcon($this->icons->getIcon('actions-download', IconSize::SMALL))
            ->setShowLabelText(true);
        foreach ($header->exports as $format => $url) {
            $item = GeneralUtility::makeInstance(DropDownItem::class);
            $item
                ->setTag('a')
                ->setHref($url)
                ->setLabel($format)
                ->setIcon($this->icons->getIcon('actions-file-csv-download', IconSize::SMALL));
            $button->addItem($item);
        }

        return $button;
    }
}
