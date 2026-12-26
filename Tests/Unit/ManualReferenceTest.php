<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit;

use Netresearch\HttpGuard\GuardConfig;
use Netresearch\HttpGuard\PolicyException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\Console\Attribute\AsCommand;

/** The reference pages of the manual say in both languages what the code does. */
final class ManualReferenceTest extends TestCase
{
    /** @return iterable<string,array{string}> */
    public static function languages(): iterable
    {
        yield 'English' => ['/'];
        yield 'German' => ['/Localization.de_DE/'];
    }

    #[DataProvider('languages')]
    public function testEveryReasonCodeHasARow(string $directory): void
    {
        $table = explode('.. list-table::', self::page($directory, 'Operations/Reasons.rst'))[1];
        self::assertGreaterThan(0, preg_match_all('/^    \* - :literal:`(\w+)`$/m', $table, $codes));
        self::assertSame(PolicyException::REASONS, $codes[1]);
    }

    #[DataProvider('languages')]
    public function testEveryCommandHasASection(string $directory): void
    {
        $commands = [];
        foreach ((array) glob(dirname(__DIR__, 2) . '/Classes/Command/*.php') as $file) {
            $class = new ReflectionClass('Netresearch\NrHttpGuard\Command\\' . basename((string) $file, '.php'));
            foreach ($class->getAttributes(AsCommand::class) as $attribute) {
                $commands[] = $attribute->newInstance()->name;
            }
        }
        self::assertGreaterThan(0, preg_match_all('/^(http-guard:[\w-]+)\n=+$/m', self::page($directory, 'Operations/Cli.rst'), $sections));
        self::assertEqualsCanonicalizing($commands, $sections[1]);
    }

    #[DataProvider('languages')]
    public function testEveryGeneralOptionIsDescribedWithItsDefault(string $directory): void
    {
        $defaults = [];
        foreach (GuardConfig::fromArray([])->data as $name => $value) {
            foreach (is_array($value) && $value !== [] ? $value : ['' => $value] as $option => $default) {
                $defaults[$name . ($option === '' ? '' : '.' . $option)] = $default;
            }
        }
        $documented = self::options($directory, 'Configuration/Options.rst') + array_intersect_key(self::options($directory, 'Connections/Configuration.rst'), ['connections' => true]);
        self::assertEqualsCanonicalizing(array_keys($defaults + ['connections' => []]), array_keys($documented));
        self::assertEqualsCanonicalizing(self::known(['?' => true]), array_unique(array_map(static fn (string $name): string => explode('.', $name)[0], array_keys($documented))));
        foreach ($defaults + ['connections' => []] as $name => $default) {
            self::assertSame(self::written($default), $documented[$name]['default'], $name);
        }
    }

    /** A documented limit is the last value that the policy accepts. */
    #[DataProvider('languages')]
    public function testTheRangesOfTheOptionsAreTheOnesOfThePolicy(string $directory): void
    {
        $ranges = 0;
        foreach (self::options($directory, 'Configuration/Options.rst') as $name => $option) {
            [$section, $key] = explode('.', $name) + [1 => null];
            if ($key === null || !is_numeric($option['default'])) {
                continue;
            }
            self::assertSame(1, preg_match('/(?:Range:|Bereich:|from|von) (\d+) (?:to|bis) (\d+)/', $option['text'], $range), $name . ' needs a range.');
            foreach ([[(int) $range[1], true], [(int) $range[2], true], [$range[1] - 1, false], [$range[2] + 1, false]] as [$value, $accepted]) {
                self::assertSame($accepted, GuardConfig::problems([$section => [$key => $value]]) === [], sprintf('%s with the value %d', $name, $value));
            }
            ++$ranges;
        }
        self::assertSame(7, $ranges);
    }

    /**
     * @param array<string,mixed> $required
     */
    #[DataProvider('profiles')]
    public function testEveryFieldOfAProfileIsDescribedWithItsDefault(string $directory, string $page, string $section, array $required): void
    {
        $documented = array_diff_key(self::options($directory, $page), [$section => true]);
        self::assertEqualsCanonicalizing(self::known([$section => ['erp' => ['?' => true] + $required]]), array_keys($documented));
        $policy  = GuardConfig::fromArray([$section => ['erp' => $required]]);
        $profile = ($policy->data + ['connections' => $policy->connections])[$section]['erp'];
        foreach ($documented as $name => ['default' => $default]) {
            if (!array_key_exists($name, $required)) {
                self::assertSame(self::written($profile[$name]), $default, $name);
                continue;
            }
            self::assertMatchesRegularExpression('/^(?:no default|kein Default|kein Standardwert); \w+$/', $default, $name);
            self::assertStringContainsString($name . ' is missing', GuardConfig::problems([$section => ['erp' => array_diff_key($required, [$name => true])]])[0]);
        }
    }

    /** @return iterable<string,array{string,string,string,array<string,mixed>}> */
    public static function profiles(): iterable
    {
        $profile = ['allowedCidrs' => ['10.23.4.12/32'], 'purpose' => 'Synthetic fixture', 'owner' => 'Test maintainers'];
        foreach (self::languages() as $language => [$directory]) {
            yield 'endpoint, ' . $language => [$directory, 'Configuration/Endpoints.rst', 'endpoints', ['origin' => 'https://erp.internal.example', 'methods' => ['GET']] + $profile];
            yield 'connection, ' . $language => [$directory, 'Connections/Configuration.rst', 'connections', ['target' => 'ftps://erp.internal.example'] + $profile];
        }
    }

    /**
     * The names that the policy itself lists for a place where it finds an unknown one.
     *
     * @param array<array-key,mixed> $policy
     *
     * @return list<string>
     */
    private static function known(array $policy): array
    {
        self::assertSame(1, preg_match('/ \(possible here: ([^)]+)\)$/', GuardConfig::problems($policy)[0], $names));

        return explode(', ', $names[1]);
    }

    /** @return array<string,array{default: string, text: string}> */
    private static function options(string $directory, string $page): array
    {
        $options = [];
        foreach (array_slice(explode("\n.. confval:: ", self::page($directory, $page)), 1) as $entry) {
            self::assertSame(1, preg_match('/^([\w.]+)\n(?:    :\w+: .+\n)*?    :default: (.+)\n/', $entry, $parts));
            // The description ends with the next line that is not indented.
            $options[$parts[1]] = ['default' => $parts[2], 'text' => (string) preg_replace('/\s+/', ' ', explode("\n\n..", $entry)[0])];
        }

        return $options;
    }

    private static function written(mixed $value): string
    {
        return str_replace('"', "'", json_encode($value, JSON_THROW_ON_ERROR));
    }

    private static function page(string $directory, string $page): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2) . '/Documentation' . $directory . $page);
    }
}
