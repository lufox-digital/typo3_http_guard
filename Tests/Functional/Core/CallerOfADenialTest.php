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
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Log\Processor\IntrospectionProcessor;
use TYPO3\CMS\Core\Log\Writer\FileWriter;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/** The administrator guide has a command that finds the code behind a denied request in the log. Here is its filter, applied to a real record. */
final class CallerOfADenialTest extends FunctionalTestCase
{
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

        $files = $this->filesOfTheLastDenial();
        foreach ($this->filters() as $page => $filter) {
            $others = array_values(array_filter($files, static fn (string $file): bool => preg_match($filter, $file) === 0));
            self::assertSame(__FILE__, $others[0] ?? null, $page);
        }
    }

    public static function requests(): iterable
    {
        yield 'request factory' => [PolicyException::ADDRESS_FORBIDDEN, static fn (self $test): mixed => $test->get(RequestFactory::class)->request(self::REFUSED)];
        yield 'client of the container' => [PolicyException::ADDRESS_FORBIDDEN, static fn (self $test): mixed => $test->get(ClientInterface::class)->sendRequest(new Request('GET', self::REFUSED))];
        yield 'lazy bound client' => [PolicyException::ENDPOINT_MISMATCH, static fn (self $test): mixed => $test->get('other_extension.orders')->sendRequest(new Request('DELETE', 'https://erp.example.org/orders/1'))];
    }

    /** @return list<string> */
    private function filesOfTheLastDenial(): array
    {
        $records = file(Environment::getPublicPath() . '/' . self::LOG, FILE_IGNORE_NEW_LINES);
        self::assertIsArray($records);
        self::assertSame(1, preg_match('/Outbound HTTP policy decision - (\{.*\})$/', $records[count($records) - 1], $match));
        $event = json_decode($match[1] ?? '', true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($event);
        self::assertIsArray($event['backtrace'] ?? null);
        $files = [];
        foreach ($event['backtrace'] as $frame) {
            $file = is_array($frame) ? ($frame['file'] ?? null) : null;
            if (is_string($file)) {
                // The filter knows the directory of the installed package, not the one of this repository.
                $files[] = str_replace(dirname(__DIR__, 3) . '/Classes/', '/vendor/netresearch/nr-http-guard/Classes/', $file);
            }
        }

        return $files;
    }

    /** @return array<string, string> the regular expression in each copy of the command */
    private function filters(): array
    {
        $filters = [];
        foreach (['AdministratorGuide/_ListDenials.sh', 'Localization.de_DE/AdministratorGuide/Setup.rst', 'Localization.de_DE/AdministratorGuide/Auditing.rst'] as $page) {
            self::assertSame(1, preg_match('/\| test\("([^"]+)"\) \| not/', (string) file_get_contents(dirname(__DIR__, 3) . '/Documentation/' . $page), $match), $page);
            $filters[$page] = '~' . ($match[1] ?? '') . '~';
        }

        return $filters;
    }
}
