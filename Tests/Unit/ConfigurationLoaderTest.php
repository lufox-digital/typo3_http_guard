<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Lufox\LfHttpGuard\Tests\Unit;

use Lufox\HttpGuard\AddressClassifier;
use Lufox\HttpGuard\GuardConfig;
use Lufox\HttpGuard\PolicyException;
use Lufox\LfHttpGuard\Configuration\ConfigurationLoader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class ConfigurationLoaderTest extends TestCase
{
    /** The releases 0.1.x and 0.2.x of the extension have this key. */
    private const FORMER_KEY = 'nr_http_guard';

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
        $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['lf_http_guard'] = ['mode' => 'disabled'];
        self::assertSame($config, $loader->load());
        self::assertSame('enforce', $loader->load()->mode);
    }

    public function testWrongDeployedTypeFailsClosed(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['lf_http_guard'] = 'disabled';
        $this->expectException(PolicyException::class);
        $this->expectExceptionMessage('configuration_invalid');
        (new ConfigurationLoader())->load();
    }

    /**
     * @param array<string,mixed> $extensions
     * @param list<string>        $options
     */
    #[DataProvider('policiesLeftBehind')]
    public function testOptionsThatOnlyTheFormerKeyHoldsAreRefusedAndNotDropped(array $extensions, array $options, string $further = ''): void
    {
        $GLOBALS['TYPO3_CONF_VARS'] = ['EXTCONF' => $extensions];
        $loader                     = new ConfigurationLoader();
        $problems                   = array_map(static fn (string $option): string => $option . ' must be the same under EXTCONF.lf_http_guard, or no longer under EXTCONF.' . self::FORMER_KEY, $options);
        self::assertSame($problems, array_slice($loader->problems(), 0, count($problems)));
        try {
            $loader->load();
            self::fail('The guard must not start without the rules of the project.');
        } catch (PolicyException $exception) {
            self::assertSame('configuration_invalid', $exception->reasonCode());
            self::assertSame(
                "HTTP Guard does not read a policy under its former name. \$GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['" . self::FORMER_KEY . "'] holds options that ['lf_http_guard'] lacks"
                    . ' or sets differently: ' . implode(', ', array_slice($options, 0, 3)) . $further
                    . '. Store them under the new key in the file that sets them: config/system/additional.php or the ext_localconf.php of an extension.'
                    . ' Remove the former key if the policy under the new key is already complete.',
                $exception->explanation,
            );
        }
        self::assertSame(['EXTCONF' => $extensions], $GLOBALS['TYPO3_CONF_VARS']);
    }

    /** @return iterable<string,array{0:array<string,mixed>,1:list<string>,2?:string}> */
    public static function policiesLeftBehind(): iterable
    {
        $policy = ['mode' => 'observe', 'deniedCidrs' => ['203.0.113.0/24', '198.51.100.0/24']];
        $whole  = ['the whole policy'];
        yield 'the whole policy' => [[self::FORMER_KEY => $policy], $whole];
        yield 'no array' => [[self::FORMER_KEY => 'private-policy'], $whole];
        yield 'no array beside a policy' => [[self::FORMER_KEY => 'private-policy', 'lf_http_guard' => $policy], $whole];
        yield 'an empty policy at the new place' => [[self::FORMER_KEY => $policy, 'lf_http_guard' => []], $whole];
        yield 'no value at the new place' => [[self::FORMER_KEY => $policy, 'lf_http_guard' => null], $whole];
        yield 'one option' => [[self::FORMER_KEY => $policy, 'lf_http_guard' => ['deniedCidrs' => $policy['deniedCidrs']]], ['mode']];
        yield 'another value' => [[self::FORMER_KEY => $policy, 'lf_http_guard' => ['mode' => 'enforce'] + $policy], ['mode']];
        yield 'a value where the new key has the default' => [[self::FORMER_KEY => ['tls' => ['requireVerification' => true]] + $policy, 'lf_http_guard' => $policy], ['tls.requireVerification']];
        yield 'a default where the new key has another value' => [[self::FORMER_KEY => ['mode' => 'enforce'] + $policy, 'lf_http_guard' => $policy], ['mode']];
        yield 'a denied network' => [[self::FORMER_KEY => $policy, 'lf_http_guard' => ['deniedCidrs' => ['198.51.100.0/24', '192.0.2.0/24']] + $policy], ['deniedCidrs']];
        yield 'every option' => [
            [self::FORMER_KEY => $policy + ['redirects' => ['max' => 1], 'logging' => ['hostMode' => 'plain']], 'lf_http_guard' => ['schemaVersion' => 1]],
            ['mode', 'deniedCidrs', 'redirects.max', 'logging.hostMode'],
            ' and others',
        ];
        yield 'an option beside an invalid policy' => [[self::FORMER_KEY => $policy, 'lf_http_guard' => ['mode' => 'private-mode'] + $policy], ['mode']];

        $profile = [
            'origin'       => 'https://erp.example.org',
            'allowedCidrs' => ['10.23.4.12/32', '10.23.4.13/32'],
            'methods'      => ['GET', 'POST'],
            'purpose'      => 'Orders',
            'owner'        => 'ERP team',
        ];
        $present = ['endpoints' => ['erp' => $profile]];
        yield 'a profile' => [[self::FORMER_KEY => ['endpoints' => ['acme-feed' => $profile]], 'lf_http_guard' => $present], ['endpoints.acme-feed']];
        yield 'a profile whose ID holds dots' => [[self::FORMER_KEY => ['endpoints' => ['2.feed.acme' => $profile]], 'lf_http_guard' => $present], ['endpoints.2.feed.acme']];
        yield 'a profile for a connection' => [[self::FORMER_KEY => ['connections' => ['files' => ['target' => 'sftp://files.example.org']]], 'lf_http_guard' => $present], ['connections.files']];
        yield 'an address and a method of a profile' => [
            [self::FORMER_KEY => $present, 'lf_http_guard' => ['endpoints' => ['erp' => ['allowedCidrs' => ['10.23.4.12/32'], 'methods' => ['POST']] + $profile]]],
            ['endpoints.erp.allowedCidrs', 'endpoints.erp.methods'],
        ];
        yield 'an address and a method that only the new key permits' => [
            [self::FORMER_KEY => ['endpoints' => ['erp' => ['allowedCidrs' => ['10.23.4.12/32'], 'methods' => ['GET']] + $profile]], 'lf_http_guard' => $present],
            ['endpoints.erp.allowedCidrs', 'endpoints.erp.methods'],
        ];
        $files = ['target' => 'ftp://files.example.org', 'allowedCidrs' => ['10.23.4.12/32'], 'dataPorts' => [50000, 50000], 'purpose' => 'Orders', 'owner' => 'ERP team'];
        yield 'data ports that only the new key permits' => [
            [self::FORMER_KEY => ['connections' => ['files' => $files]], 'lf_http_guard' => ['connections' => ['files' => ['dataPorts' => [50000, 60000]] + $files]]],
            ['connections.files.dataPorts'],
        ];
        yield 'an option of a profile' => [[self::FORMER_KEY => ['endpoints' => ['erp' => $profile + ['redirects' => 'same-origin']]], 'lf_http_guard' => $present], ['endpoints.erp.redirects']];
        yield 'keys that could hold a value' => [
            [
                self::FORMER_KEY => ['resolver' => ['staticHosts' => ['www.example.org' => ['10.23.4.11'], 'erp.example.org' => ['10.23.4.12']]], 'private key' => 1, 'endpoints' => ['private key' => [], 7 => $profile]],
                'lf_http_guard'  => $present + ['resolver' => ['staticHosts' => ['www.example.org' => ['10.23.4.11']]]],
            ],
            ['resolver.staticHosts#2', 'policy#2', 'endpoints#1', 'endpoints#2'],
            ' and others',
        ];
        yield 'the name of an internal server and its address' => [
            [
                self::FORMER_KEY => ['resolver' => ['staticHosts' => ['intranet' => ['10.23.4.11'], 'payroll-db' => ['10.23.4.12']]]],
                'lf_http_guard'  => ['resolver' => ['staticHosts' => ['intranet' => ['10.23.4.11', '10.23.4.13']]]],
            ],
            ['resolver.staticHosts#1', 'resolver.staticHosts#2'],
        ];
    }

    /**
     * @param array<string,mixed> $extensions
     * @param list<string>        $misplaced
     */
    #[DataProvider('policiesWithNothingLeftBehind')]
    public function testAFormerKeyWithoutAnOptionOfItsOwnDoesNotStopTheGuard(array $extensions, string $mode, array $misplaced = []): void
    {
        $GLOBALS['TYPO3_CONF_VARS'] = ['EXTCONF' => $extensions];
        $loader                     = new ConfigurationLoader();
        self::assertSame([], $loader->problems());
        self::assertSame($mode, $loader->load()->mode);
        self::assertSame($misplaced, $loader->misplacedPolicies());
    }

    /** @return iterable<string,array{0:array<string,mixed>,1:string,2?:list<string>}> */
    public static function policiesWithNothingLeftBehind(): iterable
    {
        $policy = ['mode' => 'observe', 'deniedCidrs' => ['203.0.113.0/24']];
        $former = ['EXTCONF.' . self::FORMER_KEY];
        yield 'no value' => [[self::FORMER_KEY => null], 'enforce'];
        yield 'an empty policy' => [[self::FORMER_KEY => []], 'enforce'];
        yield 'no value beside a policy' => [[self::FORMER_KEY => null, 'lf_http_guard' => $policy], 'observe'];
        yield 'the same policy' => [[self::FORMER_KEY => $policy, 'lf_http_guard' => $policy], 'observe', $former];
        yield 'the same options in another order' => [[self::FORMER_KEY => $policy, 'lf_http_guard' => array_reverse($policy)], 'observe', $former];
        yield 'fewer options' => [[self::FORMER_KEY => ['mode' => 'observe', 'deniedCidrs' => []], 'lf_http_guard' => $policy], 'observe', $former];
        // The ext_localconf.php of an extension adds a network under both keys, and the policy itself has already moved.
        yield 'a network at another position' => [[self::FORMER_KEY => ['deniedCidrs' => ['198.51.100.0/24']], 'lf_http_guard' => ['deniedCidrs' => ['203.0.113.0/24', '198.51.100.0/24']]], 'enforce', $former];
        yield 'networks in another order' => [
            [self::FORMER_KEY => ['deniedCidrs' => ['198.51.100.0/24', '203.0.113.0/24']], 'lf_http_guard' => ['deniedCidrs' => ['203.0.113.0/24', '198.51.100.0/24']]],
            'enforce',
            $former,
        ];
        yield 'only defaults' => [[self::FORMER_KEY => ['schemaVersion' => 1, 'mode' => 'enforce', 'endpoints' => [], 'connections' => [], 'logging' => ['hostMode' => 'hash', 'hostHmacKeyEnv' => null]]], 'enforce', $former];
        yield 'defaults beside a policy' => [
            [self::FORMER_KEY => ['deniedCidrs' => ['203.0.113.0/24'], 'redirects' => ['max' => 5], 'tls' => ['requireVerification' => false], 'connections' => []], 'lf_http_guard' => $policy],
            'observe',
            $former,
        ];
        $profile = ['origin' => 'https://erp.example.org', 'allowedCidrs' => ['10.23.4.12/32'], 'methods' => ['GET'], 'purpose' => 'Orders', 'owner' => 'ERP team'];
        // Until cache:flush the former key still holds what an ext_localconf.php adds to a profile of the project.
        yield 'a method that an extension adds to a profile' => [
            [self::FORMER_KEY => ['endpoints' => ['erp' => ['methods' => ['POST']]]], 'lf_http_guard' => ['endpoints' => ['erp' => ['methods' => ['GET', 'POST']] + $profile]]],
            'enforce',
            $former,
        ];
        yield 'defaults of a profile' => [
            [self::FORMER_KEY => ['endpoints' => ['erp' => $profile + ['redirects' => 'none', 'allowLoopback' => false, 'expiresAt' => null]]], 'lf_http_guard' => ['endpoints' => ['erp' => $profile]]],
            'enforce',
            $former,
        ];
    }

    /** The answer must not depend on when the first service of HTTP Guard was created: a part of the policy under the former key counts as well. */
    public function testALaterChangeUnderTheFormerKeyIsNoticed(): void
    {
        $GLOBALS['TYPO3_CONF_VARS'] = ['EXTCONF' => [self::FORMER_KEY => ['mode' => 'observe'], 'lf_http_guard' => ['mode' => 'observe']]];
        $loader                     = new ConfigurationLoader();
        $loader->load();
        self::assertTrue($loader->isCurrent());
        $GLOBALS['TYPO3_CONF_VARS']['EXTCONF'][self::FORMER_KEY]['deniedCidrs'] = [];
        self::assertTrue($loader->isCurrent());
        $GLOBALS['TYPO3_CONF_VARS']['EXTCONF'][self::FORMER_KEY]['deniedCidrs'] = ['203.0.113.0/24'];
        $this->expectException(PolicyException::class);
        $this->expectExceptionMessage('lacks or sets differently: deniedCidrs.');
        $loader->isCurrent();
    }

    /** A key without a value is no decision for the default policy: its source is missing, as after the last step of a switch gone wrong. */
    public function testAKeyWithoutAValueIsRefused(): void
    {
        $GLOBALS['TYPO3_CONF_VARS'] = ['EXTCONF' => ['lf_http_guard' => null]];
        $loader                     = new ConfigurationLoader();
        self::assertSame(['policy has no value and must be an array'], $loader->problems());
        self::assertSame('EXTCONF.lf_http_guard', $loader->source());
        $this->expectException(PolicyException::class);
        $this->expectExceptionMessage('The policy of HTTP Guard is invalid: policy has no value and must be an array.');
        $loader->load();
    }

    public function testProblemsAreReadFromTheDeployedPolicy(): void
    {
        $loader                     = new ConfigurationLoader();
        $GLOBALS['TYPO3_CONF_VARS'] = [];
        self::assertSame([], $loader->problems());
        $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['lf_http_guard'] = ['mode' => 'private-mode'];
        self::assertSame(['mode must be enforce, observe or disabled'], $loader->problems());
        foreach ([['EXTCONF' => ['lf_http_guard' => 'disabled']], ['EXTCONF' => ['lf_http_guard' => false]], ['EXTCONF' => 'disabled'], 'disabled'] as $configuration) {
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
        $directory = sys_get_temp_dir() . '/lf-http-guard-' . bin2hex(random_bytes(8));
        $copy      = $directory . '/Classes/HttpGuard/GuardConfig.php';
        self::assertTrue(mkdir(dirname($copy), 0o700, true));
        try {
            // The class finds the rules by its own place, and there are none beside the copy.
            self::assertTrue(copy(dirname(__DIR__, 2) . '/Classes/HttpGuard/GuardConfig.php', $copy));
            require $copy;
            $GLOBALS['TYPO3_CONF_VARS'] = ['EXTCONF' => ['lf_http_guard' => ['mode' => 'observe']]];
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
        $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['lf_http_guard'] = $policy;
        try {
            (new ConfigurationLoader())->load();
            self::fail('The policy has to be refused.');
        } catch (PolicyException $exception) {
            self::assertSame('configuration_invalid', $exception->reasonCode());
            self::assertSame(
                'The policy of HTTP Guard is invalid: ' . $problems
                    . ". The policy is in \$GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['lf_http_guard'], usually in config/system/additional.php.",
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
        foreach ([[], ['EXTCONF' => null], ['EXTCONF' => []], ['EXTCONF' => [self::FORMER_KEY => []]], ['EXTENSIONS' => ['lf_http_guard' => ['mode' => 'observe']]]] as $configuration) {
            $GLOBALS['TYPO3_CONF_VARS'] = $configuration;
            self::assertSame('default', $loader->source());
        }
        foreach ([[], ['mode' => 'observe'], 'invalid', null] as $policy) {
            $GLOBALS['TYPO3_CONF_VARS'] = ['EXTCONF' => ['lf_http_guard' => $policy]];
            self::assertSame('EXTCONF.lf_http_guard', $loader->source());
        }
        foreach (['invalid', ['EXTCONF' => 'invalid'], ['EXTCONF' => false]] as $configuration) {
            $GLOBALS['TYPO3_CONF_VARS'] = $configuration;
            self::assertSame('EXTCONF.lf_http_guard', $loader->source());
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
        yield 'settings of the extension' => [['EXTENSIONS' => ['lf_http_guard' => $policy]], ['EXTENSIONS.lf_http_guard']];
        yield 'first level' => [['lf_http_guard' => $policy], ['lf_http_guard']];
        foreach (['lf-http-guard', 'lf_httpguard', 'LfHttpGuard', 'lf_htpt_guard', 'lf_http_gard', 'lf_https_guard', 'http_guard', 'tx_lf_http_guard', 'typo3_http_guard'] as $key) {
            yield 'key ' . $key => [['EXTCONF' => [$key => $policy]], ['EXTCONF.' . $key]];
        }
        foreach (['schemaVersion' => 1, 'mode' => null, 'deniedCidrs' => [], 'endpoints' => [], 'connections' => [], 'resolver' => [], 'redirects' => [], 'tls' => [], 'logging' => 'x'] as $option => $value) {
            yield 'option ' . $option => [['EXTENSIONS' => ['lf_http_guard' => ['other' => 1, $option => $value]]], ['EXTENSIONS.lf_http_guard']];
        }
        yield 'several, next to the policy' => [
            ['lf_http_guard' => $policy, 'EXTCONF' => ['lf_http_guard' => $policy, 'lf_http_gaurd' => $policy], 'SYS' => ['lf_http_guard' => $policy]],
            ['lf_http_guard', 'EXTCONF.lf_http_gaurd', 'SYS.lf_http_guard'],
        ];
        yield 'names that could hold more than a name' => [
            ['EXTCONF' => ['other' => [], "lf_http_guard\n" => $policy, 'nr http guard' => $policy], 'private section' => ['lf_http_guard' => $policy], 7 => ['lf_http_guard' => $policy]],
            ['EXTCONF#2', 'EXTCONF#3', '#2.lf_http_guard', '#3.lf_http_guard'],
        ];
        yield 'after settings that are no array' => [['private' => 'mode', 'EXTENSIONS' => ['lf_http_guard' => $policy]], ['EXTENSIONS.lf_http_guard']];
        yield 'the policy itself' => [['EXTCONF' => ['lf_http_guard' => $policy]], []];
        yield 'other settings of the extension' => [['EXTENSIONS' => ['lf_http_guard' => ['statisticsEnabled' => '1']]], []];
        yield 'no policy at all' => [['EXTENSIONS' => ['lf_http_guard' => []], 'EXTCONF' => ['lf-http-guard' => 'mode', 'lf_httpguard' => ['mode']]], []];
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
        $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['lf_http_guard'] = ['allowPrivate' => true];
        $this->expectException(PolicyException::class);
        (new ConfigurationLoader())->load();
    }
}
