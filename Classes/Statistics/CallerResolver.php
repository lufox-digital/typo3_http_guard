<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Statistics;

use Netresearch\NrHttpGuard\Diagnostics\DiagnosticsService;
use Psr\Http\Client\ClientInterface;
use Throwable;
use TYPO3\CMS\Core\Package\PackageManager;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Attributes a policy decision to the package whose code started the request.
 *
 * This is a heuristic over the call stack at decision time: the first frame outside the HTTP
 * plumbing (this extension, Guzzle, PSR HTTP packages, the Core HTTP classes, the compiled
 * container) that calls into that plumbing. Requests whose decision is taken while another
 * package waits for a promise are attributed to the waiting package, and code that bypasses
 * the guard is never seen.
 *
 * @internal
 */
final class CallerResolver implements CallerResolverInterface
{
    public const UNKNOWN = '.unknown';
    public const PROJECT = '.project';
    private const DEPTH  = 64;

    private const PLUMBING = [
        '/guzzlehttp/guzzle/',
        '/guzzlehttp/promises/',
        '/guzzlehttp/psr7/',
        '/psr/http-client/',
        '/psr/http-message/',
        '/cms-core/Classes/Http/',
        '/sysext/core/Classes/Http/',
        // The compiled container holds the classes that Symfony writes for lazy services, HTTP clients among them.
        '/cache/code/di/',
    ];

    private const ENTRY_NAMESPACES = [
        'GuzzleHttp\\',
        'Psr\\Http\\Client\\',
        'Netresearch\\HttpGuard\\',
        'Netresearch\\NrHttpGuard\\',
        'TYPO3\\CMS\\Core\\Http\\Client\\',
    ];

    private const ENTRY_CLASSES = [
        \TYPO3\CMS\Core\Http\RequestFactory::class,
        'TYPO3\\CMS\\Core\\Http\\Client',
    ];

    /** Methods of the DiagnosticsService that ask the policy for a decision and send nothing. */
    private const DIAGNOSTICS = ['policyCheck', 'connectionCheck'];

    private const KIND_PLUMBING = 0;
    private const KIND_LIBRARY  = 1;
    private const KIND_PROJECT  = 2;
    private const KIND_PACKAGE  = 3;

    /** @var list<array{0:string,1:string}>|null path prefix and package key, longest prefix first */
    private ?array $packages = null;

    /** @var array<string,array{0:int,1:string}> */
    private array $files = [];
    private readonly string $ownRoot;

    public function __construct(private readonly PackageManager $packageManager, ?string $ownRoot = null)
    {
        $this->ownRoot = rtrim($this->normalize($ownRoot ?? dirname(__DIR__)), '/') . '/';
    }

