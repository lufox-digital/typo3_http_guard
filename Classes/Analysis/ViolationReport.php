<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Analysis;

/** @internal The policy violations of one extension with one destination for one reason. */
final readonly class ViolationReport
{
    /**
     * @param string       $caller       recorded caller label
     * @param string       $kind         SubjectReport::KIND_* value of the caller
     * @param string       $title        title of the package, if any
     * @param string       $reason       the violated rule as in Reason::of()
     * @param string       $addressClass recorded class of a forbidden address, otherwise an empty string
     * @param string       $profile      profile the client was bound to, or an empty string
     * @param string       $level        RiskAssessor::LEVEL_* value
     * @param int          $wouldDeny    requests sent although they violated a rule
     * @param int          $unverifiable requests sent although they could not be checked
     * @param int          $blockedUntil time of the last blocked request, 0 when none was blocked
     * @param int          $sentSince    time of the first request that was sent anyway, 0 when there is none
     * @param int          $sentUntil    time of the last request that was sent anyway, 0 when there is none
     * @param list<string> $profiles     profiles with this destination as their address, when the decision names none
     */
    public function __construct(
        public string $caller,
        public string $kind,
        public string $title,
        public Destination $destination,
        public string $reason,
        public string $addressClass,
        public string $profile,
        public string $level,
        public int $blocked,
        public int $wouldDeny,
        public int $unverifiable,
        public int $firstSeen,
        public int $lastSeen,
        public int $blockedUntil = 0,
        public int $sentSince = 0,
        public int $sentUntil = 0,
        public array $profiles = [],
    ) {}

    public function sentAnyway(): int
    {
        return $this->wouldDeny + $this->unverifiable;
    }

    public function total(): int
    {
        return $this->blocked + $this->sentAnyway();
    }

    public function rank(): int
    {
        return RiskAssessor::rank($this->level);
    }
}
