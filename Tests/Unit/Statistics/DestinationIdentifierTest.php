<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit\Statistics;

use Netresearch\HttpGuard\DecisionEvent;
use Netresearch\HttpGuard\DecisionReporter;
use Netresearch\HttpGuard\GuardConfig;
use Netresearch\HttpGuard\SystemClock;
use Netresearch\NrHttpGuard\Configuration\ConfigurationLoader;
use Netresearch\NrHttpGuard\Statistics\DestinationIdentifier;
use Netresearch\NrHttpGuard\Statistics\StatisticsConfiguration;
use Netresearch\NrHttpGuard\Statistics\StatisticsEntry;
use Netresearch\NrHttpGuard\Statistics\StatisticsSettings;
use PHPUnit\Framework\TestCase;

final class DestinationIdentifierTest extends TestCase
{
    private const ENV = 'HTTP_GUARD_STATISTICS_TEST_KEY';

    private mixed $originalGlobals;
    private bool $hadGlobals;
    private string|false $originalEnv;

    protected function setUp(): void
    {
        $this->hadGlobals      = array_key_exists('TYPO3_CONF_VARS', $GLOBALS);
        $this->originalGlobals = $GLOBALS['TYPO3_CONF_VARS'] ?? null;
        $this->originalEnv     = getenv(self::ENV, true);
    }

    protected function tearDown(): void
    {
        if ($this->hadGlobals) {
            $GLOBALS['TYPO3_CONF_VARS'] = $this->originalGlobals;
        } else {
            unset($GLOBALS['TYPO3_CONF_VARS']);
        }
        putenv($this->originalEnv === false ? self::ENV : self::ENV . '=' . $this->originalEnv);
    }

    public function testPlainModeKeepsTheCanonicalHost(): void
    {
        $identifier = $this->identifier(['hostMode' => 'plain'], 'installation secret');
        self::assertSame(DestinationIdentifier::SOURCE_PLAIN, $identifier->source());
        self::assertSame(['api.example.org', StatisticsEntry::HOST_PLAIN], $identifier->identify('API.Example.ORG.'));
        self::assertSame(['2001:db8::1', StatisticsEntry::HOST_PLAIN], $identifier->identify('[2001:DB8:0:0:0:0:0:1]'));
        self::assertSame(['10.0.0.1', StatisticsEntry::HOST_PLAIN], $identifier->identify('10.0.0.1'));
    }

    public function testHashModeWithTheConfiguredKeyMatchesTheDecisionLogIdentifier(): void
    {
        putenv(self::ENV . '=operator key');
        $identifier     = $this->identifier(['hostHmacKeyEnv' => self::ENV], 'installation secret');
        [$value, $mode] = $identifier->identify('API.example.org');
        self::assertSame(DestinationIdentifier::SOURCE_ENV, $identifier->source());
        self::assertSame(StatisticsEntry::HOST_HMAC, $mode);
        self::assertSame(hash_hmac('sha256', 'api.example.org', 'operator key'), $value);

        // The kernel reporter writes the same identifier for the same host and key.
        $logged   = [];
        $reporter = new DecisionReporter(
            GuardConfig::fromArray(['logging' => ['allowedSampleRate' => 1, 'hostHmacKeyEnv' => self::ENV]]),
            new SystemClock(),
            static function (array $row) use (&$logged): void {
                $logged[] = $row;
            },
            'operator key',
        );
        $reporter->report(new DecisionEvent(1, '2026-10-09T12:00:00.000+00:00', 'enforce', 'allow', null, null, 'r', 'ordinary_global_unicast', 'https', 443, 'dns', str_repeat('a', 24), 'API.example.org'));
        self::assertSame($value, $logged[0]['host'] ?? null);
    }

    public function testHashModeWithoutAConfiguredKeyKeepsNoDestinationLikeTheDecisionLog(): void
    {
        $identifier = $this->identifier([], 'installation secret');
        self::assertSame(DestinationIdentifier::SOURCE_NONE, $identifier->source());
        self::assertSame(['', StatisticsEntry::HOST_NONE], $identifier->identify('api.example.org'));
        self::assertSame(['source' => 'none', 'keyAvailable' => false], $identifier->__debugInfo());
    }

    /** PHP-FPM passes a variable on only when its pool names it: the policy is complete, and still there is no key. */
    public function testAKeyThatDoesNotArriveInThisProcessIsToldApartFromTheDefault(): void
    {
        foreach ([self::ENV, self::ENV . '='] as $environment) {
            putenv($environment);
            foreach ([[false, 'installation secret'], [true, '']] as [$derive, $secret]) {
                $identifier = $this->identifier(['hostHmacKeyEnv' => self::ENV], $secret, $derive);
                self::assertSame(DestinationIdentifier::SOURCE_KEY_MISSING, $identifier->source());
                self::assertSame(DestinationIdentifier::SOURCE_KEY_MISSING, $identifier->source(), 'the answer of the first call is kept');
                self::assertSame(['', StatisticsEntry::HOST_NONE], $identifier->identify('api.example.org'));
                self::assertSame(['source' => 'missing', 'keyAvailable' => false], $identifier->__debugInfo());
            }
        }
    }

