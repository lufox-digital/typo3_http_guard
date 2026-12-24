<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit\Statistics;

use Netresearch\NrHttpGuard\Statistics\DecisionRecorder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/**
 * The other tests replace the scheduler of the recorder. Only a process that ends shows that a web
 * request stores its counters without anyone calling flush().
 */
#[CoversClass(DecisionRecorder::class)]
final class EndOfProcessTest extends TestCase
{
    public function testAProcessStoresItsCountersWhenItEnds(): void
    {
        self::assertSame([0, [[['demo', 'allow', 1]]]], $this->process());
    }

    #[RequiresPhpExtension('pcntl')]
    public function testAForkedProcessDoesNotStoreTheDecisionsOfItsParentAgain(): void
    {
        // One decision was taken before the fork: the child, which ends first, stores nothing.
        self::assertSame([0, [[], [['demo', 'allow', 1]]]], $this->process('fork'));
    }

    public function testAProcessWithoutMemoryStillRunsTheShutdownFunctionsOfTheApplication(): void
    {
        // The counters are lost. A write would need more memory than is left, and that second error
        // would end PHP before the function that prints the table.
        self::assertSame([255, [[]]], $this->process('exhaust'));
    }

    /** @return array{int,list<list<array{mixed,mixed,int}>>} exit code, and what each process found in its table */
    private function process(string ...$arguments): array
    {
        $command = array_map(escapeshellarg(...), [PHP_BINARY, dirname(__DIR__, 2) . '/Fixtures/record-and-end.php', ...$arguments]);
        exec(implode(' ', $command) . ' 2>&1', $output, $status);
        $tables = [];
        foreach ($output as $line) {
            $rows = json_decode($line, true);
            self::assertIsArray($rows, implode("\n", $output));
            $tables[] = array_map(
                static function (mixed $row): array {
                    self::assertIsArray($row);

                    return [$row['caller'], $row['decision'], (int) $row['hits']];
                },
                array_values($rows),
            );
        }

        return [$status, $tables];
    }
}
