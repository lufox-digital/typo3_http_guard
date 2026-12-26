<?php

/*
 * SPDX-License-Identifier: MIT
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard;

use SensitiveParameter;
use WeakMap;

/**
 * User name and password of one file-transfer account.
 *
 * Both values reach the control connection as command arguments. A control character would start
 * a second command, so the constructor rejects every one of them.
 *
 * The values are no properties of the object. A dump, an export, an array cast or an encoder of
 * the object, or of an object that holds it, therefore finds nothing.
 *
 * @api
 */
final class TransferCredentials
{
    /** @var WeakMap<self,array{string,string}>|null User name and password by instance */
    private static ?WeakMap $values = null;

    /** @throws PolicyException for an empty user name, a value that is too long or one with a control character */
    public function __construct(#[SensitiveParameter] string $username, #[SensitiveParameter] string $password)
    {
        if ($username === '' || strlen($username) > 255 || strlen($password) > 1024 || preg_match('/[\x00-\x1f\x7f]/', $username . $password) === 1) {
            throw new PolicyException('option_forbidden');
        }
        self::$values ??= new WeakMap();
        self::$values[$this] = [$username, $password];
    }

    public function username(): string
    {
        return $this->values()[0];
    }

    public function password(): string
    {
        return $this->values()[1];
    }

    /** @return array{username:string,password:string} */
    public function __debugInfo(): array
    {
        return ['username' => '[redacted]', 'password' => '[redacted]'];
    }

    public function __serialize(): array
    {
        throw new PolicyException('option_forbidden');
    }

    /** @param array<array-key,mixed> $data */
    public function __unserialize(array $data): void
    {
        throw new PolicyException('option_forbidden');
    }

    /** A copy would be an instance without values. */
    private function __clone() {}

    /** @return array{string,string} */
    private function values(): array
    {
        // An instance created around the constructor holds nothing.
        return self::$values[$this] ?? throw new PolicyException('option_forbidden');
    }
}
