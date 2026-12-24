<?php

/*
 * SPDX-License-Identifier: MIT
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard;

/** @internal */
interface DnsQueryInterface
{
    /**
     * Asks for the A (1) or AAAA (28) records of a name and returns the answer section as a name server gives it: with the
     * aliases that lead from this name to the addresses. An answer without records states that there are none. Without a valid
     * and complete answer a backend throws an exception or returns an answer that is not complete; both refuse the name.
     */
    public function query(string $absoluteFqdn, int $qtype): DnsAnswer;
}
