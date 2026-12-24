<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Tests\Unit\Policy;

use LogicException;
use Netresearch\HttpGuard\{ClientScope, EndpointGrant, GuardConfig, PolicyException, PolicyRegistry, SystemClock};
use Netresearch\HttpGuard\Transport\{InvocationRegistry, InvocationToken, RequestEnvelope};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * Grants, scopes, tokens and envelopes count only as the object that a registry issued.
 * A stored copy must neither leave the process nor come back.
 */
final class OwnedObjectSerializationTest extends TestCase
{
    /** @param class-string<Throwable> $refusal */
    #[DataProvider('ownedObjects')]
    public function testOwnedObjectCannotBeSerialized(object $owned, string $refusal, string $message): void
    {
        $this->expectException($refusal);
        $this->expectExceptionMessage($message);
        serialize($owned);
    }

    /** @param class-string<Throwable> $refusal */
    #[DataProvider('ownedObjects')]
    public function testOwnedObjectCannotBeReadBack(object $owned, string $refusal, string $message): void
    {
        $this->expectException($refusal);
        $this->expectExceptionMessage($message);
        // The text names only a class of this test and holds no value.
        // nosemgrep: php.lang.security.unserialize-use.unserialize-use
        unserialize(sprintf('O:%d:"%s":0:{}', strlen($owned::class), $owned::class));
    }

    public static function ownedObjects(): iterable
    {
        $config = GuardConfig::fromArray(['endpoints' => ['erp' => [
            'origin'       => 'https://erp.internal:8443',
            'allowedCidrs' => ['10.23.4.0/24'],
            'methods'      => ['POST'],
            'purpose'      => 'orders',
            'owner'        => 'ERP maintainers',
            'expiresAt'    => '2026-10-08T00:00:02Z',
        ]]]);
        $context            = (new PolicyRegistry($config, new SystemClock()))->newContext('erp');
        [$envelope, $token] = (new InvocationRegistry())->open($context, 'https://erp.internal:8443', 'https', null);

        yield EndpointGrant::class => [$context->endpointGrant, PolicyException::class, 'grant_invalid'];
        yield ClientScope::class => [$context->clientScope, PolicyException::class, 'grant_invalid'];
        yield InvocationToken::class => [$token, LogicException::class, 'Guard context is not serializable'];
        yield RequestEnvelope::class => [$envelope, LogicException::class, 'Guard context is not serializable'];
    }
}
