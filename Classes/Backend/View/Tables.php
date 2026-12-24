<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Backend\View;

use Netresearch\NrHttpGuard\Analysis\Destination;
use Netresearch\NrHttpGuard\Analysis\RiskAssessor;
use Netresearch\NrHttpGuard\Analysis\ViewQuery;

/**
 * Builds the tables of the control center: columns, cells and the rows that open below a row.
 *
 * @internal
 *
 * @phpstan-type Cell array<string,mixed>
 * @phpstan-type Column array{label:string,numeric:bool,sortUrl:string,sorted:string,icon:string}
 * @phpstan-type Block array{title:string,texts:list<string>,facts:list<string>}
 * @phpstan-type Link array{url:string,label:string,external:bool}
 * @phpstan-type Details array{blocks:list<Block>,links:list<Link>}
 * @phpstan-type Row array{cells:list<Cell>,name:string,details:Details|null}
 * @phpstan-type TableRow array{id:string,cells:list<Cell>,name:string,details:Details|null}
 * @phpstan-type Table array{id:string,caption:string,columns:list<Column>,columnCount:int,rows:list<TableRow>,details:bool,plain:bool}
 */
final readonly class Tables
{
    /** Bars of the level symbol. */
    private const LEVELS = [RiskAssessor::LEVEL_LOW, RiskAssessor::LEVEL_MEDIUM, RiskAssessor::LEVEL_HIGH, RiskAssessor::LEVEL_CRITICAL];

    public function __construct(private LabelsInterface $labels, private LinksInterface $links, private Wording $wording) {}

    /**
     * @param string       $id      prefix of the element ids, unique in a view
     * @param string       $caption heading for screen readers
     * @param list<Column> $columns
     * @param list<Row>    $rows
     *
     * @return Table
     */
    public function table(string $id, string $caption, array $columns, array $rows): array
    {
        $numbered = [];
        $details  = false;
        foreach ($rows as $index => $row) {
            $details    = $details || $row['details'] !== null;
            $numbered[] = $row + ['id' => $id . '-' . ($index + 1)];
        }

        return [
            'id'          => $id,
            'caption'     => $caption,
            'columns'     => $columns,
            'columnCount' => count($columns) + ($details ? 1 : 0),
            'rows'        => $numbered,
            'details'     => $details,
            // Without a link or button inside, a table that scrolls needs a tab stop of its own.
            'plain' => !$details && array_filter($columns, static fn (array $column): bool => $column['sortUrl'] !== '') === [],
        ];
    }

    /**
     * @param list<Cell>   $cells   the first cell with "header" names the row
     * @param string       $name    name of the row for the button that opens its details
     * @param Details|null $details
     *
     * @return Row
     */
    public function row(array $cells, string $name = '', ?array $details = null): array
    {
        return ['cells' => $cells, 'name' => $this->labels->format('details.toggle', [$name]), 'details' => $details];
    }

    /** @return Column */
    public function column(string $label, bool $numeric = false): array
    {
        return ['label' => $this->labels->get('column.' . $label), 'numeric' => $numeric, 'sortUrl' => '', 'sorted' => 'none', 'icon' => ''];
    }

    /**
     * A column whose heading sorts the list by it.
     *
     * @param LinksInterface::VIEW_* $view
     *
     * @return Column
     */
    public function sortable(string $label, string $sort, ViewQuery $query, string $view, bool $numeric = false): array
    {
        $current = $query->sort === $sort;

        return [
            'label'   => $this->labels->get('column.' . $label),
            'numeric' => $numeric,
            'sortUrl' => $this->links->to($view, $query->withSort($sort)->arguments()),
            'sorted'  => $current ? ($query->descending ? 'descending' : 'ascending') : 'none',
            'icon'    => $current ? ($query->descending ? 'actions-sort-amount-down' : 'actions-sort-amount-up') : 'actions-sort-amount',
        ];
    }

    /** @return Cell */
    public function text(string $text, string $detail = '', bool $header = false): array
    {
        return ['type' => 'text', 'text' => $text, 'detail' => $detail, 'header' => $header, 'numeric' => false];
    }

    /**
     * Names in a row, which may break anywhere: an extension key can be longer than the column.
     *
     * @return Cell
     */
    public function names(string $names): array
    {
        return ['type' => 'names'] + $this->text($names);
    }

    /**
     * A point in time, which breaks only between day and time.
     *
     * @param string $none what the cell shows without a point in time
     *
     * @return Cell
     */
    public function time(int $timestamp, string $none = '', string $detail = '', bool $header = false): array
    {
        if ($timestamp <= 0) {
            return $this->text($none, $detail, $header);
        }

        return ['type' => 'time', 'time' => $this->labels->slot($timestamp, false)] + $this->text($this->labels->date($timestamp), $detail, $header);
    }

    /**
     * A day as configured, which does not break at its hyphens.
     *
     * @param string $none what the cell shows without a day
     *
     * @return Cell
     */
    public function day(string $date, string $none): array
    {
        return $date === '' ? $this->text($none) : ['type' => 'time', 'time' => ''] + $this->text($date);
    }

    /** @return Cell */
    public function number(int $value): array
    {
        return ['type' => 'text', 'text' => $this->labels->number($value), 'detail' => '', 'header' => false, 'numeric' => true];
    }

    /** @return Cell */
    public function figure(string $text): array
    {
        return ['type' => 'text', 'text' => $text, 'detail' => '', 'header' => false, 'numeric' => true];
    }

    /** @return Cell */
    public function level(string $level, string $detail = ''): array
    {
        $rank = RiskAssessor::rank($level);
        $bars = [];
        foreach (self::LEVELS as $index => $ignored) {
            $bars[] = ['on' => $index < $rank, 'x' => $index * 6, 'y' => 12 - $index * 4, 'height' => 4 + $index * 4];
        }

        return ['type' => 'level', 'level' => $level, 'label' => $this->wording->level($level), 'detail' => $detail, 'bars' => $bars, 'header' => false, 'numeric' => false];
    }

    /** @return Cell */
    public function caller(string $caller, string $kind, string $title, bool $header = false): array
    {
        return ['type' => 'name', 'header' => $header, 'numeric' => false] + $this->wording->caller($caller, $kind, $title);
    }

    /** @return Cell */
    public function destination(Destination $destination, bool $header = false): array
    {
        return ['type' => 'name', 'header' => $header, 'numeric' => false] + $this->wording->destination($destination);
    }

    /** @return Cell */
    public function named(string $name, string $detail = '', bool $header = false): array
    {
        return ['type' => 'name', 'name' => $name, 'code' => true, 'badge' => '', 'detail' => $detail, 'header' => $header, 'numeric' => false];
    }

    /**
     * @param list<array{class:string,label:string}> $badges
     *
     * @return Cell
     */
    public function badges(array $badges): array
    {
        return ['type' => 'badges', 'badges' => $badges, 'header' => false, 'numeric' => false];
    }

    /**
     * @param list<string> $texts sentences
     * @param list<string> $facts single facts, shown as a list
     *
     * @return Block
     */
    public function block(string $title, array $texts, array $facts = []): array
    {
        return ['title' => $this->labels->get($title), 'texts' => $texts, 'facts' => $facts];
    }

    /**
     * @param LinksInterface::VIEW_* $view
     * @param array<string,string>   $arguments
     *
     * @return Link
     */
    public function link(string $label, string $view, array $arguments): array
    {
        return ['url' => $this->links->to($view, $arguments), 'label' => $label, 'external' => false];
    }

    /** @return Link */
    public function manual(string $label, Manual $section): array
    {
        return ['url' => $section->url($this->labels->manualLanguage(), $this->labels->manualVersion()), 'label' => $this->labels->get($label), 'external' => true];
    }
}
