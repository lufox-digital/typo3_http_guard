<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Backend\View;

use Netresearch\NrHttpGuard\Analysis\Destination;
use Netresearch\NrHttpGuard\Analysis\Reason;
use Netresearch\NrHttpGuard\Analysis\RiskAssessor;
use Netresearch\NrHttpGuard\Analysis\RiskFactor;
use Netresearch\NrHttpGuard\Analysis\SubjectReport;
use Netresearch\NrHttpGuard\Statistics\StatisticsEntry;

/**
 * Names and explanations of what the analysis reports: reasons, levels, extensions and
 * destinations. A reason is named so that it can be understood without knowing its code.
 *
 * @internal
 *
 * @phpstan-type Name array{name:string,code:bool,badge:string,detail:string}
 */
final readonly class Wording
{
    /** Names listed in a sentence before the rest is only counted. */
    private const LISTED = 3;

    /** Reasons with other causes when the decision is about a connection that is not HTTP. */
    private const CONNECTION = ['endpoint_mismatch', 'grant_invalid', 'invalid_target', 'option_forbidden', 'resolution_unverified', 'transport_unsupported'];

    /** Reasons that call for another step when the decision names a profile: it exists already. */
    private const BOUND = [Reason::ADDRESS_MIXED, Reason::ADDRESS_LOCAL, Reason::ADDRESS_INTERNAL];

    /** Address classes that no profile can allow, although the advice for their reason is a profile. */
    private const NEVER = ['link_local', 'unspecified_or_this_network'];

    public function __construct(private LabelsInterface $labels) {}

    /** @param string $reason reason as in Reason::of() */
    public function reason(string $reason): string
    {
        return $this->labels->get('reason.' . $reason . '.name', Reason::code($reason));
    }

    /** @param bool $connection whether the decision is about a connection that is not HTTP */
    public function happened(string $reason, bool $connection = false): string
    {
        return $this->labels->get('reason.' . $reason . ($connection && in_array($reason, self::CONNECTION, true) ? '.connection' : '') . '.what');
    }

    /**
     * @param bool   $connection   whether the decision is about a connection that is not HTTP
     * @param bool   $bound        whether the decision names a profile
     * @param string $addressClass class of a forbidden address, an empty string when it is not known
     */
    public function advice(string $reason, bool $connection = false, bool $bound = false, string $addressClass = ''): string
    {
        $case = match (true) {
            $connection && in_array($reason, self::CONNECTION, true) => '.connection',
            in_array($addressClass, self::NEVER, true)               => '.never',
            $bound && in_array($reason, self::BOUND, true)           => '.bound',
            default                                                  => '',
        };

        return $this->labels->get('reason.' . $reason . $case . '.next');
    }

    /** @return array<string,string> reason => name, for the search of the list of violations */
    public function reasons(): array
    {
        $names = [];
        foreach (Reason::ALL as $reason) {
            $names[$reason] = $this->reason($reason);
        }

        return $names;
    }

    public function level(string $level): string
    {
        return $this->labels->get('level.' . $level, $level);
    }

    /** What a level is based on: a violated rule, or a hint about allowed requests. */
    public function factor(RiskFactor $factor): string
    {
        return $this->hint($factor) ? $this->labels->get('hint.' . $factor->id) : $this->reason($factor->id);
    }

    /** A factor with the number of its decisions. */
    public function evidence(RiskFactor $factor): string
    {
        return $this->hint($factor)
            ? $this->labels->format('factor.hint', [$this->factor($factor), $this->labels->number($factor->sent)])
            : $this->labels->format('factor.reason', [$this->factor($factor), $this->labels->number($factor->blocked), $this->labels->number($factor->sent)]);
    }

    /**
     * @param string $kind SubjectReport::KIND_* value
     *
     * @return Name
     */
    public function caller(string $caller, string $kind, string $title): array
    {
        return match ($kind) {
            SubjectReport::KIND_UNKNOWN, SubjectReport::KIND_PROJECT => [
                'name'   => $this->labels->get('caller.' . $kind),
                'code'   => false,
                'badge'  => '',
                'detail' => $this->labels->get('caller.' . $kind . '.detail'),
            ],
            SubjectReport::KIND_CORE    => ['name' => $caller, 'code' => true, 'badge' => '', 'detail' => $this->labels->get('kind.core') . ($title === '' ? '' : ': ' . $title)],
            SubjectReport::KIND_LIBRARY => ['name' => $caller, 'code' => true, 'badge' => '', 'detail' => $this->labels->get('kind.library')],
            default                     => ['name' => $caller, 'code' => true, 'badge' => '', 'detail' => $title],
        };
    }

    /** @return Name */
    public function destination(Destination $destination): array
    {
        if ($destination->named()) {
            return [
                'name'   => $destination->address(),
                'code'   => true,
                'badge'  => $destination->mode === StatisticsEntry::HOST_HMAC ? $this->labels->get('badge.pseudonym') : '',
                'detail' => '',
            ];
        }
        // Without a scheme the guard stopped the request before it had read the destination.
        $key = match (true) {
            $destination->mode === StatisticsEntry::HOST_FOLDED => 'destination.folded',
            $destination->scheme === ''                         => 'destination.unknown',
            default                                             => 'destination.none',
        };

        return ['name' => $this->labels->get($key), 'code' => false, 'badge' => '', 'detail' => $this->labels->get($key . '.detail')];
    }

    /**
     * The most frequent names with their counts, then how many more there are.
     *
     * @param array<string,int> $counts name => decisions
     */
    public function ranking(array $counts): string
    {
        arsort($counts, SORT_NUMERIC);
        $items = [];
        foreach (array_slice($counts, 0, self::LISTED, true) as $name => $count) {
            $items[] = $this->labels->format('list.item', [(string) $name, $this->labels->number($count)]);
        }
        $more = count($counts) - count($items);

        return implode(', ', $items) . ($more > 0 ? ' ' . $this->labels->format('list.more', [$this->labels->number($more)]) : '');
    }

    /** Hints concern requests that the policy allowed; everything else is a violated rule. */
    private function hint(RiskFactor $factor): bool
    {
        return in_array($factor->id, [RiskAssessor::HINT_CLEARTEXT, RiskAssessor::HINT_DESTINATIONS, RiskAssessor::HINT_REVIEW, RiskAssessor::HINT_PORT], true);
    }
}
