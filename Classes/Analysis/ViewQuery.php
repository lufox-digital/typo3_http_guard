<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Analysis;

/**
 * Validated filter, sort and paging input of a control center view.
 *
 * Every value from the request is checked against a fixed list or pattern; anything else
 * falls back to its default. The search text is the only free text: valid UTF-8 without
 * control characters, compared in PHP only and never part of a database statement.
 *
 * A search finds every row that contains its text. The profile and the destination select one
 * exactly: the links from one view to another use them, so that the view shows only what
 * belongs to the row that the link stands in.
 *
 * @internal
 */
final readonly class ViewQuery
{
    public const PAGE_SIZE = 25;
    public const SORTS     = ['level', 'total', 'blocked', 'sentAnyway', 'firstViolation', 'lastViolation', 'label', 'destination'];

    /** Both kinds of decisions after which a request was sent although it failed the policy. */
    public const DECISION_SENT_ANYWAY = 'sent_anyway';

    public const DECISIONS = ['allow', 'deny', self::DECISION_SENT_ANYWAY, 'would_deny', 'unverifiable'];
    public const LEVELS    = [RiskAssessor::LEVEL_LOW, RiskAssessor::LEVEL_MEDIUM, RiskAssessor::LEVEL_HIGH, RiskAssessor::LEVEL_CRITICAL];

    public const BINDING_WITH    = 'with';
    public const BINDING_WITHOUT = 'without';
    public const BINDINGS        = [self::BINDING_WITH, self::BINDING_WITHOUT];

    /** Columns with text, which start with the first letter of the alphabet. */
    private const ASCENDING = ['label', 'destination'];

    /** @param string $destination complete address as Destination::address() returns it */
    public function __construct(
        public Period $period = Period::Day,
        public string $caller = '',
        public string $decision = '',
        public string $level = '',
        public string $binding = '',
        public string $search = '',
        public string $sort = 'level',
        public bool $descending = true,
        public int $page = 1,
        public string $profile = '',
        public string $destination = '',
    ) {}

    /**
     * @param array<array-key,mixed> $input
     * @param Period                 $period the period when the input names none
     */
    public static function fromInput(array $input, Period $period = Period::Day): self
    {
        $caller      = self::string($input['caller'] ?? null);
        $profile     = self::string($input['profile'] ?? null);
        $destination = self::string($input['destination'] ?? null);
        $decision    = self::string($input['decision'] ?? null);
        $level       = self::string($input['level'] ?? null);
        $binding     = self::string($input['binding'] ?? null);
        $sort        = self::string($input['sort'] ?? null);
        $search      = trim(self::string($input['search'] ?? null));
        $page        = $input['page'] ?? null;
        if (is_string($page) && preg_match('/^[0-9]{1,6}$/D', $page) === 1) {
            $page = (int) $page;
        }

        return new self(
            array_key_exists('period', $input) ? Period::fromInput($input['period']) : $period,
            preg_match('~^[A-Za-z0-9_.-]{1,60}(?:/[A-Za-z0-9_.-]{1,60})?$~D', $caller) === 1 ? $caller : '',
            in_array($decision, self::DECISIONS, true) ? $decision : '',
            in_array($level, self::LEVELS, true) ? $level : '',
            in_array($binding, self::BINDINGS, true) ? $binding : '',
            preg_match('/^[^\p{C}]{1,255}$/Du', $search) === 1 ? $search : '',
            in_array($sort, self::SORTS, true) ? $sort : 'level',
            ($input['direction'] ?? null) !== 'asc',
            is_int($page) && $page >= 1 ? min($page, 100000) : 1,
            preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,63}$/D', $profile) === 1 ? $profile : '',
            preg_match('~^(?:[a-z]{1,8}://)?(?:[a-z0-9.-]{1,253}|\[[0-9a-f:.]{2,45}\])(?::[1-9][0-9]{0,4})?$~D', $destination) === 1 ? $destination : '',
        );
    }

    /**
     * Request arguments that reproduce this query; defaults are left out.
     *
     * @return array<string,string>
     */
    public function arguments(): array
    {
        $arguments = ['period' => $this->period->value] + $this->filters();
        if ($this->sort !== 'level') {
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

    /** @param array{period?:Period,caller?:string,decision?:string,level?:string,binding?:string,search?:string,sort?:string,descending?:bool,page?:int,profile?:string,destination?:string} $changes */
    public function with(array $changes): self
    {
        return new self(
            $changes['period'] ?? $this->period,
            $changes['caller'] ?? $this->caller,
            $changes['decision'] ?? $this->decision,
            $changes['level'] ?? $this->level,
            $changes['binding'] ?? $this->binding,
            $changes['search'] ?? $this->search,
            $changes['sort'] ?? $this->sort,
            $changes['descending'] ?? $this->descending,
            $changes['page'] ?? $this->page,
            $changes['profile'] ?? $this->profile,
            $changes['destination'] ?? $this->destination,
        );
    }

    public function withPage(int $page): self
    {
        return $this->with(['page' => max(1, $page)]);
    }

    /** Sorting by the current column again reverses the direction; a new column starts with its highest value, a text with A. */
    public function withSort(string $sort): self
    {
        return $this->with(['sort' => $sort, 'descending' => $sort === $this->sort ? !$this->descending : !in_array($sort, self::ASCENDING, true), 'page' => 1]);
    }

    public function withPeriod(Period $period): self
    {
        return $this->with(['period' => $period, 'page' => 1]);
    }

    /** The same period without any filter, sort or page. */
    public function reset(): self
    {
        return new self($this->period);
    }

    /**
     * The same period with the filters that another view offers as well. Search, sorting and page
     * stay behind: they mean something else there.
     *
     * @param list<string> $filters names of the filters that the other view has
     */
    public function keep(array $filters): self
    {
        $kept = static fn (string $name, string $value): string => in_array($name, $filters, true) ? $value : '';

        return new self(
            $this->period,
            $kept('caller', $this->caller),
            $kept('decision', $this->decision),
            $kept('level', $this->level),
            $kept('binding', $this->binding),
            profile: $kept('profile', $this->profile),
            destination: $kept('destination', $this->destination),
        );
    }

    public function filtered(): bool
    {
        return $this->filters() !== [];
    }

    /** @return array<string,string> the filters that select something, in the order in which an address names them */
    private function filters(): array
    {
        return array_filter(
            [
                'caller'      => $this->caller,
                'profile'     => $this->profile,
                'destination' => $this->destination,
                'decision'    => $this->decision,
                'level'       => $this->level,
                'binding'     => $this->binding,
                'search'      => $this->search,
            ],
            static fn (string $value): bool => $value !== '',
        );
    }

    private static function string(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
