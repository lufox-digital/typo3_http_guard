<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit;

use GuzzleHttp\Client;
use Netresearch\HttpGuard\GuardConfig;
use Netresearch\HttpGuard\Transport\ObservedRequest;
use Netresearch\NrHttpGuard\Configuration\GlobalHttpDefaults;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GlobalHttpDefaultsTest extends TestCase
{
    public function testCoreDefaultsAreBoundBeforeClientConstruction(): void
    {
        $http   = ['allow_redirects' => ['max' => 5, 'strict' => false], 'timeout' => 0];
        $result = (new GlobalHttpDefaults())->apply($http, GuardConfig::fromArray(['redirects' => ['max' => 2]]));
        self::assertSame(['max' => 2, 'strict' => false], $result['allow_redirects']);
        self::assertSame(0, $result['timeout']);
    }

    public function testExplicitOperatorLimitIsNotSilentlyClamped(): void
    {
        $http = ['allow_redirects' => ['max' => 7, 'strict' => true]];
        self::assertSame(
            $http,
            (new GlobalHttpDefaults())->apply($http, GuardConfig::fromArray(['redirects' => ['max' => 2]])),
        );
    }

    public function testUnprotectedModesRetainOriginalDefaults(): void
    {
        $http = ['allow_redirects' => ['max' => 5, 'strict' => false]];
        foreach ([['disabled', 0], ['observe', 2], ['observe', 1]] as [$mode, $maximum]) {
            self::assertSame(
                $http,
                (new GlobalHttpDefaults())->apply(
                    $http,
                    GuardConfig::fromArray(['mode' => $mode, 'redirects' => ['max' => $maximum]]),
                ),
            );
        }
    }

    /**
     * Where enforce mode switches the Core default off, observe mode keeps following as that default does
     * and marks the setting, so that the guard does not report it as a setting of the caller.
     */
    #[DataProvider('observedCoreDefaults')]
    public function testObserveModeMarksTheCoreDefaultThatEnforceModeSwitchesOff(array $http, bool $marked): void
    {
        $result = (new GlobalHttpDefaults())->apply($http + ['timeout' => 3], GuardConfig::fromArray(['mode' => 'observe', 'redirects' => ['max' => 0]]));
        self::assertSame(3, $result['timeout']);
        if ($marked) {
            // Every value the setting had stays, and Guzzle completes the rest when a request is sent.
            $before   = $http['allow_redirects'] ?? true;
            $settings = array_intersect_key($result['allow_redirects'], array_flip(['max', 'strict', 'referer', 'protocols', 'on_redirect', 'track_redirects']));
            self::assertSame($before === true ? [] : $before, $settings);
            self::assertTrue(ObservedRequest::unfollowedInEnforceMode($result['allow_redirects']));
            self::assertTrue(ObservedRequest::unfollowedInEnforceMode($result['allow_redirects'] + (new Client())->getConfig('allow_redirects')), 'Guzzle completes the setting');
            self::assertFalse(ObservedRequest::unfollowedInEnforceMode(array_merge($result['allow_redirects'], ['max' => 2])));
        } else {
            self::assertSame($http['allow_redirects'], $result['allow_redirects']);
        }
    }

    /** @return iterable<string, array{array<string,mixed>, bool}> */
    public static function observedCoreDefaults(): iterable
    {
        yield 'Core default' => [['allow_redirects' => ['max' => 5, 'strict' => false]], true];
        yield 'missing' => [[], true];
        yield 'true' => [['allow_redirects' => true], true];
        yield 'null, which Guzzle drops' => [['allow_redirects' => null], false];
        yield 'false' => [['allow_redirects' => false], false];
        yield 'operator setting' => [['allow_redirects' => ['max' => 3, 'strict' => true]], false];
    }

    public function testZeroPolicyDefaultDisablesFollowing(): void
    {
        self::assertFalse(
            (new GlobalHttpDefaults())->apply([], GuardConfig::fromArray(['redirects' => ['max' => 0]]))['allow_redirects'],
        );
    }

    public function testLargerPolicyLimitDoesNotWeakenTheCoreDefault(): void
    {
        $http = ['allow_redirects' => ['max' => 5, 'strict' => false]];
        self::assertSame(
            $http,
            (new GlobalHttpDefaults())->apply($http, GuardConfig::fromArray(['redirects' => ['max' => 10]])),
        );
    }

    #[DataProvider('explicitDefaultValues')]
    public function testExplicitCoreDefaultValuesAreBoundToPolicy(
        ?bool $value,
        int $maximum,
        array|false $expected,
    ): void {
        $http   = ['allow_redirects' => $value, 'timeout' => 3];
        $result = (new GlobalHttpDefaults())->apply($http, GuardConfig::fromArray(['redirects' => ['max' => $maximum]]));
        self::assertSame($expected, $result['allow_redirects']);
        self::assertSame(3, $result['timeout']);
    }

    /** @return iterable<string, array{?bool, int, array|false}> */
    public static function explicitDefaultValues(): iterable
    {
        yield 'true follows the policy limit' => [true, 2, ['max' => 2, 'strict' => false]];
        yield 'null follows the policy limit' => [null, 2, ['max' => 2, 'strict' => false]];
        yield 'true with following disabled' => [true, 0, false];
        yield 'null with following disabled' => [null, 0, false];
        yield 'explicit false stays disabled' => [false, 2, false];
    }
}
