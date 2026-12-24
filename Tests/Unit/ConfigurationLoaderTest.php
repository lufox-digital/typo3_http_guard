<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit;

use Netresearch\HttpGuard\AddressClassifier;
use Netresearch\HttpGuard\GuardConfig;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\NrHttpGuard\Configuration\ConfigurationLoader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class ConfigurationLoaderTest extends TestCase
{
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

    public function testMissingConfigurationHasNoInternalGrantsAndIsAnImmutableSnapshot(): void
    {
        $GLOBALS['TYPO3_CONF_VARS'] = [];
        $loader                     = new ConfigurationLoader();
        $config                     = $loader->load();
        self::assertSame('enforce', $config->mode);
        self::assertSame([], $config->data['endpoints']);
        $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard'] = ['mode' => 'disabled'];
        self::assertSame($config, $loader->load());
        self::assertSame('enforce', $loader->load()->mode);
    }

    public function testWrongDeployedTypeFailsClosed(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard'] = 'disabled';
        $this->expectException(PolicyException::class);
        $this->expectExceptionMessage('configuration_invalid');
        (new ConfigurationLoader())->load();
    }

    public function testProblemsAreReadFromTheDeployedPolicy(): void
    {
        $loader                     = new ConfigurationLoader();
        $GLOBALS['TYPO3_CONF_VARS'] = [];
        self::assertSame([], $loader->problems());
        $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard'] = ['mode' => 'private-mode'];
        self::assertSame(['mode must be enforce, observe or disabled'], $loader->problems());
        foreach ([['EXTCONF' => ['nr_http_guard' => 'disabled']], ['EXTCONF' => ['nr_http_guard' => false]], ['EXTCONF' => 'disabled'], 'disabled'] as $configuration) {
            $GLOBALS['TYPO3_CONF_VARS'] = $configuration;
            self::assertSame(['policy must be an array'], $loader->problems());
        }
    }

    /** The rules for addresses come with HTTP Guard: if they are damaged, the text must not send anybody to the policy. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAnErrorOutsideOfThePolicyKeepsItsOwnExplanation(): void
    {
        self::assertFalse(class_exists(GuardConfig::class, false));
        $directory = sys_get_temp_dir() . '/nr-http-guard-' . bin2hex(random_bytes(8));
        $copy      = $directory . '/Classes/HttpGuard/GuardConfig.php';
        self::assertTrue(mkdir(dirname($copy), 0o700, true));
        try {
            // The class finds the rules by its own place, and there are none beside the copy.
            self::assertTrue(copy(dirname(__DIR__, 2) . '/Classes/HttpGuard/GuardConfig.php', $copy));
            require $copy;
            $GLOBALS['TYPO3_CONF_VARS'] = ['EXTCONF' => ['nr_http_guard' => ['mode' => 'observe']]];
            $loader                     = new ConfigurationLoader();
            $loader->load();
            self::fail('HTTP Guard must not start without its rules.');
        } catch (PolicyException $exception) {
            self::assertSame(AddressClassifier::RULES_DAMAGED, $exception->explanation);
            self::assertSame([], $loader->problems());
        } finally {
            // Delete exactly the copy that this test made below its own temporary directory; no part of the path is input.
            // nosemgrep: php.lang.security.unlink-use.unlink-use
            unlink($copy);
            rmdir($directory . '/Classes/HttpGuard');
            rmdir($directory . '/Classes');
            rmdir($directory);
        }
    }

    #[DataProvider('refusedPolicies')]
    public function testARefusedPolicyIsExplainedWithItsPlaceAndWithoutAValue(mixed $policy, string $problems): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard'] = $policy;
        try {
            (new ConfigurationLoader())->load();
            self::fail('The policy has to be refused.');
        } catch (PolicyException $exception) {
            self::assertSame('configuration_invalid', $exception->reasonCode());
            self::assertSame(
                'The policy of HTTP Guard is invalid: ' . $problems
                    . ". The policy is in \$GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard'], usually in config/system/additional.php.",
                $exception->explanation,
            );
        }
    }

    /** @return iterable<string,array{mixed,string}> */
    public static function refusedPolicies(): iterable
    {
        $mode      = 'mode must be enforce, observe or disabled';
        $schema    = 'schemaVersion must be the integer 1';
        $redirects = 'redirects.max must be an integer from 0 to 10';
        $policy    = ['mode' => 'private-mode', 'schemaVersion' => 'private-schema', 'redirects' => ['max' => 'private-max']];
        yield 'no array' => ['private-policy', 'policy must be an array'];
        yield 'one problem' => [['mode' => 'private-mode'], $mode];
        yield 'three problems' => [$policy, $schema . '; ' . $mode . '; ' . $redirects];
        yield 'four problems' => [
            $policy + ['tls' => ['requireVerification' => 'private-verification']],
            $schema . '; ' . $mode . '; ' . $redirects . '; further problems: 1, all of them are listed by the command http-guard:config-check',
        ];
    }

    public function testTheSourceOfThePolicyIsNamed(): void
    {
        $loader = new ConfigurationLoader();
        foreach ([[], ['EXTCONF' => []], ['EXTCONF' => ['nr_http_guard' => null]], ['EXTENSIONS' => ['nr_http_guard' => ['mode' => 'observe']]]] as $configuration) {
            $GLOBALS['TYPO3_CONF_VARS'] = $configuration;
            self::assertSame('default', $loader->source());
        }
        foreach ([[], ['mode' => 'observe'], 'invalid'] as $policy) {
            $GLOBALS['TYPO3_CONF_VARS'] = ['EXTCONF' => ['nr_http_guard' => $policy]];
            self::assertSame('EXTCONF.nr_http_guard', $loader->source());
        }
    }

    /**
     * @param array<array-key,mixed> $configuration
     * @param list<string>           $places
     */
    #[DataProvider('misplacedPolicies')]
    public function testAPolicyThatIsNotReadIsNamedByItsPlace(array $configuration, array $places): void
    {
        $GLOBALS['TYPO3_CONF_VARS'] = $configuration;
        $loader                     = new ConfigurationLoader();
        self::assertSame($places, $loader->misplacedPolicies());
        self::assertSame($configuration, $GLOBALS['TYPO3_CONF_VARS']);
    }

    /** @return iterable<string,array{array<array-key,mixed>,list<string>}> */
    public static function misplacedPolicies(): iterable
    {
        $policy = ['mode' => 'observe'];
        yield 'settings of the extension' => [['EXTENSIONS' => ['nr_http_guard' => $policy]], ['EXTENSIONS.nr_http_guard']];
        yield 'first level' => [['nr_http_guard' => $policy], ['nr_http_guard']];
        foreach (['nr-http-guard', 'nr_httpguard', 'NrHttpGuard', 'nr_htpt_guard', 'nr_http_gard', 'nr_https_guard', 'http_guard', 'tx_nr_http_guard', 'typo3_http_guard'] as $key) {
            yield 'key ' . $key => [['EXTCONF' => [$key => $policy]], ['EXTCONF.' . $key]];
        }
        foreach (['schemaVersion' => 1, 'mode' => null, 'deniedCidrs' => [], 'endpoints' => [], 'connections' => [], 'resolver' => [], 'redirects' => [], 'tls' => [], 'logging' => 'x'] as $option => $value) {
            yield 'option ' . $option => [['EXTENSIONS' => ['nr_http_guard' => ['other' => 1, $option => $value]]], ['EXTENSIONS.nr_http_guard']];
        }
        yield 'several, next to the policy' => [
            ['nr_http_guard' => $policy, 'EXTCONF' => ['nr_http_guard' => $policy, 'nr_http_gaurd' => $policy], 'SYS' => ['nr_http_guard' => $policy]],
            ['nr_http_guard', 'EXTCONF.nr_http_gaurd', 'SYS.nr_http_guard'],
        ];
        yield 'names that could hold more than a name' => [
            ['EXTCONF' => ['other' => [], "nr_http_guard\n" => $policy, 'nr http guard' => $policy], 'private section' => ['nr_http_guard' => $policy], 7 => ['nr_http_guard' => $policy]],
            ['EXTCONF#2', 'EXTCONF#3', '#2.nr_http_guard', '#3.nr_http_guard'],
        ];
        yield 'after settings that are no array' => [['private' => 'mode', 'EXTENSIONS' => ['nr_http_guard' => $policy]], ['EXTENSIONS.nr_http_guard']];
        yield 'the policy itself' => [['EXTCONF' => ['nr_http_guard' => $policy]], []];
        yield 'other settings of the extension' => [['EXTENSIONS' => ['nr_http_guard' => ['statisticsEnabled' => '1']]], []];
        yield 'no policy at all' => [['EXTENSIONS' => ['nr_http_guard' => []], 'EXTCONF' => ['nr-http-guard' => 'mode', 'nr_httpguard' => ['mode']]], []];
        yield 'other extensions' => [
            ['EXTCONF' => ['nr_guard' => $policy, 'http' => $policy, 'nr_vault' => $policy, 'nr_llm' => ['endpoints' => []], '' => $policy], 'HTTP' => ['mode' => 'x'], 'SYS' => $policy],
            [],
        ];
    }

    public function testNothingIsMisplacedInABrokenConfiguration(): void
    {
        foreach (['invalid', null, false] as $configuration) {
            $GLOBALS['TYPO3_CONF_VARS'] = $configuration;
            self::assertSame([], (new ConfigurationLoader())->misplacedPolicies());
        }
    }

    public function testUnknownFieldsAreConfigurationErrors(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard'] = ['allowPrivate' => true];
        $this->expectException(PolicyException::class);
        (new ConfigurationLoader())->load();
    }
}
