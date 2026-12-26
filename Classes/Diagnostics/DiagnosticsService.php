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
use Netresearch\HttpGuard\ConnectionProfile;
use Netresearch\HttpGuard\GuardConfig;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\HttpGuard\SshHostKey;
use Netresearch\HttpGuard\TargetNormalizer;
use Netresearch\HttpGuard\Transport\ConnectionRuntime;
use Netresearch\HttpGuard\Transport\FtpReplyCheck;
use Netresearch\NrHttpGuard\Configuration\ConfigurationLoader;
use Netresearch\NrHttpGuard\Http\MiddlewareRegistry;
use Netresearch\NrHttpGuard\Statistics\StatisticsStatus;
use Psr\Container\ContainerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Throwable;
use TYPO3\CMS\Core\Http\Client\GuzzleClientFactory;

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
            $httpProxy = $this->httpConfiguration()['proxy'] ?? null;
            $hasProxy  = $variables !== [] || !in_array($httpProxy, [null, '', false, []], true);
            $supported = true;
            try {
                \Netresearch\HttpGuard\Transport\RuntimeSupport::assertSupported();
                \Netresearch\NrHttpGuard\Http\RequestFactoryCompatibility::assertSupported();
            } catch (PolicyException) {
                $supported = false;
            }
            $bypassed = $this->bypassed();
            $code     = !$supported || $hasProxy || $bypassed ? 3 : ($protected ? 0 : 2);

            return new DiagnosticResult(
                $base + [
                    'mode'           => $config->mode,
                    'policyRevision' => $config->revision,
                    'registryValid'  => true,
                    'warnings'       => $this->warnings($config),
                    'protected'      => $protected && $supported && !$hasProxy && !$bypassed,
                    'reasonCode'     => match (true) {
                        !$supported => 'transport_unsupported',
                        $hasProxy   => 'proxy_unsupported',
                        $bypassed   => 'configuration_invalid',
                        default     => null,
                    },
                ],
                $code,
            );
        } catch (PolicyException $exception) {
            return new DiagnosticResult(
                $base + ['registryValid' => false, 'protected' => false, 'reasonCode' => $exception->reasonCode()],
                3,
            );
        }
    }

    /** Whether the request factory or the HTTP client in the container may send a request that nothing judges. */
    private function bypassed(): bool
    {
        // TYPO3 built the container from the files of an earlier version, so its client may send without the guard while TYPO3 boots.
        $outdated = $this->container?->has('nr_http_guard.guarded_clients') !== true;

        // The request factory and the container take their clients from this service.
        return $outdated || $this->clientFactory instanceof GuzzleClientFactory && !MiddlewareRegistry::guardsClientsOf($this->clientFactory);
    }

    public function configCheck(): DiagnosticResult
    {
        try {
            $config = $this->configuration();

            return new DiagnosticResult(
                [
                    'schemaVersion'   => 1,
                    'mode'            => $config->mode,
                    'policyRevision'  => $config->revision,
                    'endpointCount'   => count($config->data['endpoints']),
                    'connectionCount' => count($config->connections),
                    'warnings'        => $this->warnings($config),
                    'httpSent'        => false,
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
            $report = $this->legacy->inspect($this->httpConfiguration());

            return new DiagnosticResult(
                $report + ['httpSent' => false, 'reasonCode' => $this->boot->failureReason],
                $this->boot->failureReason === null ? 0 : 3,
            );
        } catch (PolicyException $exception) {
            return $this->failure($exception);
        }
    }

    public function policyCheck(string $url, ?string $endpointId = null, bool $noDns = false): DiagnosticResult
    {
        try {
            $config     = $this->configuration();
            $normalizer = new TargetNormalizer();
            $normalizer->assertRawUri($url);
            try {
                $request = new Request('GET', $url);
            } catch (Throwable) {
                throw new PolicyException('invalid_target');
            }
            $target = $normalizer->normalize($request);
            if ($noDns && $target->literalIp === null && !array_key_exists($target->host, $config->data['resolver']['staticHosts'])) {
                throw new PolicyException('resolution_unverified');
            }
            $context = ($this->policyRegistry)()->newContext($endpointId);
            // TYPO3 applies this setting to every request, and it decides which of the approved addresses are left.
            $decision = ($this->engine)()->evaluate($request, $context, \Netresearch\HttpGuard\Transport\OptionSanitizer::addressFamily($this->httpConfiguration()));
            $code     = match ($decision->reasonCode) {
                'configuration_invalid', 'transport_unsupported', 'proxy_unsupported' => 3,
                'resolution_unverified'                                               => 4,
                default                                                               => $decision->decision === 'allow' ? 0 : 2,
            };

            return new DiagnosticResult(
                [
                    'mode'           => $decision->mode,
                    'decision'       => $decision->decision,
                    'reasonCode'     => $decision->reasonCode,
                    'profileId'      => $decision->profileId,
                    'policyRevision' => $decision->policyRevision,
                    'httpSent'       => false,
                    'diagnosticOnly' => true,
                ],
                $code,
            );
        } catch (PolicyException $exception) {
            return $this->failure($exception);
        }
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
            $code = match ($reason) {
                'transport_unsupported', 'proxy_unsupported' => 3,
                'resolution_unverified'                      => 4,
                default                                      => $verdict === 'allow' ? 0 : 2,
            };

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
                $code,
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
            throw new PolicyException($this->boot->failureReason);
        }

        return $this->loader->load();
    }

    private function failure(PolicyException $exception): DiagnosticResult
    {
        $code = match ($exception->reasonCode()) {
            'configuration_invalid', 'transport_unsupported', 'proxy_unsupported' => 3,
            'resolution_unverified'                                               => 4,
            default                                                               => 2,
        };

        return new DiagnosticResult(
            [
                'decision'       => 'deny',
                'reasonCode'     => $exception->reasonCode(),
                'httpSent'       => false,
                'diagnosticOnly' => true,
            ],
            $code,
        );
    }

    /** @return array{overdueEndpointReviews: list<string>, overdueConnectionReviews: list<string>, tlsVerificationPolicyNotRequired: bool} */
    private function warnings(GuardConfig $config): array
    {
        return [
            'overdueEndpointReviews'           => $this->overdueReviews($config->data['endpoints']),
            'overdueConnectionReviews'         => $this->overdueReviews($config->connections),
            'tlsVerificationPolicyNotRequired' => $config->data['tls']['requireVerification'] === false,
        ];
    }

    /**
     * @param array<string, array{reviewAfter: ?string, ...}> $profiles
     *
     * @return list<string> Identifiers of the profiles whose review date has passed
     */
    private function overdueReviews(array $profiles): array
    {
        $overdue = [];
        $today   = $this->clock->now()->format('Y-m-d');
        foreach ($profiles as $id => $profile) {
            if ($profile['reviewAfter'] !== null && $profile['reviewAfter'] < $today) {
                $overdue[] = $id;
            }
        }

        return $overdue;
    }

    /** @return array<string, mixed> */
    private function httpConfiguration(): array
    {
        $configuration = $GLOBALS['TYPO3_CONF_VARS'] ?? [];
        if (!is_array($configuration)) {
            throw new PolicyException('configuration_invalid');
        }
        $http = $configuration['HTTP'] ?? [];
        if (!is_array($http)) {
            throw new PolicyException('configuration_invalid');
        }
        $validated = [];
        foreach ($http as $key => $value) {
            if (!is_string($key)) {
                throw new PolicyException('configuration_invalid');
            }
            $validated[$key] = $value;
        }

        return $validated;
    }
}