    public function testHashModeWithoutAConfiguredKeyDerivesOneFromTheEncryptionKeyWhenAskedTo(): void
    {
        putenv(self::ENV);
        foreach ([[], ['hostHmacKeyEnv' => self::ENV]] as $logging) {
            $identifier     = $this->identifier($logging, 'installation secret', true);
            [$value, $mode] = $identifier->identify('api.example.org');
            self::assertSame(DestinationIdentifier::SOURCE_DERIVED, $identifier->source());
            self::assertSame(StatisticsEntry::HOST_HMAC, $mode);
            self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', $value);
            self::assertNotSame(hash_hmac('sha256', 'api.example.org', 'installation secret'), $value, 'the encryption key itself is never the HMAC key');
            self::assertSame($value, $this->identifier($logging, 'installation secret', true)->identify('API.EXAMPLE.ORG')[0]);
            self::assertNotSame($value, $this->identifier($logging, 'another secret', true)->identify('api.example.org')[0]);
        }
    }

    public function testAnEmptyConfiguredKeyCountsLikeAMissingOne(): void
    {
        putenv(self::ENV . '=');
        self::assertSame(DestinationIdentifier::SOURCE_KEY_MISSING, $this->identifier(['hostHmacKeyEnv' => self::ENV], 'installation secret')->source());
        self::assertSame(DestinationIdentifier::SOURCE_DERIVED, $this->identifier(['hostHmacKeyEnv' => self::ENV], 'installation secret', true)->source());
    }

    public function testAConfiguredKeyAndPlainModeDoNotNeedTheSwitch(): void
    {
        putenv(self::ENV . '=operator key');
        self::assertSame(DestinationIdentifier::SOURCE_ENV, $this->identifier(['hostHmacKeyEnv' => self::ENV], 'installation secret', true)->source());
        self::assertSame(DestinationIdentifier::SOURCE_PLAIN, $this->identifier(['hostMode' => 'plain'], 'installation secret', true)->source());
        self::assertSame(DestinationIdentifier::SOURCE_PLAIN, $this->identifier(['hostMode' => 'plain'], '')->source());
    }

    public function testNothingIsKeptWithoutAnyKeyOrForUnusableHosts(): void
    {
        putenv(self::ENV);
        foreach ([null, '', 17] as $secret) {
            $identifier = $this->identifier([], $secret, true);
            self::assertSame(DestinationIdentifier::SOURCE_NONE, $identifier->source());
            self::assertSame(['', StatisticsEntry::HOST_NONE], $identifier->identify('api.example.org'));
        }
        $identifier = $this->identifier(['hostMode' => 'plain'], 'installation secret');
        foreach ([null, '', 'exa mple.org', 'bad_host', "evil.example\r\nX: y", '[not-ipv6]', str_repeat('a', 300)] as $host) {
            self::assertSame(['', StatisticsEntry::HOST_NONE], $identifier->identify($host), var_export($host, true));
        }
    }

    public function testAnInvalidGuardConfigurationYieldsNoIdentifierAndNoException(): void
    {
        $GLOBALS['TYPO3_CONF_VARS'] = ['EXTCONF' => ['nr_http_guard' => ['unknownKey' => true]], 'SYS' => ['encryptionKey' => 'installation secret']];
        $identifier                 = new DestinationIdentifier(new ConfigurationLoader(), StatisticsConfiguration::fixed(new StatisticsSettings(deriveDestinationKey: true)));
        self::assertSame(DestinationIdentifier::SOURCE_NONE, $identifier->source());
        self::assertSame(['', StatisticsEntry::HOST_NONE], $identifier->identify('api.example.org'));
    }

    public function testDebugOutputNeverContainsTheKey(): void
    {
        putenv(self::ENV . '=operator key');
        $identifier = $this->identifier(['hostHmacKeyEnv' => self::ENV], 'installation secret');
        $identifier->identify('api.example.org');
        $dump = print_r($identifier->__debugInfo(), true);
        self::assertSame(['source' => 'env', 'keyAvailable' => true], $identifier->__debugInfo());
        self::assertStringNotContainsString('operator key', $dump);
    }

    /** @param array<string,mixed> $logging */
    private function identifier(array $logging, mixed $encryptionKey, bool $derive = false): DestinationIdentifier
    {
        $GLOBALS['TYPO3_CONF_VARS'] = [
            'EXTCONF' => ['nr_http_guard' => ['logging' => $logging]],
            'SYS'     => ['encryptionKey' => $encryptionKey],
        ];

        return new DestinationIdentifier(new ConfigurationLoader(), StatisticsConfiguration::fixed(new StatisticsSettings(deriveDestinationKey: $derive)));
    }

    public function testTheKeyIsChosenOnceAndKeptForTheProcess(): void
    {
        putenv(self::ENV . '=operator key');
        $identifier = $this->identifier(['hostHmacKeyEnv' => self::ENV], 'installation secret');
        $first      = $identifier->identify('api.example.org');
        self::assertSame(hash_hmac('sha256', 'api.example.org', 'operator key'), $first[0]);

        putenv(self::ENV . '=rotated key');
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] = 'another secret';
        self::assertSame($first, $identifier->identify('API.example.org.'));
        putenv(self::ENV);
        self::assertSame($first, $identifier->identify('api.example.org'));
        self::assertSame(DestinationIdentifier::SOURCE_ENV, $identifier->source());
    }
}
