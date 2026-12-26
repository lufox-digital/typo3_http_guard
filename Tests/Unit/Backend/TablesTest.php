<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit\Backend;

use Netresearch\NrHttpGuard\Analysis\Destination;
use Netresearch\NrHttpGuard\Analysis\SubjectReport;
use Netresearch\NrHttpGuard\Analysis\ViewQuery;
use Netresearch\NrHttpGuard\Backend\View\LinksInterface;
use Netresearch\NrHttpGuard\Backend\View\Manual;
use Netresearch\NrHttpGuard\Backend\View\Tables;
use Netresearch\NrHttpGuard\Backend\View\Wording;
use Netresearch\NrHttpGuard\Statistics\StatisticsEntry;
use Netresearch\NrHttpGuard\Tests\Fixtures\KeyLabels;
use Netresearch\NrHttpGuard\Tests\Fixtures\RouteLinks;
use PHPUnit\Framework\TestCase;

final class TablesTest extends TestCase
{
    public function testATableNumbersItsRowsAndCountsAColumnForTheDetails(): void
    {
        $tables  = self::tables();
        $columns = [$tables->column('extension'), $tables->column('blocked', true)];
        $plain   = $tables->row([$tables->text('a')], 'a');
        $table   = $tables->table('list', 'Extensions', $columns, [$plain, $plain]);
        self::assertSame(['list', 'Extensions', 2, false, ['list-1', 'list-2']], [$table['id'], $table['caption'], $table['columnCount'], $table['details'], array_column($table['rows'], 'id')]);
        self::assertSame(['[details.toggle|a]', null], [$table['rows'][0]['name'], $table['rows'][0]['details']]);
        // One row with details is enough: every row then has the cell for the button.
        $open = $tables->row([$tables->text('b')], 'b', ['blocks' => [], 'links' => []]);
        foreach ([[$plain, $open], [$open, $plain], [$open, $open]] as $rows) {
            self::assertSame([3, true], [$tables->table('list', '', $columns, $rows)['columnCount'], $tables->table('list', '', $columns, $rows)['details']]);
        }
        self::assertSame([2, false, []], [$tables->table('list', '', $columns, [])['columnCount'], $tables->table('list', '', $columns, [])['details'], $tables->table('list', '', $columns, [])['rows']]);
    }

    public function testATableWithoutLinksAndButtonsIsMarkedForTheKeyboard(): void
    {
        $tables   = self::tables();
        $column   = $tables->column('blocked', true);
        $sortable = $tables->sortable('requests', 'total', new ViewQuery(), LinksInterface::VIEW_EXTENSIONS);
        $row      = $tables->row([$tables->text('a')], 'a');
        $open     = $tables->row([$tables->text('b')], 'b', ['blocks' => [], 'links' => []]);
        self::assertTrue($tables->table('list', '', [$column, $column], [$row])['plain']);
        self::assertFalse($tables->table('list', '', [$column, $sortable], [$row])['plain']);
        self::assertFalse($tables->table('list', '', [$column], [$row, $open])['plain']);
    }

    public function testASortableHeadingShowsItsDirectionAndReversesIt(): void
    {
        $tables = self::tables();
        $query  = new ViewQuery(caller: 'news', sort: 'total', page: 3);
        self::assertSame(
            ['label' => '[column.requests]', 'numeric' => true, 'sortUrl' => '/extensions?period=24h&caller=news&sort=total&direction=asc', 'sorted' => 'descending', 'icon' => 'actions-sort-amount-down'],
            $tables->sortable('requests', 'total', $query, LinksInterface::VIEW_EXTENSIONS, true),
        );
        $ascending = $tables->sortable('requests', 'total', $query->withSort('total'), LinksInterface::VIEW_EXTENSIONS);
        self::assertSame(['ascending', 'actions-sort-amount-up', '/extensions?period=24h&caller=news&sort=total', false], [$ascending['sorted'], $ascending['icon'], $ascending['sortUrl'], $ascending['numeric']]);
        $other = $tables->sortable('extension', 'label', $query, LinksInterface::VIEW_EXTENSIONS);
        self::assertSame(['none', 'actions-sort-amount', '/extensions?period=24h&caller=news&sort=label&direction=asc'], [$other['sorted'], $other['icon'], $other['sortUrl']]);
        self::assertSame(['label' => '[column.extension]', 'numeric' => false, 'sortUrl' => '', 'sorted' => 'none', 'icon' => ''], $tables->column('extension'));
    }

