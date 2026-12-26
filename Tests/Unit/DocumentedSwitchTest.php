<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Lufox\LfHttpGuard\Tests\Unit;

use Lufox\HttpGuard\GuardConfig;
use Lufox\LfHttpGuard\Configuration\ConfigurationLoader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The code for config/system/additional.php that the manual prints for the switch from nr_http_guard, run below the policy of a project. */
final class DocumentedSwitchTest extends TestCase
{
    /** The releases 0.1.x and 0.2.x of the extension have this key. */
    private const FORMER_KEY = 'nr_http_guard';

    private const POLICY = [
        'mode'        => 'observe',
        'deniedCidrs' => ['198.51.100.0/24'],
        'endpoints'   => ['erp-orders' => [
            'origin'       => 'https://erp.internal.example:8443',
            'allowedCidrs' => ['10.23.4.12/32'],
            'methods'      => ['POST'],
            'purpose'      => 'Order reconciliation with the internal ERP',
            'owner'        => 'ERP team',
        ]],
    ];

    private mixed $original;

    protected function setUp(): void
    {
        $this->original = $GLOBALS['TYPO3_CONF_VARS'] ?? null;
    }

    protected function tearDown(): void
    {
        if ($this->original === null) {
            unset($GLOBALS['TYPO3_CONF_VARS']);
        } else {
            $GLOBALS['TYPO3_CONF_VARS'] = $this->original;
        }
    }

    /**
     * @param array<string,mixed> $extensions
     * @param array<string,mixed> $policy
     */
    #[DataProvider('projects')]
    public function testThePrintedLinesStartTheGuardWithThisPolicy(string $page, string $part, array $extensions, string $source, array $policy): void
    {
        $GLOBALS['TYPO3_CONF_VARS'] = ['EXTCONF' => $extensions];
        $this->execute($page, $part);
        $loader = new ConfigurationLoader();
        self::assertSame([], $loader->problems());
        self::assertSame($source, $loader->source());
        self::assertSame(GuardConfig::fromArray($policy)->revision, $loader->load()->revision);
    }

    /** @return iterable<string,array{string,string,array<string,mixed>,string,array<string,mixed>}> */
    public static function projects(): iterable
    {
        foreach (['English' => '', 'German' => 'Localization.de_DE/'] as $language => $directory) {
            $lines = [$directory . 'Installation/Renaming.rst', "['lf_http_guard'] ="];
            yield $language . ', step 3 below a policy' => [...$lines, [self::FORMER_KEY => self::POLICY], 'EXTCONF.lf_http_guard', self::POLICY];
            yield $language . ', step 3 in a project without a policy' => [...$lines, [], 'default', []];
            $lines = [$directory . 'Configuration/Index.rst', "['lf_http_guard'] = [];"];
            foreach (['a valid' => self::POLICY, 'an invalid' => ['mode' => 'on']] as $state => $policy) {
                yield $language . ', emergency policy instead of ' . $state . ' one under both keys' => [
                    ...$lines, [self::FORMER_KEY => $policy, 'lf_http_guard' => $policy], 'EXTCONF.lf_http_guard', [],
                ];
            }
        }
    }

    /** Runs the one PHP block of the page that contains this text. */
    private function execute(string $page, string $part): void
    {
        $text = (string) file_get_contents(dirname(__DIR__, 2) . '/Documentation/' . $page);
        preg_match_all('/^( *)\.\. code-block:: php\n(?:\1 {4}:.*\n)*\n((?:(?:\1 {4}.*)?\n)+)/m', $text, $blocks);
        $code = array_values(array_filter($blocks[2], static fn (string $block): bool => str_contains($block, $part)));
        self::assertCount(1, $code, $page);
        $file = sys_get_temp_dir() . '/lf-http-guard-' . bin2hex(random_bytes(8)) . '.php';
        self::assertNotFalse(file_put_contents($file, "<?php\n" . $code[0]));
        try {
            require $file;
        } finally {
            // Delete exactly the file that this test wrote to the temporary directory; no part of the path is input.
            // nosemgrep: php.lang.security.unlink-use.unlink-use
            unlink($file);
        }
    }
}