    /** Null marks a diagnostic evaluation, which is not a request and must not be counted. */
    public function resolve(): ?string
    {
        return $this->attribute(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, self::DEPTH));
    }

    /**
     * @param array<array-key,mixed> $frames stack frames, innermost first, as debug_backtrace() returns them
     */
    public function attribute(array $frames): ?string
    {
        $frames   = array_values($frames);
        $count    = count($frames);
        $entry    = null;
        $fallback = null;
        for ($index = 0; $index < $count; ++$index) {
            [$file, $class, $function] = $this->frame($frames[$index]);
            if ($class === DiagnosticsService::class && in_array($function, self::DIAGNOSTICS, true)) {
                return null;
            }
            if ($file === '') {
                continue;
            }
            [$kind] = $this->classify($file);
            if ($kind === self::KIND_PLUMBING || $this->isGetUrl($file, $frames[$index + 1] ?? null)) {
                continue;
            }
            $fallback ??= $index;
            if ($this->isHttpEntry($class, $function)) {
                $entry = $index;
                break;
            }
        }
        $entry ??= $fallback;
        if ($entry === null) {
            return self::UNKNOWN;
        }
        [$kind, $label] = $this->classify($this->frame($frames[$entry])[0]);
        if ($kind !== self::KIND_LIBRARY) {
            return $label;
        }
        // A plain library was used by someone: prefer the first TYPO3 package or project file
        // from here outwards. The library's own frame is neither, so the search may start at it.
        for ($index = $entry; $index < $count; ++$index) {
            [$file, $class, $function] = $this->frame($frames[$index]);
            if ($class === DiagnosticsService::class && in_array($function, self::DIAGNOSTICS, true)) {
                return null;
            }
            if ($file === '') {
                continue;
            }
            [$outerKind, $outerLabel] = $this->classify($file);
            if ($outerKind === self::KIND_PACKAGE || $outerKind === self::KIND_PROJECT) {
                return $outerLabel;
            }
        }

        return $label;
    }

    /** @return array{0:string,1:string,2:string} file, class and function of a frame */
    private function frame(mixed $frame): array
    {
        if (!is_array($frame)) {
            return ['', '', ''];
        }
        $file     = $frame['file'] ?? null;
        $class    = $frame['class'] ?? null;
        $function = $frame['function'] ?? null;

        return [is_string($file) ? $file : '', is_string($class) ? $class : '', is_string($function) ? $function : ''];
    }

    private function isHttpEntry(string $class, string $function): bool
    {
        if ($function === '__invoke' || str_contains($function, '{closure')) {
            return false;
        }
        if ($class === GeneralUtility::class) {
            return $function === 'getUrl';
        }
        if (in_array($class, self::ENTRY_CLASSES, true)) {
            return true;
        }
        foreach (self::ENTRY_NAMESPACES as $namespace) {
            if (str_starts_with($class, $namespace)) {
                return true;
            }
        }

        // The class of a lazy client has a generated name without a namespace.
        return is_a($class, ClientInterface::class, true);
    }

    /** GeneralUtility::getUrl() forwards to the RequestFactory; its own frame is plumbing. */
    private function isGetUrl(string $file, mixed $outer): bool
    {
        if (!str_ends_with($this->normalize($file), '/Classes/Utility/GeneralUtility.php')) {
            return false;
        }
        [, $class, $function] = $this->frame($outer);

        return $class === GeneralUtility::class && $function === 'getUrl';
    }

    /** @return array{0:int,1:string} kind and label of the code in a file */
    private function classify(string $file): array
    {
        if (isset($this->files[$file])) {
            return $this->files[$file];
        }
        if (count($this->files) >= 512) {
            $this->files = [];
        }

        return $this->files[$file] = $this->classifyPath($this->normalize($file));
    }

    /** @return array{0:int,1:string} */
    private function classifyPath(string $path): array
    {
        if (str_starts_with($path, $this->ownRoot)) {
            return [self::KIND_PLUMBING, ''];
        }
        foreach (self::PLUMBING as $fragment) {
            if (str_contains($path, $fragment)) {
                return [self::KIND_PLUMBING, ''];
            }
        }
        foreach ($this->packages() as [$prefix, $key]) {
            if (str_starts_with($path, $prefix)) {
                return [self::KIND_PACKAGE, $key];
            }
        }
        if (preg_match('~/vendor/([^/]+)/([^/]+)/~', $path, $match) === 1) {
            $name = strtolower($match[1] . '/' . $match[2]);
            if (preg_match('~^[a-z0-9_.-]{1,60}/[a-z0-9_.-]{1,60}$~D', $name) === 1) {
                return [self::KIND_LIBRARY, $name];
            }
        }

        return [self::KIND_PROJECT, self::PROJECT];
    }

    /** @return list<array{0:string,1:string}> */
    private function packages(): array
    {
        if ($this->packages !== null) {
            return $this->packages;
        }
        $entries = [];
        try {
            foreach ($this->packageManager->getActivePackages() as $package) {
                $key = $package->getPackageKey();
                if (preg_match('/^[A-Za-z0-9_.-]{1,60}$/D', $key) !== 1) {
                    continue;
                }
                $path     = $package->getPackagePath();
                $resolved = realpath($path);
                foreach ([$path, $resolved === false ? '' : $resolved] as $candidate) {
                    $candidate = rtrim($this->normalize($candidate), '/');
                    if ($candidate !== '') {
                        $entries[$candidate . '/'] = $key;
                    }
                }
            }
        } catch (Throwable) {
            $entries = [];
        }
        uksort($entries, static fn (string $left, string $right): int => strlen($right) <=> strlen($left));
        $packages = [];
        foreach ($entries as $prefix => $key) {
            $packages[] = [$prefix, $key];
        }

        return $this->packages = $packages;
    }

    private function normalize(string $path): string
    {
        return DIRECTORY_SEPARATOR === '/' ? $path : str_replace('\\', '/', $path);
    }
}
