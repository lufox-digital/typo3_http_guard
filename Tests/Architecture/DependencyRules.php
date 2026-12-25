<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Lufox\LfHttpGuard\Tests\Architecture;

use PHPat\Selector\Selector;
use PHPat\Test\Builder\Rule;
use PHPat\Test\PHPat;

final class DependencyRules
{
    public function testKernelDoesNotDependOnTypo3(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace('Lufox\HttpGuard'))
            ->shouldNot()
            ->dependOn()
            ->classes(Selector::inNamespace('TYPO3'), Selector::inNamespace('Lufox\LfHttpGuard'));
    }

    public function testPolicyDoesNotDependOnClientOrTransport(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace('Lufox\HttpGuard'))
            ->excluding(
                Selector::inNamespace('Lufox\HttpGuard\Client'),
                Selector::inNamespace('Lufox\HttpGuard\Transport'),
            )
            ->shouldNot()
            ->dependOn()
            ->classes(
                Selector::inNamespace('Lufox\HttpGuard\Client'),
                Selector::inNamespace('Lufox\HttpGuard\Transport'),
            );
    }

    public function testPolicyDoesNotDependOnGuzzleHandlers(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace('Lufox\HttpGuard'))
            ->excluding(
                Selector::inNamespace('Lufox\HttpGuard\Client'),
                Selector::inNamespace('Lufox\HttpGuard\Transport'),
            )
            ->shouldNot()
            ->dependOn()
            ->classes(Selector::inNamespace('GuzzleHttp\Handler'));
    }

    /** composer.json only suggests the backend and Fluid packages: the guard works without them. */
    public function testOnlyTheModuleUsesTheModuleAndTheBackendPackages(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace('Lufox\LfHttpGuard'))
            ->excluding(
                Selector::inNamespace('Lufox\LfHttpGuard\Backend'),
                Selector::inNamespace('Lufox\LfHttpGuard\Tests'),
            )
            ->shouldNot()
            ->dependOn()
            ->classes(
                Selector::inNamespace('Lufox\LfHttpGuard\Backend'),
                Selector::inNamespace('TYPO3\CMS\Backend'),
                Selector::inNamespace('TYPO3\CMS\Fluid'),
                Selector::inNamespace('TYPO3Fluid'),
            );
    }

    /** A request is judged and sent without the statistics: they only listen to the decisions. */
    public function testTheRequestPathDoesNotDependOnStatisticsOrAnalysis(): Rule
    {
        return PHPat::rule()
            ->classes(
                Selector::inNamespace('Lufox\LfHttpGuard\Http'),
                Selector::inNamespace('Lufox\LfHttpGuard\Client'),
                Selector::inNamespace('Lufox\LfHttpGuard\Configuration'),
            )
            ->shouldNot()
            ->dependOn()
            ->classes(
                Selector::inNamespace('Lufox\LfHttpGuard\Statistics'),
                Selector::inNamespace('Lufox\LfHttpGuard\Analysis'),
            );
    }

    public function testStatisticsDoNotDependOnTheirAnalysis(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace('Lufox\LfHttpGuard\Statistics'))
            ->shouldNot()
            ->dependOn()
            ->classes(Selector::inNamespace('Lufox\LfHttpGuard\Analysis'));
    }

    public function testCommandsDoNotDependOnNativeTransferInternals(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace('Lufox\LfHttpGuard\Command'))
            ->shouldNot()
            ->dependOn()
            ->classes(Selector::inNamespace('Lufox\HttpGuard\Transport'));
    }
}
