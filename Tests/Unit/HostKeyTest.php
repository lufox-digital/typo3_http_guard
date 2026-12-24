<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit;

use Netresearch\HttpGuard\GuardConfig;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\HttpGuard\TargetNormalizer;
use Netresearch\NrHttpGuard\Configuration\HostKey;
use Netresearch\NrHttpGuard\Tests\Fixtures\AdapterRuntimeFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/** Servers with different keys log different pseudonyms for the same host: their fingerprints show it. */
final class HostKeyTest extends TestCase
{
    private const VARIABLE = 'HTTP_GUARD_HOST_KEY_TEST';

    private ?AdapterRuntimeFixture $fixture = null;

    protected function tearDown(): void
    {
        $this->fixture?->restore();
        putenv(self::VARIABLE);
    }

    public function testTheFingerprintTellsKeysApart(): void
    {
        $config       = GuardConfig::fromArray(['logging' => ['hostHmacKeyEnv' => self::VARIABLE]]);
        $fingerprints = [];
        foreach (['key-of-server-A', 'key-of-server-B', ' key-of-server-A', '0'] as $key) {
            putenv(self::VARIABLE . '=' . $key);
            self::assertSame($key, HostKey::read($config));
            $fingerprint = HostKey::fingerprint($config);
            self::assertIsString($fingerprint);
            self::assertMatchesRegularExpression('/^[0-9a-f]{8}$/D', $fingerprint);
            self::assertSame($fingerprint, HostKey::fingerprint(GuardConfig::fromArray(['mode' => 'observe', 'logging' => ['hostHmacKeyEnv' => self::VARIABLE]])));
            $fingerprints[$key] = $fingerprint;
        }
        self::assertCount(4, array_unique($fingerprints));
        self::assertSame('ba0f1e84', $fingerprints['key-of-server-A'], 'Servers with different releases have to be comparable.');
    }

    /** @param array<string,mixed> $logging */
    #[DataProvider('unusedKeys')]
    public function testAKeyThatIsNotUsedHasNoFingerprint(array $logging, ?string $value): void
    {
        putenv($value === null ? self::VARIABLE : self::VARIABLE . '=' . $value);
        $config = GuardConfig::fromArray(['logging' => $logging]);
        self::assertNull(HostKey::read($config));
        self::assertNull(HostKey::fingerprint($config));
    }

    /** @return iterable<string,array{array<string,mixed>,?string}> */
    public static function unusedKeys(): iterable
    {
        yield 'no variable in the policy' => [[], 'private-key'];
        yield 'variable is not set' => [['hostHmacKeyEnv' => self::VARIABLE], null];
        yield 'variable is empty' => [['hostHmacKeyEnv' => self::VARIABLE], ''];
        yield 'hosts are logged in clear text' => [['hostHmacKeyEnv' => self::VARIABLE, 'hostMode' => 'plain'], 'private-key'];
    }

    /** With the text of a host, the output would show how the log names that host. */
    public function testTheTextBehindTheFingerprintIsNoHost(): void
    {
        $text = (new ReflectionClass(HostKey::class))->getConstant('TEXT');
        self::assertIsString($text);
        $this->expectException(PolicyException::class);
        TargetNormalizer::host($text);
    }

    public function testConfigCheckPrintsTheFingerprintAndNeverTheKey(): void
    {
        putenv(self::VARIABLE . '=private-key-of-this-server');
        $this->fixture = new AdapterRuntimeFixture(['logging' => ['hostHmacKeyEnv' => self::VARIABLE]]);
        $payload       = $this->fixture->diagnostics->configCheck()->payload;
        self::assertSame(HostKey::fingerprint($this->fixture->config), $payload['hostKeyFingerprint']);
        self::assertStringNotContainsString('private-key', json_encode($payload, JSON_THROW_ON_ERROR));
        putenv(self::VARIABLE);
        self::assertNull($this->fixture->diagnostics->configCheck()->payload['hostKeyFingerprint']);
    }
}
