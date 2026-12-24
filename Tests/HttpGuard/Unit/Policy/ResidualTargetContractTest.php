<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Tests\Unit\Policy;

use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Uri;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\HttpGuard\TargetNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ResidualTargetContractTest extends TestCase
{
    public function testNormalizationAcceptsTheExactRawUriLengthLimit(): void
    {
        $prefix = 'https://api.example/';
        $raw    = $prefix . str_repeat('p', 8192 - strlen($prefix));
        self::assertSame(8192, strlen($raw));
        $target = (new TargetNormalizer())->normalize(new Request('GET', $raw));
        self::assertSame($raw, (string) $target->canonicalRequest->getUri());
    }

    public function testHostHeaderCannotHideTrailingDataAfterAnOtherwiseMatchingPort(): void
    {
        $this->expectException(PolicyException::class);
        $this->expectExceptionMessage('authority_mismatch');
        (new TargetNormalizer())->normalize(
            new Request('GET', 'https://api.example', ['Host' => 'api.example:443:trailing']),
        );
    }

    #[DataProvider('numericLabels')]
    public function testNumericDnsLabelsRemainNamesInsteadOfBecomingAddressLiterals(string $host): void
    {
        $target = (new TargetNormalizer())->normalize(new Request('GET', 'https://' . $host));
        self::assertSame($host, $target->host);
        self::assertNull($target->literalIp);
    }

    /** @return iterable<string,array{string}> */
    public static function numericLabels(): iterable
    {
        yield 'numeric suffix' => ['api.123'];
        yield 'numeric prefix' => ['123.api'];
    }

    #[DataProvider('nonDefaultPorts')]
    public function testCanonicalRequestRetainsPortsThatAreNotDefaultForItsScheme(string $scheme, int $port): void
    {
        $uri    = $scheme . '://api.example:' . $port;
        $target = (new TargetNormalizer())->normalize(new Request('GET', $uri));
        self::assertSame($port, $target->port);
        self::assertSame($port, $target->canonicalRequest->getUri()->getPort());
        self::assertSame($uri, (string) $target->canonicalRequest->getUri());
        self::assertSame('api.example:' . $port, $target->canonicalRequest->getHeaderLine('Host'));
    }

    /** @return iterable<string,array{string,int}> */
    public static function nonDefaultPorts(): iterable
    {
        yield 'HTTP uses HTTPS port' => ['http', 443];
        yield 'HTTPS uses HTTP port' => ['https', 80];
        yield 'below HTTPS default' => ['https', 442];
        yield 'above HTTPS default' => ['https', 444];
        yield 'below HTTP default' => ['http', 79];
        yield 'above HTTP default' => ['http', 81];
    }

    #[DataProvider('urlsWithFragments')]
    public function testAFragmentIsNotPartOfTheTarget(string $url, string $target): void
    {
        self::assertSame($target, TargetNormalizer::withoutFragment($url));
        (new TargetNormalizer())->assertRawUri(TargetNormalizer::withoutFragment($url));
        $normalized = (new TargetNormalizer())->normalize(new Request('GET', $url));
        self::assertSame('api.example', $normalized->host);
        self::assertSame($target, (string) $normalized->canonicalRequest->getUri());
    }

    /** @return iterable<string,array{string,string}> */
    public static function urlsWithFragments(): iterable
    {
        yield 'none' => ['https://api.example/a?b=c', 'https://api.example/a?b=c'];
        yield 'anchor' => ['https://api.example/a?b=c#part', 'https://api.example/a?b=c'];
        yield 'empty' => ['https://api.example/a#', 'https://api.example/a'];
        yield 'more than one number sign' => ['https://api.example/a#b#c', 'https://api.example/a'];
        yield 'what looks like another authority' => ['https://api.example#@erp.test/', 'https://api.example'];
        yield 'what looks like another URL' => ['https://api.example/#https://erp.test/', 'https://api.example/'];
        yield 'characters that a target may not have' => ["https://api.example/a#b\\c d\t", 'https://api.example/a'];
    }

    public function testAnEncodedNumberSignIsPartOfTheTarget(): void
    {
        self::assertSame('https://api.example/a%23b', TargetNormalizer::withoutFragment('https://api.example/a%23b'));
        $target = (new TargetNormalizer())->normalize(new Request('GET', 'https://api.example/a%23b'));
        self::assertSame('https://api.example/a%23b', (string) $target->canonicalRequest->getUri());
    }

    public function testAUriThatKeepsItsFragmentIsRefused(): void
    {
        $uri = new class ('https://api.example/a#part') extends Uri {
            public function withFragment($fragment): \Psr\Http\Message\UriInterface
            {
                return $this;
            }
        };
        $this->expectException(PolicyException::class);
        $this->expectExceptionMessage('invalid_target');
        (new TargetNormalizer())->normalize(new Request('GET', $uri));
    }

    public function testUriObjectCannotHideMalformedRawAuthorityFromNormalization(): void
    {
        $uri = new class ('https://api.example') extends Uri {
            public function __toString(): string
            {
                return 'https:api.example';
            }
        };
        $this->expectException(PolicyException::class);
        $this->expectExceptionMessage('invalid_target');
        (new TargetNormalizer())->normalize(new Request('GET', $uri));
    }

    public function testRawUriRequiresAuthorityImmediatelyAfterItsScheme(): void
    {
        $this->expectException(PolicyException::class);
        $this->expectExceptionMessage('invalid_target');
        (new TargetNormalizer())->assertRawUri('https:api.example');
    }

    #[DataProvider('malformedIpv6Hosts')]
    public function testMalformedIpv6ReturnsTheBoundedPolicyFailure(string $host): void
    {
        $this->expectException(PolicyException::class);
        $this->expectExceptionMessage('invalid_target');
        TargetNormalizer::host($host);
    }

    /** @return iterable<string,array{string}> */
    public static function malformedIpv6Hosts(): iterable
    {
        yield 'unbracketed' => ['2001:db8:::1'];
        yield 'bracketed' => ['[2001:db8:::1]'];
        yield 'embedded NUL' => ["2001:db8::\x00"];
    }

    #[DataProvider('backslashHosts')]
    public function testEveryBackslashInAHostReturnsTheBoundedPolicyFailure(string $host): void
    {
        $this->expectException(PolicyException::class);
        $this->expectExceptionMessage('invalid_target');
        TargetNormalizer::host($host);
    }

    /** @return iterable<string,array{string}> */
    public static function backslashHosts(): iterable
    {
        yield 'single in name' => ['api\\example'];
        yield 'single leading' => ['\\api.example'];
        yield 'single trailing' => ['api.example\\'];
        yield 'single before dot' => ['api\\.example'];
        yield 'single in bracketed literal' => ['[2001:db8::1\\]'];
        yield 'single in unbracketed literal' => ['2001:db8::1\\'];
        yield 'single in numeric host' => ['127.0.0.1\\'];
        yield 'doubled' => ['api\\\\example'];
    }

    public function testPsrRequestHostHeaderCannotHideATrailingLineFeed(): void
    {
        $request = $this->createMock(\Psr\Http\Message\RequestInterface::class);
        $request->method('getUri')->willReturn(new Uri('https://api.example'));
        $request->method('getMethod')->willReturn('GET');
        $request->method('getHeader')->willReturn(["api.example:443\n"]);
        $request->expects(self::never())->method('withUri');
        $this->expectException(PolicyException::class);
        $this->expectExceptionMessage('authority_mismatch');
        (new TargetNormalizer())->normalize($request);
    }

    /** No URI object can be created from such a string, and the exception of that attempt would contain it. */
    public function testARawUrlHasToBeValidUtf8(): void
    {
        $normalizer = new TargetNormalizer();
        $normalizer->assertRawUri('https://api.example/prices-in-€?name=Müller');
        foreach (["https://api.example/\xFF", "https://api.example/?name=M\xFCller", "https://api.example/\xE2\x82"] as $url) {
            try {
                $normalizer->assertRawUri($url);
                self::fail('Bytes that are no UTF-8 were accepted');
            } catch (PolicyException $refusal) {
                self::assertSame('invalid_target', $refusal->reasonCode());
            }
        }
    }
}
