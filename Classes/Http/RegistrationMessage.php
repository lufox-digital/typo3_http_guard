<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Http;

use Netresearch\HttpGuard\Transport\BoundaryMiddleware;
use Netresearch\HttpGuard\Transport\TerminalGuardMiddleware;
use Psr\Http\Message\RequestFactoryInterface;
use TYPO3\CMS\Core\Http\Client\GuzzleClientFactory;
use TYPO3\CMS\Core\Http\RequestFactory;

/**
 * Words why a registration is invalid. Whether it is invalid is decided where the exception is thrown.
 *
 * The texts reach logs, pages and commands. They name classes and the keys of handlers, and no other
 * configured value.
 *
 * @internal
 */
final class RegistrationMessage
{
    public const HTTP = "\$GLOBALS['TYPO3_CONF_VARS']['HTTP'] must be an array with names as keys.";

    /** Something asked for a client of an endpoint profile or for Public Fetch before the registration. */
    public const EARLY_CLIENT = 'HTTP Guard is not registered yet, because TYPO3 has not completed booting. Ask for this client when it has to send, not in an ext_localconf.php or in the constructor of a log writer.';

    /** Something created the services of the guard before the last ext_localconf.php had set the policy. */
    public const EARLY_POLICY = "\$GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard'] changed after an extension had used a service of HTTP Guard, for example a connection client in its ext_localconf.php."
        . ' Set the whole policy in config/system/additional.php, or use the service after TYPO3 has booted.';

    public const CHANGED_POLICY = 'The policy of HTTP Guard changed while TYPO3 booted again in the same process.';

    /** TYPO3 compiled its service container from files that lack the present configuration of the services. */
    public const OUTDATED_CONTAINER = 'TYPO3 built its service container from the files of HTTP Guard 0.2.0 or earlier, so its HTTP client may send without the guard.'
        . ' Reload PHP-FPM, flush all caches and, if OPcache does not check the files, reload PHP-FPM once more.';

    private const HANDLERS = "\$GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler']";

    /** The first thing that is wrong with the handlers, before or after HTTP Guard has added its own. */
    public static function handlers(mixed $handlers): string
    {
        if (!is_array($handlers)) {
            return self::HANDLERS . ' must be an array of callables.';
        }
        foreach ($handlers as $key => $handler) {
            if (!is_callable($handler)) {
                return self::entry($key, $handlers) . ' is not callable.';
            }
            $reserved = $key === MiddlewareRegistry::BOUNDARY || $key === MiddlewareRegistry::TERMINAL;
            if ($reserved !== ($handler instanceof BoundaryMiddleware || $handler instanceof TerminalGuardMiddleware)) {
                return self::entry($key, $handlers) . ($reserved ? ' is a foreign handler under a key of HTTP Guard.' : ' is a handler of HTTP Guard under a foreign key.');
            }
        }
        if (!isset($handlers[MiddlewareRegistry::BOUNDARY], $handlers[MiddlewareRegistry::TERMINAL])) {
            return self::HANDLERS . ' does not contain the handlers of HTTP Guard. TYPO3 has not completed booting, or something replaced the array afterwards.';
        }
        $keys = array_keys($handlers);
        $late = ' Other handlers have to be set before TYPO3 has booted, for example in ext_localconf.php.';
        if ($keys[0] !== MiddlewareRegistry::BOUNDARY) {
            return self::entry($keys[0], $handlers) . ' comes before the first handler of HTTP Guard.' . $late;
        }
        if ($keys[count($keys) - 1] !== MiddlewareRegistry::TERMINAL) {
            return self::entry($keys[count($keys) - 1], $handlers) . ' comes after the last handler of HTTP Guard.' . $late;
        }

        return self::HANDLERS . ' contains handlers of HTTP Guard from another registration.';
    }

    /** The entry of the request factory in SYS.Objects, for GeneralUtility::makeInstance(). */
    public static function replacement(mixed $mapping, string $expected): string
    {
        $entry = "\$GLOBALS['TYPO3_CONF_VARS']['SYS']['Objects'][" . RequestFactory::class . "::class]['className']";
        if ($mapping === null) {
            return $entry . ' is not set. TYPO3 has not loaded ext_localconf.php of HTTP Guard yet, or something removed the entry afterwards.';
        }
        $className = is_array($mapping) ? $mapping['className'] ?? null : null;
        $found     = is_string($className) && preg_match('/^\\\\?[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*$/D', $className) === 1 ? $className : 'no class name';

        return $entry . ' is ' . $found . '. It has to be ' . $expected . ': another extension or the configuration replaces the request factory too.';
    }

    public static function factory(mixed $service, string $expected): string
    {
        return 'The service ' . RequestFactory::class . ' is of the type ' . get_debug_type($service) . '. It has to be of the type ' . $expected
            . ': another extension defines or decorates this service.';
    }

    /** A second factory of the Core, which sends requests. One that only creates request objects is not refused. */
    public static function psrFactory(RequestFactory $service): string
    {
        return 'The service ' . RequestFactoryInterface::class . ' is of the type ' . get_debug_type($service) . ', which can send requests. It has to be the same object as the service '
            . RequestFactory::class . ': another extension defines, decorates or aliases it.';
    }

    /** The request factory of the TYPO3 Core, which the one of HTTP Guard hands the requests on to. */
    public static function original(RequestFactory $factory): string
    {
        return 'The service ' . RequestFactory::class . ' was of the type ' . get_debug_type($factory)
            . ' before HTTP Guard replaced it. It has to be the class of the TYPO3 Core: another extension defines or decorates this service.';
    }

    /** The client factory that code passed on when it created a request factory itself. */
    public static function clientFactory(string $class): string
    {
        // PHP adds the path of the file to the name of an anonymous class.
        return 'This request factory was created with a client factory of the type ' . explode("\0", $class, 2)[0] . '. It has to be of the type '
            . GuzzleClientFactory::class . ' or of the one that the container uses: any other can leave out the handlers of HTTP Guard.';
    }

    /** The service from which the request factory and the container take their clients. */
    public static function clients(string $class): string
    {
        return 'The service ' . GuzzleClientFactory::class . ' is of the type ' . explode("\0", $class, 2)[0]
            . '. Its clients do not contain the handlers of HTTP Guard, so nothing judges their requests: the project or another extension defines or decorates this service.';
    }

    /** What the client factory of the TYPO3 Core returned. */
    public static function client(object $client): string
    {
        return 'The client factory of the TYPO3 Core returned an object of the type ' . get_debug_type($client)
            . '. It has to be a GuzzleHttp\Client with a handler stack: another extension replaces the factory.';
    }

    /**
     * Keys are names such as "vendor/logger" or a class. Any other text could hold a value: its position names it.
     *
     * @param array<array-key,mixed> $handlers
     */
    private static function entry(int|string $key, array $handlers): string
    {
        return match (true) {
            is_int($key)                                                     => self::HANDLERS . '[' . $key . ']',
            preg_match('~^[A-Za-z][A-Za-z0-9_./\\\\-]{0,99}$~D', $key) === 1 => self::HANDLERS . "['" . $key . "']",
            default                                                          => 'Entry ' . ((int) array_search($key, array_keys($handlers), true) + 1) . ' of ' . self::HANDLERS,
        };
    }
}