    public function testCellsCarryWhatTheTemplateNeeds(): void
    {
        $tables = self::tables();
        self::assertSame(['type' => 'text', 'text' => 'a', 'detail' => 'b', 'header' => true, 'numeric' => false], $tables->text('a', 'b', true));
        self::assertSame(['type' => 'names', 'text' => 'a, b', 'detail' => '', 'header' => false, 'numeric' => false], $tables->names('a, b'));
        self::assertSame(['type' => 'text', 'text' => '#7', 'detail' => '', 'header' => false, 'numeric' => true], $tables->number(7));
        self::assertSame(['type' => 'text', 'text' => '–', 'detail' => '', 'header' => false, 'numeric' => true], $tables->figure('–'));
        self::assertSame(['type' => 'time', 'time' => '@clock50', 'text' => '@day50', 'detail' => 'x', 'header' => true, 'numeric' => false], $tables->time(50, 'never', 'x', true));
        self::assertSame(['type' => 'text', 'text' => 'never', 'detail' => 'x', 'header' => false, 'numeric' => false], $tables->time(0, 'never', 'x'));
        self::assertSame(['type' => 'time', 'time' => '', 'text' => '2026-11-01', 'detail' => '', 'header' => false, 'numeric' => false], $tables->day('2026-11-01', 'none'));
        self::assertSame(['type' => 'text', 'text' => 'none', 'detail' => '', 'header' => false, 'numeric' => false], $tables->day('', 'none'));
        self::assertSame(['type' => 'name', 'name' => 'erp', 'code' => true, 'badge' => '', 'detail' => 'd', 'header' => true, 'numeric' => false], $tables->named('erp', 'd', true));
        self::assertSame(['type' => 'badges', 'badges' => [['class' => 'info', 'label' => 'x']], 'header' => false, 'numeric' => false], $tables->badges([['class' => 'info', 'label' => 'x']]));
        $caller = $tables->caller('news', SubjectReport::KIND_EXTENSION, 'News', true);
        self::assertSame(['name', 'news', 'News', true], [$caller['type'], $caller['name'], $caller['detail'], $caller['header']]);
        $destination = $tables->destination(new Destination(StatisticsEntry::HOST_PLAIN, 'erp.test', 'https', 443));
        self::assertSame(['name', 'https://erp.test', false, false], [$destination['type'], $destination['name'], $destination['header'], $destination['numeric']]);
        $plain = [$tables->caller('news', SubjectReport::KIND_EXTENSION, 'News'), $tables->named('erp')];
        self::assertSame([[false, false], [false, false]], [array_column($plain, 'header'), array_column($plain, 'numeric')]);
    }

    public function testTheLevelSymbolFillsOneBarPerRank(): void
    {
        $tables = self::tables();
        foreach (['none' => 0, 'low' => 1, 'medium' => 2, 'high' => 3, 'critical' => 4] as $level => $filled) {
            $cell = $tables->level($level, 'why');
            self::assertSame(['type' => 'level', 'level' => $level, 'label' => '[level.' . $level . ']', 'detail' => 'why', 'header' => false, 'numeric' => false], array_diff_key($cell, ['bars' => true]));
            $bars = $cell['bars'];
            self::assertIsArray($bars);
            self::assertSame([...array_fill(0, $filled, true), ...array_fill(0, 4 - $filled, false)], array_column($bars, 'on'), $level);
            // The bars rise from left to right on a common baseline.
            self::assertSame([16, 16, 16, 16], array_map(static fn (array $bar): int => $bar['y'] + $bar['height'], $bars));
            self::assertSame([0, 6, 12, 18], array_column($bars, 'x'));
        }
    }

    public function testLinksLeadToAViewOrIntoTheManualOfTheLanguage(): void
    {
        self::assertSame(['url' => '/violations?period=7d', 'label' => 'x', 'external' => false], self::tables()->link('x', LinksInterface::VIEW_VIOLATIONS, ['period' => '7d']));
        self::assertSame(['url' => Manual::Levels->url('en'), 'label' => '[note.levels]', 'external' => true], self::tables()->manual('note.levels', Manual::Levels));
        self::assertSame(Manual::Levels->url('de'), self::tables('de')->manual('note.levels', Manual::Levels)['url']);
        self::assertSame(Manual::Levels->url('en', '0.2.1'), self::tables(version: '0.2.1')->manual('note.levels', Manual::Levels)['url']);
        self::assertSame(['title' => '[detail.what]', 'texts' => ['a'], 'facts' => ['b']], self::tables()->block('detail.what', ['a'], ['b']));
    }

    private static function tables(string $manual = 'en', string $version = ''): Tables
    {
        $labels = new KeyLabels($manual, $version);

        return new Tables($labels, new RouteLinks(), new Wording($labels));
    }
}
