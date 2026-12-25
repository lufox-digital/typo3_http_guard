<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Functional\Core;

use GuzzleHttp\Psr7\Request;
use Netresearch\HttpGuard\PolicyException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Client\ClientInterface;
use Psr\Log\LogLevel;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Log\Processor\IntrospectionProcessor;
use TYPO3\CMS\Core\Log\Writer\FileWriter;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/** The administrator guide has a command that finds the code behind a denied request in the log. Here is its filter, applied to a real record. */
final class CallerOfADenialTest extends FunctionalTestCase
{
    use CallersInTheLog;
    use RefusedRequests;

    private const LOG = 'typo3temp/var/log/denials.log';

    protected array $testExtensionsToLoad = ['netresearch/nr-http-guard', 'typo3conf/ext/nr_http_guard/Tests/Functional/Core/Fixtures/Extensions/other_extension'];

    protected array $configurationToUseInTestInstance = [
        'EXTCONF' => ['nr_http_guard' => ['endpoints' => ['orders' => [
            'origin'       => 'https://erp.example.org',
            'allowedCidrs' => ['10.23.4.12/32'],
            'methods'      => ['GET'],
            'purpose'      => 'Test',
            'owner'        => 'Test',
        ]]]],
        'LOG' => ['Netresearch' => ['HttpGuard' => [
            'writerConfiguration'    => [LogLevel::WARNING => [FileWriter::class => ['logFile' => self::LOG]]],
            'processorConfiguration' => [LogLevel::WARNING => [IntrospectionProcessor::class => ['appendFullBackTrace' => true]]],
        ]]],
    ];

    /** @param callable(self): mixed $request */
    #[Test]
    #[DataProvider('requests')]
    public function theFilterOfTheManualLeavesTheFileThatSentTheRequest(string $reason, callable $request): void
    {
        self::assertSame($reason, self::refusal(fn () => $request($this)));

        $events = self::events(self::LOG);
        foreach (self::callers($events[count($events) - 1]) as $page => $file) {
            self::assertSame(__FILE__, $file, $page);
        }
    }

    public static function requests(): iterable
    {
        yield 'request factory' => [PolicyException::ADDRESS_FORBIDDEN, static fn (self $test): mixed => $test->get(RequestFactory::class)->request(self::REFUSED)];
        yield 'client of the container' => [PolicyException::ADDRESS_FORBIDDEN, static fn (self $test): mixed => $test->get(ClientInterface::class)->sendRequest(new Request('GET', self::REFUSED))];
        yield 'lazy bound client' => [PolicyException::ENDPOINT_MISMATCH, static fn (self $test): mixed => $test->get('other_extension.orders')->sendRequest(new Request('DELETE', 'https://erp.example.org/orders/1'))];
    }
}
