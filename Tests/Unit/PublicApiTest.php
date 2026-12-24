<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit;

use FilesystemIterator;
use Netresearch\HttpGuard\Client\GuardedClientFactory;
use Netresearch\HttpGuard\Client\GuardedConnectionFactory;
use Netresearch\HttpGuard\ConnectionClientFactoryInterface;
use Netresearch\HttpGuard\EndpointClientFactoryInterface;
use Netresearch\HttpGuard\FileTransferClientInterface;
use Netresearch\HttpGuard\GuardedSocket;
use Netresearch\HttpGuard\OutboundConnectionException;
use Netresearch\HttpGuard\OutboundPolicyExceptionInterface;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\HttpGuard\PublicFetchClientInterface;
use Netresearch\HttpGuard\PublicFetchLimitException;
use Netresearch\HttpGuard\PublicFetchLimits;
use Netresearch\HttpGuard\TargetNormalizer;
use Netresearch\HttpGuard\TransferCredentials;
use Netresearch\NrHttpGuard\Tests\Fixtures\ExtensionContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\RuntimeException;

/** Authors of other extensions have to see what they may use, and what can change with every version. */
final class PublicApiTest extends TestCase
{
    /** Whoever adds a class here or takes one away changes the public API: say so in the changelog. */
    private const PUBLIC = [
        ConnectionClientFactoryInterface::class,
        EndpointClientFactoryInterface::class,
        FileTransferClientInterface::class,
        GuardedSocket::class,
        OutboundConnectionException::class,
        OutboundPolicyExceptionInterface::class,
        PolicyException::class,
        PublicFetchClientInterface::class,
        PublicFetchLimitException::class,
        PublicFetchLimits::class,
        TargetNormalizer::class,
        TransferCredentials::class,
    ];

    public function testEveryClassSaysWhetherItIsPublic(): void
    {
        $public   = [];
        $unmarked = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::root() . '/Classes', FilesystemIterator::SKIP_DOTS)) as $file) {
            $source = (string) file_get_contents((string) $file);
            // The comment directly above the class, with its attributes in between.
            preg_match('~^(?:/\*\*(?<comment>(?:(?!\*/).)*)\*/\n)?(?:#\[[^\n]*\n)*(?:(?:final|abstract|readonly) )*(?:class|interface|trait|enum) (?<name>\w+)~ms', $source, $class);
            preg_match('/^namespace (.+);$/m', $source, $namespace);
            preg_match_all('/@(api|internal)\b/', $class['comment'] ?? '', $marks);
            if (count($marks[1]) !== 1) {
                $unmarked[] = substr((string) $file, strlen(self::root()) + 1);
            } elseif ($marks[1] === ['api']) {
                $public[] = $namespace[1] . '\\' . $class['name'];
            }
        }
        self::assertSame([], $unmarked, 'The comment of a class needs either @internal or @api.');
        sort($public);
        self::assertSame(self::PUBLIC, $public);
    }

    #[DataProvider('manuals')]
    public function testTheManualNamesThePublicClasses(string $page): void
    {
        $text = (string) file_get_contents(self::root() . $page);
        self::assertSame(1, preg_match('/^\.\. _api-stability:$(.*?)^\.\. _/ms', $text, $section), 'The section about the public API is missing');
        preg_match_all('/:php:`(Netresearch\\\\HttpGuard\\\\\w+)`/', $section[1], $names);
        $listed = $names[1];
        sort($listed);
        self::assertSame(self::PUBLIC, $listed);
    }

    /** @return iterable<string,array{string}> */
    public static function manuals(): iterable
    {
        yield 'English' => ['/Documentation/Api/Index.rst'];
        yield 'German' => ['/Documentation/Localization.de_DE/Api/Index.rst'];
    }

    /** @param class-string $exception */
    #[DataProvider('codes')]
    public function testEveryCodeHasAConstantOfItsName(string $exception, string $list): void
    {
        $constants = (new ReflectionClass($exception))->getConstants();
        $codes     = $constants[$list];
        unset($constants[$list]);
        self::assertSame($codes, array_values($constants));
        self::assertSame(array_map(strtoupper(...), $codes), array_keys($constants));
    }

    /** @return iterable<string,array{class-string,string}> */
    public static function codes(): iterable
    {
        yield 'reasons of a refusal' => [PolicyException::class, 'REASONS'];
        yield 'categories of a failed connection' => [OutboundConnectionException::class, 'CATEGORIES'];
    }

    /** They are no public API. An extension that asks for one has to learn that when the container is built. */
    #[DataProvider('internalFactories')]
    public function testTheContainerDoesNotHandOutAnInternalFactory(string $factory, string $method): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($factory);
        new ExtensionContainer([], static function (ContainerBuilder $container) use ($method): void {
            $consumer = new class {
                public function __construct(public ?object $factory = null) {}

                public static function clients(GuardedClientFactory $factory): self
                {
                    return new self($factory);
                }

                public static function connections(GuardedConnectionFactory $factory): self
                {
                    return new self($factory);
                }
            };
            $container->register('fixture', $consumer::class)->setFactory([$consumer::class, $method])->setAutowired(true)->setPublic(true);
        });
    }

    /** @return iterable<string,array{class-string,string}> */
    public static function internalFactories(): iterable
    {
        yield 'HTTP clients' => [GuardedClientFactory::class, 'clients'];
        yield 'connections' => [GuardedConnectionFactory::class, 'connections'];
    }

    private static function root(): string
    {
        return dirname(__DIR__, 2);
    }
}
