<?php

/*
 * SPDX-License-Identifier: MIT
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Client;

use GuzzleHttp\Exception\InvalidArgumentException as GuzzleInvalidArgumentException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request;
use InvalidArgumentException;
use Netresearch\HttpGuard\OutboundPolicyExceptionInterface;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\HttpGuard\PublicFetchClientInterface;
use Netresearch\HttpGuard\PublicFetchLimitException;
use Netresearch\HttpGuard\PublicFetchLimits;
use Netresearch\HttpGuard\Transport\LimitedBody;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;
use RuntimeException;

/** @internal */
final readonly class PublicFetchClient implements PublicFetchClientInterface
{
    public function __construct(private GuardedClientBinding $binding, private int $maxRedirects) {}

    public function fetch(
        UriInterface $uri,
        string $method = 'GET',
        PublicFetchLimits $limits = new PublicFetchLimits(),
    ): ResponseInterface {
        if (!in_array($method, ['GET', 'HEAD'], true)) {
            throw new PolicyException('option_forbidden', 'Public Fetch sends GET and HEAD requests only.');
        }
        $request = new Request(
            $method,
            $uri,
            ['Accept' => '*/*', 'Accept-Encoding' => 'gzip, deflate', 'User-Agent' => 'HTTP-Guard-PublicFetch/0.2'],
        );
        $body = new LimitedBody($limits);
        try {
            $response = $this->binding->client->send(
                $request,
                [
                    'http_errors'     => false,
                    'allow_redirects' => ['max' => $this->maxRedirects, 'strict' => true, 'referer' => false, 'protocols' => ['http', 'https']],
                    'sink'            => $body,
                    // The setting HTTP.stream of TYPO3 would let Guzzle return the answer without the sink and its limits.
                    'stream'     => false,
                    'on_headers' => $body->assertOneCoding(...),
                ],
            );
        } catch (OutboundPolicyExceptionInterface $refusal) {
            throw $refusal;
        } catch (InvalidArgumentException $failure) {
            // Guzzle 7 passes on what its URL object says about the invalid Location of a redirect, which is no exception of a client.
            throw $body->violation($failure) ?? new GuzzleInvalidArgumentException('Public Fetch: ' . $failure->getMessage(), 0, $failure);
        } catch (ClientExceptionInterface|RuntimeException $failure) {
            // Guzzle 7 passes on that the answer cannot be stored, for example because the disk is full. That is no exception of a client either.
            throw $body->violation($failure) ?? ($failure instanceof ClientExceptionInterface ? $failure : new RequestException('Public Fetch: ' . $failure->getMessage(), $request, previous: $failure));
        }
        // Not every handler reports an error when a sink takes less than it offers.
        $violation = $body->violation();
        if ($violation instanceof PublicFetchLimitException) {
            throw $violation;
        }

        return $response;
    }
}
