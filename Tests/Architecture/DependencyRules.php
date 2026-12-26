<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Architecture;

use PHPat\Selector\Selector;
use PHPat\Test\Builder\Rule;
use PHPat\Test\PHPat;

final class DependencyRules
{
    public function testKernelDoesNotDependOnTypo3(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace('Netresearch\HttpGuard'))
            ->shouldNot()
            ->dependOn()
            ->classes(Selector::inNamespace('TYPO3'), Selector::inNamespace('Netresearch\NrHttpGuard'));
    }

    public function testPolicyDoesNotDependOnClientOrTransport(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace('Netresearch\HttpGuard'))
            ->excluding(
                Selector::inNamespace('Netresearch\HttpGuard\Client'),
                Selector::inNamespace('Netresearch\HttpGuard\Transport'),
            )
            ->shouldNot()
            ->dependOn()
            ->classes(
                Selector::inNamespace('Netresearch\HttpGuard\Client'),
                Selector::inNamespace('Netresearch\HttpGuard\Transport'),
            );
    }

    public function testPolicyDoesNotDependOnGuzzleHandlers(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace('Netresearch\HttpGuard'))
            ->excluding(
                Selector::inNamespace('Netresearch\HttpGuard\Client'),
                Selector::inNamespace('Netresearch\HttpGuard\Transport'),
            )
            ->shouldNot()
            ->dependOn()
            ->classes(Selector::inNamespace('GuzzleHttp\Handler'));
    }

    /** composer.json only suggests the backend and Fluid packages: the guard works without them. */
    public function testOnlyTheModuleUsesTheModuleAndTheBackendPackages(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace('Netresearch\NrHttpGuard'))
            ->excluding(
                Selector::inNamespace('Netresearch\NrHttpGuard\Backend'),
                Selector::inNamespace('Netresearch\NrHttpGuard\Tests'),
            )
            ->shouldNot()
            ->dependOn()
            ->classes(
                Selector::inNamespace('Netresearch\NrHttpGuard\Backend'),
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
                Selector::inNamespace('Netresearch\NrHttpGuard\Http'),
                Selector::inNamespace('Netresearch\NrHttpGuard\Client'),
                Selector::inNamespace('Netresearch\NrHttpGuard\Configuration'),
            )
            ->shouldNot()
            ->dependOn()
            ->classes(
                Selector::inNamespace('Netresearch\NrHttpGuard\Statistics'),
                Selector::inNamespace('Netresearch\NrHttpGuard\Analysis'),
            );
    }

    public function testStatisticsDoNotDependOnTheirAnalysis(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace('Netresearch\NrHttpGuard\Statistics'))
            ->shouldNot()
            ->dependOn()
            ->classes(Selector::inNamespace('Netresearch\NrHttpGuard\Analysis'));
    }

    public function testCommandsDoNotDependOnNativeTransferInternals(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace('Netresearch\NrHttpGuard\Command'))
            ->shouldNot()
            ->dependOn()
            ->classes(Selector::inNamespace('Netresearch\HttpGuard\Transport'));
    }
}
