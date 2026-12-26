<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Functional\Core;

use TYPO3\CMS\Core\Core\Environment;

/** Reads the log file of a test and finds the code behind a decision in it, as the command of the administrator guide does. */
trait CallersInTheLog
{
    /** @return non-empty-list<array<array-key,mixed>> the events in the file, the newest last */
    private static function events(string $file): array
    {
        $records = file(Environment::getPublicPath() . '/' . $file, FILE_IGNORE_NEW_LINES);
        self::assertIsArray($records);
        $events = [];
        foreach ($records as $record) {
            self::assertSame(1, preg_match('/Outbound HTTP policy decision - (\{.*\})$/', $record, $match));
            $event = json_decode($match[1] ?? '', true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($event);
            $events[] = $event;
        }
        self::assertNotSame([], $events);

        return $events;
    }

    /**
     * @param array<array-key,mixed> $event
     *
     * @return array<string, string|null> the file that each copy of the command names
     */
    private static function callers(array $event): array
    {
        self::assertIsArray($event['backtrace'] ?? null);
        $files = [];
        foreach ($event['backtrace'] as $frame) {
            $file = is_array($frame) ? ($frame['file'] ?? null) : null;
            if (is_string($file)) {
                // The filter knows the directory of the installed package, not the one of this repository.
                $files[] = str_replace(dirname(__DIR__, 3) . '/Classes/', '/vendor/netresearch/nr-http-guard/Classes/', $file);
            }
        }
        $callers = [];
        foreach (self::filters() as $page => $filter) {
            $callers[$page] = array_values(array_filter($files, static fn (string $file): bool => preg_match($filter, $file) === 0))[0] ?? null;
        }

        return $callers;
    }

    /** @return non-empty-array<string, string> the regular expression in each copy of the command */
    private static function filters(): array
    {
        $filters = [];
        foreach (['AdministratorGuide/_ListDenials.sh', 'Localization.de_DE/AdministratorGuide/Setup.rst', 'Localization.de_DE/AdministratorGuide/Auditing.rst'] as $page) {
            self::assertSame(1, preg_match('/\| test\("([^"]+)"\) \| not/', (string) file_get_contents(dirname(__DIR__, 3) . '/Documentation/' . $page), $match), $page);
            $filters[$page] = '~' . ($match[1] ?? '') . '~';
        }

        return $filters;
    }
}
