<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit;

use JsonException;
use Netresearch\NrHttpGuard\Command\AbstractGuardCommand;
use Netresearch\NrHttpGuard\Command\ConfigCheckCommand;
use Netresearch\NrHttpGuard\Command\DoctorCommand;
use Netresearch\NrHttpGuard\Command\LegacyReportCommand;
use Netresearch\NrHttpGuard\Command\PolicyCheckCommand;
use Netresearch\NrHttpGuard\Diagnostics\DiagnosticResult;
use Netresearch\NrHttpGuard\Tests\Fixtures\AdapterRuntimeFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Exception\InvalidOptionException;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

final class CommandContractTest extends TestCase
{
    private ?AdapterRuntimeFixture $fixture = null;

    protected function tearDown(): void
    {
        $this->fixture?->restore();
    }

    #[DataProvider('commands')]
    public function testCommandsKeepExactServicePayloadAndExitCode(
        string $kind,
        string $mode,
        ?string $failure,
    ): void {
        $this->fixture = new AdapterRuntimeFixture(['mode' => $mode]);
        if ($failure !== null) {
            $this->fixture->boot->recordAndBlock($failure);
        }
        $diagnostics               = $this->fixture->diagnostics;
        [$command, $result, $name] = match ($kind) {
            'config' => [new ConfigCheckCommand($diagnostics), $diagnostics->configCheck(), 'http-guard:config-check'],
            'doctor' => [new DoctorCommand($diagnostics), $diagnostics->doctor(), 'http-guard:doctor'],
            'legacy' => [new LegacyReportCommand($diagnostics), $diagnostics->legacyReport(), 'http-guard:legacy-report'],
        };
        self::assertSame($name, $command->getName());
        $tester = new CommandTester($command);
        self::assertSame($result->exitCode, $tester->execute([]));
        self::assertSame(
            json_encode($result->payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . PHP_EOL,
            $tester->getDisplay(),
        );
    }

    /** @return iterable<string,array{string,string,?string}> */
    public static function commands(): iterable
    {
        yield 'valid config' => ['config', 'enforce', null];
        yield 'failed config' => ['config', 'enforce', 'configuration_invalid'];
        yield 'enforce doctor' => ['doctor', 'enforce', null];
        yield 'observe doctor' => ['doctor', 'observe', null];
        yield 'disabled doctor' => ['doctor', 'disabled', null];
        yield 'failed doctor' => ['doctor', 'enforce', 'transport_unsupported'];
        yield 'legacy inventory' => ['legacy', 'enforce', null];
        yield 'failed legacy inventory' => ['legacy', 'enforce', 'configuration_invalid'];
    }

    /**
     * @param list<string> $arguments
     * @param list<string> $warnings  what the output warns about
     */
    #[DataProvider('warnings')]
    public function testAWarningEndsADeploymentOnlyOnRequest(string $mode, string $expiresAt, bool $tls, array $arguments, int $exit, array $warnings): void
    {
        $this->fixture = new AdapterRuntimeFixture([
            'mode'      => $mode,
            'tls'       => ['requireVerification' => $tls],
            'endpoints' => ['erp' => ['expiresAt' => $expiresAt] + AdapterRuntimeFixture::endpoint()],
        ]);
        foreach ([new ConfigCheckCommand($this->fixture->diagnostics), new DoctorCommand($this->fixture->diagnostics)] as $command) {
            $output = new BufferedOutput();
            // An unprotected mode is a result of the doctor, which a warning does not replace.
            self::assertSame($command instanceof DoctorCommand && $mode === 'observe' ? 2 : $exit, $command->run(new ArgvInput(['typo3', ...$arguments]), $output));
            $payload = json_decode($output->fetch(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame($warnings, array_keys(array_filter($payload['warnings'])));
        }
    }

    /** @return iterable<string,array{string,string,bool,list<string>,int,list<string>}> */
    public static function warnings(): iterable
    {
        [$expired, $valid]        = ['2026-01-01T00:00:00Z', '2030-01-01T00:00:00Z'];
        [$tlsWarning, $endOfTime] = ['tlsVerificationPolicyNotRequired', 'expiredEndpoints'];
        foreach (['enforce', 'observe'] as $mode) {
            yield $mode . ': only printed without the option' => [$mode, $expired, false, [], 0, [$tlsWarning, $endOfTime]];
            yield $mode . ': any warning' => [$mode, $valid, false, ['--fail-on-warning'], 5, [$tlsWarning]];
            yield $mode . ': another warning' => [$mode, $expired, true, ['--fail-on-warning'], 5, [$endOfTime]];
            yield $mode . ': no warning' => [$mode, $valid, true, ['--fail-on-warning'], 0, []];
            yield $mode . ': the named warning' => [$mode, $expired, false, ['--fail-on-warning=' . $endOfTime], 5, [$tlsWarning, $endOfTime]];
            yield $mode . ': not the named warning' => [$mode, $valid, false, ['--fail-on-warning=' . $endOfTime], 0, [$tlsWarning]];
            yield $mode . ': one of two names' => [$mode, $valid, false, ['--fail-on-warning=' . $endOfTime, '--fail-on-warning', $tlsWarning], 5, [$tlsWarning]];
            yield $mode . ': a name does not limit the plain option' => [$mode, $valid, false, ['--fail-on-warning=' . $endOfTime, '--fail-on-warning'], 5, [$tlsWarning]];
            yield $mode . ': an empty value is none' => [$mode, $valid, false, ['--fail-on-warning='], 5, [$tlsWarning]];
        }
    }

    /** The scheduler of TYPO3 passes a list that holds an empty text for the option without a value. */
    #[DataProvider('valuesFromCode')]
    public function testTheOptionTakesTheValuesOfCallersOtherThanTheCommandLine(mixed $value, int $exit): void
    {
        $this->fixture = new AdapterRuntimeFixture();
        foreach ([new ConfigCheckCommand($this->fixture->diagnostics), new DoctorCommand($this->fixture->diagnostics)] as $command) {
            self::assertSame($exit, $command->run(new ArrayInput(['--fail-on-warning' => $value]), new NullOutput()));
        }
    }

    /** @return iterable<string,array{mixed,int}> */
    public static function valuesFromCode(): iterable
    {
        yield 'option without a value in the scheduler' => [[''], 5];
        yield 'names in the scheduler' => [['expiredEndpoints', 'tlsVerificationPolicyNotRequired'], 5];
        yield 'another name in the scheduler' => [['expiredEndpoints'], 0];
        yield 'null' => [null, 5];
        yield 'true' => [true, 5];
        yield 'one name' => ['tlsVerificationPolicyNotRequired', 5];
        yield 'another name' => ['expiredEndpoints', 0];
        yield 'not given' => [[], 0];
    }

    public function testAnInvalidConfigurationIsNoWarning(): void
    {
        $this->fixture = new AdapterRuntimeFixture();
        $this->fixture->boot->recordAndBlock('configuration_invalid');
        foreach ([new ConfigCheckCommand($this->fixture->diagnostics), new DoctorCommand($this->fixture->diagnostics)] as $command) {
            self::assertSame(3, $command->run(new ArgvInput(['typo3', '--fail-on-warning', '--fail-on-warning=expiredEndpoints']), new BufferedOutput()));
        }
    }

    #[DataProvider('unknownWarnings')]
    public function testAMistypedWarningIsAUsageErrorAndNoSilentSuccess(string $name): void
    {
        $this->fixture = new AdapterRuntimeFixture(['tls' => ['requireVerification' => true]]);
        $output        = new BufferedOutput();
        $diagnostics   = $this->fixture->diagnostics;
        foreach ([[new ConfigCheckCommand($diagnostics), $diagnostics->configCheck()], [new DoctorCommand($diagnostics), $diagnostics->doctor()]] as [$command, $result]) {
            try {
                $command->run(new ArgvInput(['typo3', '--fail-on-warning', '--fail-on-warning=' . $name]), $output);
                self::fail('The name of the warning has to be refused.');
            } catch (InvalidOptionException $exception) {
                self::assertSame(
                    'The option --fail-on-warning takes no value or one of these: ' . implode(', ', array_keys($result->payload['warnings'])) . '.',
                    $exception->getMessage(),
                );
                self::assertSame('', $output->fetch());
            }
        }
    }

    /** @return iterable<string,array{string}> */
    public static function unknownWarnings(): iterable
    {
        yield 'mistyped' => ['expiredEndpoint'];
        yield 'wrong case' => ['ExpiredEndpoints'];
        yield 'list in one value' => ['expiredEndpoints,expiringEndpoints'];
    }

    #[DataProvider('policies')]
    public function testPolicyCommandParsesEndpointAndNoDnsWithoutSending(
        string $url,
        ?string $endpoint,
        int $exit,
        ?string $reason,
    ): void {
        $this->fixture = new AdapterRuntimeFixture(['endpoints' => ['erp' => AdapterRuntimeFixture::endpoint()]]);
        $command       = new PolicyCheckCommand($this->fixture->diagnostics);
        self::assertSame('http-guard:policy-check', $command->getName());
        self::assertTrue($command->getDefinition()->getArgument('url')->isRequired());
        self::assertTrue($command->getDefinition()->getOption('endpoint')->isValueRequired());
        self::assertFalse($command->getDefinition()->getOption('no-dns')->acceptValue());
        $tester = new CommandTester($command);
        $input  = ['url' => $url, '--no-dns' => true];
        if ($endpoint !== null) {
            $input['--endpoint'] = $endpoint;
        }
        self::assertSame($exit, $tester->execute($input));
        $payload = json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($reason, $payload['reasonCode']);
        self::assertFalse($payload['httpSent']);
        self::assertTrue($payload['diagnosticOnly']);
        self::assertSame($this->fixture->diagnostics->policyCheck($url, $endpoint, true)->payload, $payload);
    }

    /** @return iterable<string,array{string,?string,int,?string}> */
    public static function policies(): iterable
    {
        yield 'private scoped endpoint' => ['https://erp.test/', 'erp', 0, null];
        yield 'private address forbidden' => ['https://127.0.0.1/', null, 2, 'address_forbidden'];
        yield 'offline unverified DNS' => ['https://never-resolve.invalid/', null, 4, 'resolution_unverified'];
        yield 'unknown endpoint' => ['https://erp.test/', 'missing', 2, 'grant_invalid'];
    }

    public function testMissingUrlRemainsARequiredConsoleArgument(): void
    {
        $this->fixture = new AdapterRuntimeFixture();
        $tester        = new CommandTester(new PolicyCheckCommand($this->fixture->diagnostics));
        $this->expectException(RuntimeException::class);
        $tester->execute(['--no-dns' => true]);
    }

    public function testDiagnosticResultWriterPreservesExitCodeAndUnescapedUrls(): void
    {
        $this->fixture = new AdapterRuntimeFixture();
        $command       = new class ($this->fixture->diagnostics) extends AbstractGuardCommand {
            public function render(DiagnosticResult $result, OutputInterface $output): int
            {
                return $this->result($result, $output);
            }
        };
        $output = new BufferedOutput();
        self::assertSame(7, $command->render(new DiagnosticResult(['link' => 'https://example.test/a/b'], 7), $output));
        self::assertSame('{"link":"https://example.test/a/b"}' . PHP_EOL, $output->fetch());
    }

    public function testInvalidJsonFailsBeforeAnyPartialOutput(): void
    {
        $this->fixture = new AdapterRuntimeFixture();
        $command       = new class ($this->fixture->diagnostics) extends AbstractGuardCommand {
            public function render(DiagnosticResult $result, OutputInterface $output): int
            {
                return $this->result($result, $output);
            }
        };
        $output = new BufferedOutput();
        try {
            $command->render(new DiagnosticResult(['unencodable' => NAN], 7), $output);
            self::fail('JSON encoding failure must be visible');
        } catch (JsonException) {
            self::assertSame('', $output->fetch());
        }
    }
}
