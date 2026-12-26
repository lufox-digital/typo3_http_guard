<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Fixtures;

use DateTimeImmutable;
use GuzzleHttp\Client;
use LogicException;
use Netresearch\HttpGuard\ClockInterface;
use Netresearch\HttpGuard\DecisionEvent;
use Netresearch\HttpGuard\DecisionReporterInterface;
use Netresearch\HttpGuard\DnsAnswer;
use Netresearch\HttpGuard\DnsQueryInterface;
use Netresearch\HttpGuard\GuardConfig;
use Netresearch\HttpGuard\ResolverInterface;
use Netresearch\HttpGuard\StaticThenDnsResolver;
use Netresearch\NrHttpGuard\Diagnostics\DiagnosticsService;
use Netresearch\NrHttpGuard\EventListener\RegisterGuardListener;
use Netresearch\NrHttpGuard\Http\RequestFactoryCompatibility;
use Psr\Container\ContainerInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;
use Symfony\Component\DependencyInjection\Reference;
use TYPO3\CMS\Core\Core\Event\BootCompletedEvent;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\Client\GuzzleClientFactory;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Log\LogManager;
use TYPO3\CMS\Core\Package\PackageManager;

/**
 * The container that the TYPO3 Core builds from the service files of HTTP Guard, without the rest of
 * TYPO3. A test starts it with the settings of an installation and the command that is run.
 *
 * Time stands still, and names resolve only if the policy maps them: nothing leaves the process.
 */
final class ExtensionContainer
{
    public const NOW = '2026-12-24T12:00:00Z';

    public readonly ContainerInterface $services;

    /** @var list<DecisionEvent> */
    public array $events = [];

    private readonly mixed $settings;

    private readonly mixed $arguments;

    /** @var array<string,string> */
    private array $proxyVariables = [];

    /**
     * @param array<string,mixed>                    $settings  the TYPO3_CONF_VARS of the installation
     * @param (callable(ContainerBuilder):void)|null $extension the services of another extension
     */
    public function __construct(array $settings, ?callable $extension = null)
    {
        $this->settings  = $GLOBALS['TYPO3_CONF_VARS'] ?? null;
        $this->arguments = $_SERVER['argv'];
        foreach (getenv() as $name => $value) {
            if (in_array(strtolower($name), ['http_proxy', 'https_proxy', 'all_proxy', 'no_proxy'], true)) {
                $this->proxyVariables[$name] = $value;
                putenv($name);
            }
        }
        $GLOBALS['TYPO3_CONF_VARS'] = array_replace_recursive(
            [
                'LOG'  => [],
                'SYS'  => ['Objects' => [RequestFactory::class => ['className' => RequestFactoryCompatibility::replacementClass()]]],
                'HTTP' => ['allowed_hosts' => ['webhooks' => null], 'proxy' => null, 'verify' => true, 'handler' => []],
            ],
            $settings,
        );
        $container = new ContainerBuilder();
        // What the Core provides, as far as HTTP Guard needs it.
        $container->setAlias(ContainerInterface::class, 'service_container');
        $container->register(LogManager::class);
        foreach ([ConnectionPool::class, PackageManager::class] as $id) {
            $container->register($id)->setSynthetic(true)->setPublic(true);
        }
        $container->register(GuzzleClientFactory::class)->setPublic(true);
        $container->register(RequestFactory::class)->setAutowired(true)->setPublic(true);
        $container->setAlias(RequestFactoryInterface::class, RequestFactory::class)->setPublic(true);
        $container->register(Client::class)->setFactory([new Reference(GuzzleClientFactory::class), 'getClient'])->setPublic(true);
        $container->setAlias(ClientInterface::class, Client::class)->setPublic(true);
        $files = new FileLocator(dirname(__DIR__, 2) . '/Configuration');
        (new PhpFileLoader($container, $files))->load('Services.php');
        (new YamlFileLoader($container, $files))->load('Services.yaml');
        $container->getDefinition(ResolverInterface::class)->setFactory([self::class, 'resolver'])->setArguments([new Reference(GuardConfig::class), new Reference(ClockInterface::class)]);
        foreach ([ClockInterface::class, DecisionReporterInterface::class] as $id) {
            $container->removeAlias($id);
            $container->register($id)->setSynthetic(true)->setPublic(true);
        }
        $container->getDefinition(DiagnosticsService::class)->setPublic(true);
        $container->getDefinition(RegisterGuardListener::class)->setPublic(true);
        if ($extension !== null) {
            $extension($container);
        }
        $container->compile();
        $container->set(ClockInterface::class, new class implements ClockInterface {
            public function now(): DateTimeImmutable
            {
                return new DateTimeImmutable(ExtensionContainer::NOW);
            }

            public function monotonic(): float
            {
                return 1000.0;
            }
        });
        $container->set(DecisionReporterInterface::class, new class ($this) implements DecisionReporterInterface {
            public function __construct(private readonly ExtensionContainer $container) {}

            public function report(DecisionEvent $event): void
            {
                $this->container->events[] = $event;
            }
        });
        $this->services = $container;
    }

    /** The resolver of the extension, without a name server. */
    public static function resolver(GuardConfig $config, ClockInterface $clock): ResolverInterface
    {
        return new StaticThenDnsResolver($config, new class implements DnsQueryInterface {
            public function query(string $absoluteFqdn, int $qtype): DnsAnswer
            {
                throw new LogicException('This test must not ask a name server.');
            }
        }, $clock);
    }

    /** TYPO3 has booted and dispatches the event, on which HTTP Guard registers its handlers. */
    public function boot(string ...$arguments): self
    {
        $_SERVER['argv'] = ['typo3', ...$arguments];
        $listener        = $this->services->get(RegisterGuardListener::class);
        assert($listener instanceof RegisterGuardListener);
        $listener(new BootCompletedEvent(false));

        return $this;
    }

    public function diagnostics(): DiagnosticsService
    {
        $diagnostics = $this->services->get(DiagnosticsService::class);
        assert($diagnostics instanceof DiagnosticsService);

        return $diagnostics;
    }

    public function restore(): void
    {
        $_SERVER['argv'] = $this->arguments;
        if ($this->settings === null) {
            unset($GLOBALS['TYPO3_CONF_VARS']);
        } else {
            $GLOBALS['TYPO3_CONF_VARS'] = $this->settings;
        }
        foreach ($this->proxyVariables as $name => $value) {
            putenv($name . '=' . $value);
        }
    }
}
