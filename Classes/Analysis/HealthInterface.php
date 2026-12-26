<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Analysis;

/**
 * State of the guard itself, as the "doctor" diagnostic reports it.
 *
 * @internal
 *
 * @phpstan-type Health array{available:bool,configurationValid:bool,mode:string,policyRevision:string,protected:bool,reasonCode:string,cause:string,tlsVerificationNotRequired:bool,proxyVariables:list<string>,refusedHttpSettings:list<string>}
 */
interface HealthInterface
{
    /**
     * "available" is false when the diagnostic itself failed; the other values are then empty.
     * "configurationValid" is false when the guard is not set up correctly; "cause" then says in English what is wrong.
     *
     * @return Health
     */
    public function report(): array;
}
