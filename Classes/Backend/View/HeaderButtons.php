<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Backend\View;

use TYPO3\CMS\Backend\Template\Components\ButtonBar;
use TYPO3\CMS\Backend\Template\Components\Buttons\Action\ShortcutButton;
use TYPO3\CMS\Backend\Template\Components\Buttons\DropDown\DropDownItem;
use TYPO3\CMS\Backend\Template\Components\Buttons\DropDownButton;
use TYPO3\CMS\Backend\Template\Components\Buttons\LinkButton;
use TYPO3\CMS\Core\Imaging\IconFactory;
use TYPO3\CMS\Core\Imaging\IconSize;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/** @internal The buttons for export, reload and bookmark above a view, in TYPO3 13 and 14. */
final readonly class HeaderButtons
{
    public function __construct(
        private IconFactory $icons,
        private LabelsInterface $labels,
    ) {}

    /**
     * TYPO3 14 draws reload and bookmark itself and only wants to know what to bookmark; in
     * TYPO3 13 a module adds them.
     *
     * @param object $component the document header: only that of TYPO3 14 can be told about a bookmark
     */
    public function add(ButtonBar $bar, object $component, ViewHeader $header): void
    {
        if ($header->exports !== []) {
            $bar->addButton($this->exports($header), ButtonBar::BUTTON_POSITION_LEFT, 1);
        }
        $name = $header->title . ': ' . $header->view;
        if (method_exists($component, 'setShortcutContext')) {
            $component->setShortcutContext($header->route, $name, $header->arguments);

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
