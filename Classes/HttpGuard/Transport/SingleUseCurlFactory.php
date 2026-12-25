<?php

/*
 * SPDX-License-Identifier: MIT
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Transport;

use CurlHandle;
use GuzzleHttp\Handler\CurlFactoryInterface;
use GuzzleHttp\Handler\EasyHandle;
use Netresearch\HttpGuard\PolicyException;
use Psr\Http\Message\RequestInterface;

/** @internal A lease can allocate one native handle, including during SDK retry or preparation callbacks. */
final class SingleUseCurlFactory implements CurlFactoryInterface
{
    private bool $created             = false;
    private ?PolicyException $refusal = null;
    private ?CurlHandle $handle       = null;
    private int $headerBytes          = 0;

    public function __construct(private readonly CurlFactoryInterface $factory) {}

    /** @param array<array-key,mixed> $options */
    public function create(RequestInterface $request, array $options): EasyHandle
    {
        if ($this->created) {
            throw $this->refuse();
        }
        // Consume the attempt before body preparation can reenter or fail.
        $this->created = true;
        $easy          = $this->factory->create($request, $options);
        // PHP 8.2 and 8.3 without thread safety switch on the process-wide DNS cache of libcurl for each
        // handle they create. libcurl 7.59.x and 7.60.x then keep an address that earlier curl code of the
        // process cached for the host and port instead of the CURLOPT_RESOLVE pin. Guzzle accepts the option
        // only on the handle, which it adds to the multi handle afterwards. From libcurl 7.62.0 and PHP 8.4
        // the option has no effect.
        if (!$easy->handle instanceof CurlHandle || !curl_setopt($easy->handle, CURLOPT_DNS_USE_GLOBAL_CACHE, false)) {
            $this->factory->release($easy);

            throw $this->refuse();
        }
        $this->handle = $easy->handle;

        return $easy;
    }

    /** The size of all header lines that the native handle has received, also after its release. */
    public function headerBytes(): int
    {
        if ($this->handle instanceof CurlHandle) {
            $this->headerBytes = curl_getinfo($this->handle, CURLINFO_HEADER_SIZE);
        }

        return $this->headerBytes;
    }

    /** The refusal with which the guard ends the native attempt: of a handle here, or of the connected address. */
    public function refuse(): PolicyException
    {
        return $this->refusal = new PolicyException('transport_unsupported');
    }

    /** Whether the guard raised the refusal, rather than code of the caller that Guzzle runs. */
    public function refusedWith(PolicyException $error): bool
    {
        return $error === $this->refusal;
    }

    public function release(EasyHandle $easy): void
    {
        $this->headerBytes();
        $this->handle = null;
        $this->factory->release($easy);
    }
}
