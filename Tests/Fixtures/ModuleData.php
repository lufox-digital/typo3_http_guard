<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Fixtures;

use Netresearch\NrHttpGuard\Analysis\ControlCenter;
use Netresearch\NrHttpGuard\Analysis\CounterReader;
use Netresearch\NrHttpGuard\Analysis\HealthInterface;
use Netresearch\NrHttpGuard\Backend\View\ChartPresenter;
use Netresearch\NrHttpGuard\Backend\View\LabelsInterface;
use Netresearch\NrHttpGuard\Backend\View\ListPresenter;
use Netresearch\NrHttpGuard\Backend\View\Presenter;
use Netresearch\NrHttpGuard\Backend\View\StatePresenter;
use Netresearch\NrHttpGuard\Backend\View\Tables;
use Netresearch\NrHttpGuard\Backend\View\Wording;
use Netresearch\NrHttpGuard\Statistics\DestinationIdentifier;

/**
 * What the presenters of the module read, for a protected installation without findings.
 * A test states only the values its case changes.
 *
 * @phpstan-import-type Health from HealthInterface
 * @phpstan-import-type Storage from CounterReader
 * @phpstan-import-type Totals from ControlCenter
 */
final class ModuleData
{
    public const REVISION = '9462136eeb9d6458b2fe960c900ff528c8173346a23568e1855ef079ce7da988';

    /**
     * @param array<string,mixed> $overrides
     *
     * @return Health
     */
    public static function health(array $overrides = []): array
    {
        /** @var Health $health the overrides of a test keep the documented types */
        $health = array_replace(
            [
                'available'                  => true,
                'configurationValid'         => true,
                'mode'                       => 'enforce',
                'policyRevision'             => self::REVISION,
                'protected'                  => true,
                'reasonCode'                 => '',
                'cause'                      => '',
                'tlsVerificationNotRequired' => false,
                'proxyVariables'             => [],
                'refusedHttpSettings'        => [],
            ],
            $overrides,
        );

        return $health;
    }

    /**
     * @param array<string,mixed> $overrides
     *
     * @return Storage
     */
    public static function storage(array $overrides = []): array
    {
        /** @var Storage $storage the overrides of a test keep the documented types */
        $storage = array_replace(
            [
                'enabled'            => true,
                'available'          => true,
                'table'              => true,
                'rows'               => 0,
                'oldest'             => null,
                'newest'             => null,
                'retentionDays'      => 30,
                'maxRowsPerHour'     => 500,
                'recordDestinations' => true,
                'destinationSource'  => DestinationIdentifier::SOURCE_PLAIN,
                'destinationKey'     => '',
                'guardMode'          => 'enforce',
                'policyRevision'     => self::REVISION,
            ],
            $overrides,
        );

        return $storage;
    }

    /**
     * @param array<string,array<string,int>> $periods period => the figures that are not zero
     *
     * @return array<string,Totals>
     */
    public static function totals(array $periods = []): array
    {
        $totals = [];
        foreach (['24h', '7d', '30d'] as $period) {
            $figures         = $periods[$period] ?? [];
            $totals[$period] = [
                'allowed'      => $figures['allowed'] ?? 0,
                'blocked'      => $figures['blocked'] ?? 0,
                'wouldDeny'    => $figures['wouldDeny'] ?? 0,
                'unverifiable' => $figures['unverifiable'] ?? 0,
                'total'        => $figures['total'] ?? 0,
            ];
        }

        return $totals;
    }

    /** The presenter with its helpers, as the service container builds it. */
    public static function presenter(LabelsInterface $labels): Presenter
    {
        $links   = new RouteLinks();
        $wording = new Wording($labels);
        $tables  = new Tables($labels, $links, $wording);

        return new Presenter($labels, $links, $tables, new ListPresenter($labels, $wording, $tables), new ChartPresenter($labels, $tables), new StatePresenter($labels, $wording, $tables));
    }
}
