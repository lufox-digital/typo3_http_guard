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
use ReflectionException;
use ReflectionMethod;

/** @internal A lease can allocate one native handle, including during SDK retry or preparation callbacks. */
final class SingleUseCurlFactory implements CurlFactoryInterface
{
    private bool $created             = false;
    private ?PolicyException $refusal = null;

    /** @param LimitedBody|null $limited the body of a Public Fetch, which counts the header lines */
    public function __construct(private readonly CurlFactoryInterface $factory, private readonly ?LimitedBody $limited = null) {}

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
        if ($this->limited instanceof LimitedBody && !$this->countHeaders($easy, $easy->handle, $this->limited)) {
            $this->factory->release($easy);

            throw $this->refuse('Public Fetch cannot limit the headers of an answer with this version of Guzzle.');
        }

        return $easy;
    }

    /**
     * Puts the limits of a Public Fetch before the function with which Guzzle takes the header lines. Guzzle does not hand
     * this function out, so the guard asks its private method for it. A Guzzle without the method sends no Public Fetch.
     */
    private function countHeaders(EasyHandle $easy, CurlHandle $handle, LimitedBody $limited): bool
    {
        try {
            $guzzle = (new ReflectionMethod($this->factory, 'createHeaderFn'))->invoke($this->factory, $easy);
        } catch (ReflectionException) {
            return false;
        }

        return is_callable($guzzle) && curl_setopt($handle, CURLOPT_HEADERFUNCTION, $limited->countHeaders($guzzle));
    }

    /** The refusal with which the guard ends the native attempt: of a handle here, or of the connected address. */
    public function refuse(string $explanation = ''): PolicyException
    {
        return $this->refusal = new PolicyException('transport_unsupported', $explanation);
    }

    /** Whether the guard raised the refusal, rather than code of the caller that Guzzle runs. */
    public function refusedWith(PolicyException $error): bool
    {
        return $error === $this->refusal;
    }

    public function release(EasyHandle $easy): void
    {
        $this->factory->release($easy);
    }
}
