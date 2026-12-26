<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Diagnostics;

use Closure;
use Composer\InstalledVersions;
use DateTimeImmutable;
use GuzzleHttp\Psr7\Request;
use Netresearch\HttpGuard\AddressClassifier;
use Netresearch\HttpGuard\ConnectionProfile;
use Netresearch\HttpGuard\GuardConfig;
use Netresearch\HttpGuard\PolicyDecision;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\HttpGuard\SshHostKey;
use Netresearch\HttpGuard\TargetNormalizer;
use Netresearch\HttpGuard\Transport\ConnectionRuntime;
use Netresearch\HttpGuard\Transport\FtpReplyCheck;
use Netresearch\NrHttpGuard\Configuration\ConfigurationLoader;
use Netresearch\NrHttpGuard\Configuration\HostKey;
use Netresearch\NrHttpGuard\Http\MiddlewareRegistry;
use Netresearch\NrHttpGuard\Http\RegistrationMessage;
use Netresearch\NrHttpGuard\Statistics\StatisticsStatus;
use Psr\Container\ContainerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Throwable;
use TYPO3\CMS\Core\Http\Client\GuzzleClientFactory;

/** @internal */
final readonly class DiagnosticsService
{
    /**
     * The container of a former release, which TYPO3 can still use after an update, does not pass the last arguments.
     *
     * The attribute stands for an argument in Services.yaml. While OPcache holds the class of a former release, TYPO3 could
     * not build its new container with an argument that this class does not have.
     *
     * @param Closure(): MiddlewareRegistry                    $registry
     * @param Closure(): \Netresearch\HttpGuard\PolicyEngine   $engine
     * @param Closure(): \Netresearch\HttpGuard\PolicyRegistry $policyRegistry
     * @param (Closure(): StatisticsStatus)|null               $statistics
     */
    public function __construct(
        private ConfigurationLoader $loader,
        private DiagnosticBootState $boot,
        private LegacyConfigurationInventory $legacy,
        private Closure $registry,
        private Closure $engine,
        private Closure $policyRegistry,
        private \Netresearch\HttpGuard\ClockInterface $clock,
        private ?GuzzleClientFactory $clientFactory = null,
        private ?ContainerInterface $container = null,
        #[AutowireServiceClosure(StatisticsStatus::class)]
        private ?Closure $statistics = null,
    ) {}

    public function doctor(): DiagnosticResult
    {
        $curlInfo    = extension_loaded('curl') ? curl_version() : false;
        $curlVersion = is_array($curlInfo) && is_string($curlInfo['version'] ?? null) ? $curlInfo['version'] : null;
        $versions    = ['php' => PHP_VERSION, 'curl' => $curlVersion];
        foreach (['guzzlehttp/guzzle', 'guzzlehttp/promises', 'guzzlehttp/psr7'] as $name) {
            $versions[$name] = InstalledVersions::isInstalled($name) ? InstalledVersions::getPrettyVersion($name) : null;
        }
        $versions['typo3/cms-core'] = (new \TYPO3\CMS\Core\Information\Typo3Version())->getVersion();
        $variables                  = \Netresearch\HttpGuard\Transport\OptionSanitizer::processProxyNames();
        $base                       = [
            'eventVersion' => 1,
            'versions'     => $versions,
            'proxy'        => [
                'processVariablesPresent' => $variables,
                'serverHttpProxyPresent'  => isset($_SERVER['HTTP_PROXY']),
                'valuesRedacted'          => true,
            ],
            'coverage' => [
                'coreRequestFactoryAfterRegistration' => true,
                'incomingPsr15'                       => false,
                'vaultAutomaticallyCovered'           => false,
                'rawGuzzleAutomaticallyCovered'       => false,
                'requestHandlerOverrideCovered'       => false,
                'proxySupported'                      => false,
                'streamHandlerSupported'              => false,
                'earlyBootstrapCallsCovered'          => false,
            ],
            // The container of a former release counts no decisions.
            'statistics' => $this->statistics instanceof Closure ? ($this->statistics)()->report() : ['enabled' => false, 'tableAvailable' => false],
        ];
        try {
            $config = $this->configuration();
            ($this->registry)()->assertValid();
            $protected = $config->mode === 'enforce';
            $obstacle  = $this->obstacle($config, $variables);
            $code      = $obstacle['reasonCode'] !== null ? 3 : ($protected ? 0 : 2);

            return new DiagnosticResult(
                $base + [
                    'mode'           => $config->mode,
                    'policyRevision' => $config->revision,
                    'registryValid'  => true,
                    'warnings'       => $this->warnings($config) + ['refusedHttpSettings' => $obstacle['refusedHttpSettings']],
                    'protected'      => $code === 0,
                    'reasonCode'     => $obstacle['reasonCode'],
                ] + ($obstacle['message'] === '' ? [] : ['message' => $obstacle['message']]),
                $code,
            );
        } catch (PolicyException $exception) {
            return new DiagnosticResult(
                $base + ['registryValid' => false, 'protected' => false, 'reasonCode' => $exception->reasonCode()] + $this->explanation($exception),
                3,
            );
        }
    }

    /**
     * What stops every request, or lets it pass without the guard, although the policy and the handlers are valid. The modes that
     * send a request anyway only get the refused settings as a warning, except for a proxy.
     *
     * @param list<string> $proxyVariables
     *
     * @return array{reasonCode: ?string, message: string, refusedHttpSettings: list<string>|null} null if the settings are not checked
     */
    private function obstacle(GuardConfig $config, array $proxyVariables): array
    {
        try {
            \Netresearch\HttpGuard\Transport\RuntimeSupport::assertSupported();
            \Netresearch\NrHttpGuard\Http\RequestFactoryCompatibility::assertSupported();
        } catch (PolicyException) {
            return ['reasonCode' => 'transport_unsupported', 'message' => '', 'refusedHttpSettings' => null];
        }
        if ($proxyVariables !== []) {
            return [
                'reasonCode' => 'proxy_unsupported',
                'message'    => 'The environment of this process names a proxy in ' . implode(', ', $proxyVariables)
                    . ', and HTTP Guard supports no proxy. The HTTP settings of TYPO3 are only checked without it.',
                'refusedHttpSettings' => null,
            ];
        }
        $refusal  = (new HttpSettingsReview($config))->refusal(MiddlewareRegistry::httpConfiguration());
        $settings = $refusal['settings'] ?? [];
        $enforced = $config->mode === 'enforce';
        $named    = implode('; ', $settings) . ". They are in \$GLOBALS['TYPO3_CONF_VARS']['HTTP'], usually in config/system/settings.php or config/system/additional.php.";
        if ($refusal !== null && ($enforced || $refusal['proxy'])) {
            return [
                'reasonCode'          => $enforced ? $refusal['reasonCode'] : 'proxy_unsupported',
                'message'             => 'No request can pass ' . ($enforced ? '' : 'in enforce mode ') . 'with these HTTP settings of TYPO3: ' . $named,
                'refusedHttpSettings' => $settings,
            ];
        }
        // The container of a former release does not have this name: its HTTP client may send without the guard while TYPO3 boots.
        $clients = $this->container?->has('nr_http_guard.guarded_clients') === true ? $this->clientFactory : null;
        try {
            $message = match (true) {
                !$clients instanceof GuzzleClientFactory => RegistrationMessage::OUTDATED_CONTAINER,
                // The request factory and the container take their clients from this service, which a project can replace.
                !MiddlewareRegistry::guards($clients->getClient()) => RegistrationMessage::clients($clients::class),
                default                                            => '',
            };
        } catch (Throwable) {
            $message = 'TYPO3 cannot create an HTTP client, so every request fails in every mode.' . ($settings === [] ? '' : ' Correct these HTTP settings of TYPO3: ' . $named);
        }

        return ['reasonCode' => $message === '' ? null : 'configuration_invalid', 'message' => $message, 'refusedHttpSettings' => $settings];
    }

    public function configCheck(): DiagnosticResult
    {
        try {
            $config = $this->configuration();

            return new DiagnosticResult(
                [
                    'schemaVersion'      => 1,
                    'mode'               => $config->mode,
                    'policySource'       => $this->loader->source(),
                    'policyRevision'     => $config->revision,
                    'hostKeyFingerprint' => HostKey::fingerprint($config),
                    'endpointCount'      => count($config->data['endpoints']),
                    'connectionCount'    => count($config->connections),
                    'warnings'           => $this->warnings($config),
                    'httpSent'           => false,
                ],
                0,
            );
        } catch (PolicyException $exception) {
            return $this->failure($exception);
        }
    }

    public function legacyReport(): DiagnosticResult
    {
        try {
            $report = $this->legacy->inspect(MiddlewareRegistry::httpConfiguration());

            $explanation = $this->boot->failureExplanation === '' ? [] : ['message' => $this->boot->failureExplanation];

            return new DiagnosticResult(
                $report + ['httpSent' => false, 'reasonCode' => $this->boot->failureReason] + $explanation,
                $this->boot->failureReason === null ? 0 : 3,
            );
        } catch (PolicyException $exception) {
            return $this->failure($exception);
        }
    }

    public function policyCheck(string $url, ?string $endpointId = null, bool $noDns = false): DiagnosticResult
    {
        try {
            $config = $this->configuration();
        } catch (PolicyException $exception) {
            return $this->failure($exception);
        }
        $explanation = '';
        try {
            $decision = $this->evaluate($config, $url, $endpointId, $noDns);
        } catch (PolicyException $exception) {
            $reason = $exception->reasonCode();
            if ($reason === 'configuration_invalid') {
                return $this->failure($exception);
            }
            $explanation = $exception->explanation;
            $missing     = $endpointId !== null && !isset($config->data['endpoints'][$endpointId]);
            $decision    = new PolicyDecision(
                $config->mode,
                // No mode creates a client for a profile that is missing. Every other refusal means what the mode makes of it.
                $missing ? 'deny' : PolicyDecision::refusal($config->mode, $reason),
                $reason,
                $missing ? null : $endpointId,
                $config->revision,
            );
        }

        return new DiagnosticResult(
            [
                'mode'           => $decision->mode,
                'decision'       => $decision->decision,
                'reasonCode'     => $decision->reasonCode,
                'profileId'      => $decision->profileId,
                'policyRevision' => $decision->policyRevision,
                'httpSent'       => false,
                'diagnosticOnly' => true,
            ] + ($explanation === '' ? [] : ['message' => $explanation]),
            $decision->reasonCode === null ? 0 : $this->exitCode($decision->reasonCode),
        );
    }

    private function evaluate(GuardConfig $config, string $url, ?string $endpointId, bool $noDns): PolicyDecision
    {
        $normalizer = new TargetNormalizer();
        $url        = TargetNormalizer::withoutFragment($url);
        $normalizer->assertRawUri($url);
        try {
            $request = new Request('GET', $url);
        } catch (Throwable) {
            throw new PolicyException('invalid_target');
        }
        $target   = $normalizer->normalize($request);
        $registry = ($this->policyRegistry)();
        $context  = $registry->newContext($endpointId);
        // An expired profile refuses every address, so there is nothing to look up. The decision would not name it.
        $registry->validateContext($context);
        if ($noDns && $target->literalIp === null && !array_key_exists($target->host, $config->data['resolver']['staticHosts'])) {
            throw new PolicyException('resolution_unverified');
        }

        // TYPO3 applies this setting to every request, and it decides which of the approved addresses are left.
        return ($this->engine)()->evaluate($request, $context, \Netresearch\HttpGuard\Transport\OptionSanitizer::addressFamily(MiddlewareRegistry::httpConfiguration()));
    }

    /**
     * Without an identifier: the inventory of the connection profiles. With one: the policy
     * decision for that profile. Neither opens a connection.
     */
    public function connectionCheck(?string $connectionId = null, bool $noDns = false): DiagnosticResult
    {
        try {
            $config = $this->configuration();
            if ($connectionId === null) {
                $connections = [];
                foreach (array_keys($config->connections) as $id) {
                    $connections[] = ['id' => $id] + $this->connectionSummary($config, $id);
                }

                return new DiagnosticResult(
                    [
                        'mode'             => $config->mode,
                        'policyRevision'   => $config->revision,
                        'connectionCount'  => count($connections),
                        'connections'      => $connections,
                        'connectionOpened' => false,
                        'diagnosticOnly'   => true,
                    ],
                    0,
                );
            }
            $registry = ($this->policyRegistry)();
            $context  = $registry->newConnectionContext($connectionId);
            $profile  = $config->connections[$connectionId];
            $literal  = filter_var($profile['host'], FILTER_VALIDATE_IP) !== false;
            $approved = [];
            $summary  = $this->connectionSummary($config, $connectionId);
            if ($noDns && !$literal && !$summary['expired'] && !array_key_exists($profile['host'], $config->data['resolver']['staticHosts'])) {
                // Without DNS only a literal target or a static host can be verified. An expired profile is refused
                // before its host is resolved.
                [$verdict, $reason] = ['unverifiable', 'resolution_unverified'];
            } else {
                $decision           = ($this->engine)()->evaluateConnection($context, $approved);
                [$verdict, $reason] = [$decision->decision, $decision->reasonCode];
            }
            if ($verdict === 'allow') {
                // The policy allows the destination; the runtime must also be able to enforce it.
                try {
                    if (in_array($profile['scheme'], ConnectionProfile::FILE_TRANSFER_SCHEMES, true)) {
                        ConnectionRuntime::assertFileTransferSupported($profile['scheme'], $literal);
                        if ($context->mode === 'enforce') {
                            // The client connects to these addresses; an IPv6 one needs a libcurl that can use it.
                            ConnectionRuntime::assertPinSupported($approved);
                        }
                    } else {
                        ConnectionRuntime::assertSocketSupported($profile['scheme'] === 'tls');
                    }
                    if (ConnectionRuntime::processProxyNames() !== []) {
                        throw new PolicyException('proxy_unsupported');
                    }
                } catch (PolicyException $unsupported) {
                    $reason  = $unsupported->reasonCode();
                    $verdict = 'unverifiable';
                }
            }

            return new DiagnosticResult(
                [
                    'mode'           => $config->mode,
                    'decision'       => $verdict,
                    'reasonCode'     => $reason,
                    'profileId'      => $connectionId,
                    'policyRevision' => $config->revision,
                ] + $summary + [
                    'connectionOpened' => false,
                    'diagnosticOnly'   => true,
                ],
                $reason === null ? 0 : $this->exitCode($reason),
            );
        } catch (PolicyException $exception) {
            $failure = $this->failure($exception);
            $payload = $failure->payload;
            unset($payload['httpSent']);

            return new DiagnosticResult($payload + ['connectionOpened' => false], $failure->exitCode);
        }
    }

    /**
     * Non-secret facts of one connection profile.
     *
     * @return array{target:string, client:'fileTransfer'|'socket'|'sshSocket', transportSecurity:'none'|'ssh'|'tls', dataPorts:array{int,int}|null, hostKeyFingerprints:list<string>, reviewOverdue:bool, expired:bool}
     */
    private function connectionSummary(GuardConfig $config, string $connectionId): array
    {
        $profile      = $config->connections[$connectionId];
        $fingerprints = [];
        foreach ($profile['hostPublicKeys'] as $pinned) {
            $key = SshHostKey::parse($pinned);
            if ($key instanceof SshHostKey) {
                $fingerprints[] = $key->fingerprint();
            }
        }
        $now = $this->clock->now();

        return [
            'target' => $profile['target'],
            // The factory method that serves the profile: fileTransfer(), openSshSocket() or openSocket().
            'client' => match (true) {
                in_array($profile['scheme'], ConnectionProfile::FILE_TRANSFER_SCHEMES, true) => 'fileTransfer',
                in_array($profile['scheme'], ConnectionProfile::SSH_SCHEMES, true)           => 'sshSocket',
                default                                                                      => 'socket',
            },
            'transportSecurity' => match ($profile['scheme']) {
                'ftp', 'tcp'  => 'none',
                'sftp', 'ssh' => 'ssh',
                default       => 'tls',
            },
            // Ports an FTP server may name for the data connection; null where there is none.
            'dataPorts'           => in_array($profile['scheme'], ConnectionProfile::FILE_TRANSFER_SCHEMES, true) ? $profile['dataPorts'] ?? FtpReplyCheck::DEFAULT_DATA_PORTS : null,
            'hostKeyFingerprints' => $fingerprints,
            'reviewOverdue'       => $profile['reviewAfter'] !== null && $profile['reviewAfter'] < $now->format('Y-m-d'),
            'expired'             => $profile['expiresAt'] !== null && $now >= new DateTimeImmutable($profile['expiresAt']),
        ];
    }

    private function configuration(): GuardConfig
    {
        if ($this->boot->failureReason !== null) {
            throw new PolicyException($this->boot->failureReason, $this->boot->failureExplanation);
        }

        return $this->loader->load();
    }

    private function failure(PolicyException $exception): DiagnosticResult
    {
        return new DiagnosticResult(
            [
                'decision'       => 'deny',
                'reasonCode'     => $exception->reasonCode(),
                'httpSent'       => false,
                'diagnosticOnly' => true,
            ] + $this->explanation($exception),
            $this->exitCode($exception->reasonCode()),
        );
    }

    private function exitCode(string $reasonCode): int
    {
        return match ($reasonCode) {
            'configuration_invalid', 'transport_unsupported', 'proxy_unsupported' => 3,
            'resolution_unverified'                                               => 4,
            default                                                               => 2,
        };
    }

    /**
     * The message names the cause. The problems are everything that is wrong with the policy: an empty list
     * says that the policy is valid and something else is not, such as a handler of another extension.
     *
     * @return array{message?: string, problems?: list<string>}
     */
    private function explanation(PolicyException $exception): array
    {
        return ($exception->explanation === '' ? [] : ['message' => $exception->explanation])
            + ($exception->reasonCode() === 'configuration_invalid' ? ['problems' => $this->loader->problems()] : []);
    }

    /** @return array<string, bool|list<string>> */
    private function warnings(GuardConfig $config): array
    {
        return (new PolicyReview($config, new AddressClassifier(), $this->clock->now()))->warnings()
            + ['misplacedPolicies' => $this->loader->misplacedPolicies()];
    }
}
