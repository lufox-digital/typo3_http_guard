<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Fixtures;

use TYPO3\CMS\Backend\Template\Components\ButtonBar;
use TYPO3\CMS\Backend\Template\Components\Buttons\ButtonInterface;

/** The button bar of TYPO3 without the services that only its other methods need. */
final class RecordingButtonBar extends ButtonBar
{
    public function __construct() {}

    /** @return array<string,array<int,list<ButtonInterface>>> position => group => buttons */
    public function all(): array
    {
        return $this->buttons;
    }
}
