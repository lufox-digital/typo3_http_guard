<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Analysis;

/**
 * Validated filter, sort and paging input of a control center view. Every value is checked
 * against a fixed list or pattern here. The search text is the only free text: valid UTF-8
 * without control characters, compared in PHP only and never part of a database statement.
 */
final readonly class ViewQuery
{
    public const PAGE_SIZE = 25;
    public const SORTS     = ['risk', 'total', 'blocked', 'notBlocked', 'cleartext', 'unreviewed', 'destinations', 'lastSeen', 'label'];
    public const DECISIONS = ['allow', 'deny', 'would_deny', 'unverifiable'];
    public const LEVELS    = [RiskAssessor::LEVEL_MEDIUM, RiskAssessor::LEVEL_HIGH, RiskAssessor::LEVEL_CRITICAL];

    public function __construct(
        public Period $period = Period::Day,
        public string $caller = '',
        public string $decision = '',
        public string $level = '',
        public string $search = '',
        public string $sort = 'risk',
        public bool $descending = true,
        public int $page = 1,
    ) {}

    /** @param array<array-key,mixed> $input */
    public static function fromInput(array $input): self
    {
        $caller   = self::string($input['caller'] ?? null);
        $decision = self::string($input['decision'] ?? null);
        $level    = self::string($input['level'] ?? null);
        $sort     = self::string($input['sort'] ?? null);
        $search   = trim(self::string($input['search'] ?? null));
        $page     = $input['page'] ?? null;
        if (is_string($page) && preg_match('/^[0-9]{1,6}$/D', $page) === 1) {
            $page = (int) $page;
        }

        return new self(
            Period::fromInput($input['period'] ?? null),
            preg_match('~^[A-Za-z0-9_.-]{1,60}(?:/[A-Za-z0-9_.-]{1,60})?$~D', $caller) === 1 ? $caller : '',
            in_array($decision, self::DECISIONS, true) ? $decision : '',
            in_array($level, self::LEVELS, true) ? $level : '',
            preg_match('/^[^\p{C}]{1,255}$/Du', $search) === 1 ? $search : '',
            in_array($sort, self::SORTS, true) ? $sort : 'risk',
            ($input['direction'] ?? null) !== 'asc',
            is_int($page) && $page >= 1 ? min($page, 100000) : 1,
        );
    }

    /**
     * Request arguments that reproduce this query; defaults are left out.
     *
     * @return array<string,string>
     */
    public function arguments(): array
    {
        $arguments = ['period' => $this->period->value];
        foreach (['caller' => $this->caller, 'decision' => $this->decision, 'level' => $this->level, 'search' => $this->search] as $name => $value) {
            if ($value !== '') {
                $arguments[$name] = $value;
            }
        }
        if ($this->sort !== 'risk') {
            $arguments['sort'] = $this->sort;
        }
        if (!$this->descending) {
            $arguments['direction'] = 'asc';
        }
        if ($this->page > 1) {
            $arguments['page'] = (string) $this->page;
        }

        return $arguments;
    }

    public function withPage(int $page): self
    {
        return new self($this->period, $this->caller, $this->decision, $this->level, $this->search, $this->sort, $this->descending, max(1, $page));
    }

    /** Sorting by the current column again reverses the direction; a new column starts descending. */
    public function withSort(string $sort): self
    {
        $descending = $sort === $this->sort ? !$this->descending : $sort !== 'label';

        return new self($this->period, $this->caller, $this->decision, $this->level, $this->search, $sort, $descending, 1);
    }

    public function withPeriod(Period $period): self
    {
        return new self($period, $this->caller, $this->decision, $this->level, $this->search, $this->sort, $this->descending, 1);
    }

    /** The same period without any filter, sort or page. */
    public function reset(): self
    {
        return new self($this->period);
    }

    public function filtered(): bool
    {
        return $this->caller !== '' || $this->decision !== '' || $this->level !== '' || $this->search !== '';
    }

    private static function string(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
