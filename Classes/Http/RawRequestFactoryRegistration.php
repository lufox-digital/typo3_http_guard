<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Http;

use Closure;
use Netresearch\HttpGuard\PolicyException;
use TYPO3\CMS\Core\Http\RequestFactory;

/** @internal */
final readonly class RawRequestFactoryRegistration
{
    /**
     * @param Closure(): mixed  $factory
     * @param Closure(): mixed  $psrFactory
     * @param ActivePolicy|null $policy     for the request factory; missing in a container of a former release, see RawRequestGuardTrait
     */
    public function __construct(private Closure $factory, private Closure $psrFactory, public ?ActivePolicy $policy = null) {}

    public function assertValid(): void
    {
        RequestFactoryCompatibility::assertSupported();
        $expected = RequestFactoryCompatibility::replacementClass();
        $mapping  = $this->objectMapping(RequestFactory::class);
        if (!is_array($mapping) || ($mapping['className'] ?? null) !== $expected) {
            throw new PolicyException('configuration_invalid', RegistrationMessage::replacement($mapping, $expected));
        }
        $factory = ($this->factory)();
        if (!is_object($factory) || $factory::class !== $expected) {
            throw new PolicyException('configuration_invalid', RegistrationMessage::factory($factory, $expected));
        }
        // A PSR-17 factory of another package may take the interface over: it only creates request objects.
        $psrFactory = ($this->psrFactory)();
        if ($psrFactory instanceof RequestFactory && $psrFactory !== $factory) {
            throw new PolicyException('configuration_invalid', RegistrationMessage::psrFactory($psrFactory));
        }
    }

    /** Whether the entry of ext_localconf.php of HTTP Guard is missing: TYPO3 loads that file later, or something removed the entry. */
    public function outstanding(): bool
    {
        return $this->objectMapping(RequestFactory::class) === null;
    }

    private function objectMapping(string $class): mixed
    {
        $configuration = $GLOBALS['TYPO3_CONF_VARS'] ?? null;
        if (!is_array($configuration)) {
            return null;
        }
        $system = $configuration['SYS'] ?? null;
        if (!is_array($system)) {
            return null;
        }
        $objects = $system['Objects'] ?? null;
        if (!is_array($objects)) {
            return null;
        }

        return $objects[$class] ?? null;
    }
}
