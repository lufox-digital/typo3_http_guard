<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Diagnostics;

use Closure;
use Composer\InstalledVersions;
use GuzzleHttp\Psr7\Request;
use Netresearch\HttpGuard\AddressClassifier;
use Netresearch\HttpGuard\GuardConfig;
use Netresearch\HttpGuard\PolicyDecision;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\HttpGuard\TargetNormalizer;
use Netresearch\NrHttpGuard\Configuration\ConfigurationLoader;
use Netresearch\NrHttpGuard\Configuration\HostKey;
use Netresearch\NrHttpGuard\Http\RegistrationMessage;
use Throwable;

final readonly class DiagnosticsService
{
    /**
     * @param Closure(): \Netresearch\NrHttpGuard\Http\MiddlewareRegistry $registry
     * @param Closure(): \Netresearch\HttpGuard\PolicyEngine              $engine
     * @param Closure(): \Netresearch\HttpGuard\PolicyRegistry            $policyRegistry
     */
    public function __construct(
        private ConfigurationLoader $loader,
        private DiagnosticBootState $boot,
        private LegacyConfigurationInventory $legacy,
        private Closure $registry,
        private Closure $engine,
        private Closure $policyRegistry,
        private \Netresearch\HttpGuard\ClockInterface $clock,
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
     * What stops every request although the policy and the handlers are valid. The modes that send a request
     * anyway only get the refused settings as a warning, except for a proxy.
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
        $refusal  = (new HttpSettingsReview($config))->refusal($this->httpConfiguration());
        $settings = $refusal['settings'] ?? [];
        $enforced = $config->mode === 'enforce';
        if ($refusal === null || !$enforced && !$refusal['proxy']) {
            return ['reasonCode' => null, 'message' => '', 'refusedHttpSettings' => $settings];
        }

        return [
            'reasonCode' => $enforced ? $refusal['reasonCode'] : 'proxy_unsupported',
            'message'    => 'No request can pass ' . ($enforced ? '' : 'in enforce mode ') . 'with these HTTP settings of TYPO3: ' . implode('; ', $settings)
                . ". They are in \$GLOBALS['TYPO3_CONF_VARS']['HTTP'], usually in config/system/settings.php or config/system/additional.php.",
            'refusedHttpSettings' => $settings,
        ];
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
            $report = $this->legacy->inspect($this->httpConfiguration());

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
        try {
            $decision = $this->evaluate($config, $url, $endpointId, $noDns);
        } catch (PolicyException $exception) {
            $reason = $exception->reasonCode();
            if ($reason === 'configuration_invalid') {
                return $this->failure($exception);
            }
            // Refused before the policy was asked: the mode decides what that means, as for every other refusal.
            $decision = new PolicyDecision(
                $config->mode,
                PolicyDecision::refusal($config->mode, $reason),
                $reason,
                isset($config->data['endpoints'][$endpointId ?? '']) ? $endpointId : null,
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
            ],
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
        if ($noDns && $target->literalIp === null && !array_key_exists($target->host, $config->data['resolver']['staticHosts'])) {
            // An expired profile refuses every address, so there is nothing to look up.
            $registry->validateContext($context);
            throw new PolicyException('resolution_unverified');
        }

        // TYPO3 applies this setting to every request, and it decides which of the approved addresses are left.
        return ($this->engine)()->evaluate($request, $context, \Netresearch\HttpGuard\Transport\OptionSanitizer::addressFamily($this->httpConfiguration()));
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

    /** @return array<string, mixed> */
    private function httpConfiguration(): array
    {
        $configuration = $GLOBALS['TYPO3_CONF_VARS'] ?? [];
        if (!is_array($configuration)) {
            throw new PolicyException('configuration_invalid', RegistrationMessage::HTTP);
        }
        $http = $configuration['HTTP'] ?? [];
        if (!is_array($http)) {
            throw new PolicyException('configuration_invalid', RegistrationMessage::HTTP);
        }
        $validated = [];
        foreach ($http as $key => $value) {
            if (!is_string($key)) {
                throw new PolicyException('configuration_invalid', RegistrationMessage::HTTP);
            }
            $validated[$key] = $value;
        }

        return $validated;
    }
}
