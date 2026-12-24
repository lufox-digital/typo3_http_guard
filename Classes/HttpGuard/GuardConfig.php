<?php

/*
 * SPDX-License-Identifier: MIT
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * @internal
 *
 * @phpstan-type EndpointConfiguration array{origin:string, allowedCidrs:list<string>, methods:list<string>, redirects:'none'|'same-origin', allowLoopback:bool, purpose:string, owner:string, reviewAfter:?string, expiresAt:?string}
 * @phpstan-type ResolverConfiguration array{staticHosts:array<string,list<string>>, cacheTtlSeconds:int, cacheMaxHosts:int, maxAddresses:int, maxCnameHops:int}
 * @phpstan-type LoggingConfiguration array{allowedSampleRate:int|float, hostMode:'hash'|'plain', hostHmacKeyEnv:?string, denyRateLimitPerMinute:int}
 * @phpstan-type ValidatedConfiguration array{schemaVersion:1, mode:'enforce'|'observe'|'disabled', deniedCidrs:list<string>, endpoints:array<string,EndpointConfiguration>, resolver:ResolverConfiguration, redirects:array{max:int}, tls:array{requireVerification:bool}, logging:LoggingConfiguration}
 * @phpstan-type ConnectionConfiguration array{scheme:'ftp'|'ftpes'|'ftps'|'sftp'|'ssh'|'tcp'|'tls', host:string, port:int, target:string, allowedCidrs:list<string>, allowLoopback:bool, hostPublicKeys:list<string>, caFile:?string, dataPorts:array{int,int}|null, purpose:string, owner:string, reviewAfter:?string, expiresAt:?string}
 */
final readonly class GuardConfig
{
    /** Schemes a connection profile may bind; none of them is ever available without a profile. */
    public const CONNECTION_SCHEMES = ['ftp', 'ftpes', 'ftps', 'sftp', 'ssh', 'tcp', 'tls'];

    /** @internal What an ID of a profile looks like. Text of this form can be printed, also when no profile has the ID. */
    public const PROFILE_ID = '/^[A-Za-z0-9][A-Za-z0-9_.-]{0,63}$/D';

    /**
     * @param ValidatedConfiguration                $data
     * @param array<string,ConnectionConfiguration> $connections Bound non-HTTP destinations, kept apart from the HTTP document
     */
    private function __construct(
        public string $mode,
        public string $revision,
        public array $data,
        public array $connections = [],
    ) {}

    /**
     * Accepts a policy only if nothing in it is refused: a policy is never corrected, and no part of
     * an invalid one takes effect.
     *
     * @param array<array-key,mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $problems               = [];
        [$policy, $connections] = self::read($data, $problems);
        if ($problems !== []) {
            throw new PolicyException('configuration_invalid', 'The policy is invalid: ' . $problems[0] . '.');
        }
        // An installation without connection profiles keeps the revision of the HTTP-only document.
        $revision = self::revision($connections === [] ? $policy : $policy + ['connections' => $connections]);

        return new self($policy['mode'], $revision, $policy, $connections);
    }

    /**
     * What is wrong with a policy: one entry for each refused option, with its path and what is
     * expected there, such as "mode must be enforce, observe or disabled".
     *
     * An entry never holds a configured value. List entries, static hosts and keys that are no plain
     * names are named by their position, counted from 1: "endpoints.erp.allowedCidrs#2".
     *
     * @param array<array-key,mixed> $data
     *
     * @return list<string> empty for a valid policy
     */
    public static function problems(array $data): array
    {
        $problems = [];
        self::read($data, $problems);

        return $problems;
    }

    /**
     * Reads every option, also after a refused one. A refused option adds a problem and leaves a
     * placeholder in the result: the result is a policy only if there is no problem.
     *
     * @param array<array-key,mixed> $data
     * @param list<string>           $problems
     *
     * @return array{ValidatedConfiguration,array<string,ConnectionConfiguration>}
     */
    private static function read(array $data, array &$problems): array
    {
        $policy = [
            'schemaVersion' => 1,
            'mode'          => 'enforce',
            'deniedCidrs'   => [],
            'endpoints'     => [],
            'connections'   => [],
            'resolver'      => [],
            'redirects'     => [],
            'tls'           => [],
            'logging'       => [],
        ];
        $policy = array_replace($policy, self::options($data, array_keys($policy), '', $problems));
        if ($policy['schemaVersion'] !== 1) {
            $problems[] = 'schemaVersion must be the integer 1';
        }
        $mode     = self::choice($policy['mode'], ['enforce', 'observe', 'disabled'], 'mode', $problems);
        $denied   = self::networks($policy['deniedCidrs'], false, false, 'deniedCidrs', $problems);
        $resolver = self::section(
            $policy['resolver'],
            ['staticHosts' => [], 'cacheTtlSeconds' => 5, 'cacheMaxHosts' => 32, 'maxAddresses' => 64, 'maxCnameHops' => 8],
            'resolver',
            $problems,
        );
        $redirects = self::section($policy['redirects'], ['max' => 5], 'redirects', $problems);
        $tls       = self::section($policy['tls'], ['requireVerification' => false], 'tls', $problems);
        $logging   = self::section(
            $policy['logging'],
            ['allowedSampleRate' => 0, 'hostMode' => 'hash', 'hostHmacKeyEnv' => null, 'denyRateLimitPerMinute' => 60],
            'logging',
            $problems,
        );
        $maxAddresses = self::integer($resolver['maxAddresses'], 1, 64, 'resolver.maxAddresses', $problems);
        $validated    = [
            'schemaVersion' => 1,
            'mode'          => $mode,
            'deniedCidrs'   => $denied,
            'endpoints'     => self::profiles($policy['endpoints'], $problems),
            'resolver'      => [
                'staticHosts'     => self::staticHosts($resolver['staticHosts'], $maxAddresses, $problems),
                'cacheTtlSeconds' => self::integer($resolver['cacheTtlSeconds'], 0, 5, 'resolver.cacheTtlSeconds', $problems),
                'cacheMaxHosts'   => self::integer($resolver['cacheMaxHosts'], 1, 1024, 'resolver.cacheMaxHosts', $problems),
                'maxAddresses'    => $maxAddresses,
                'maxCnameHops'    => self::integer($resolver['maxCnameHops'], 0, 8, 'resolver.maxCnameHops', $problems),
            ],
            'redirects' => ['max' => self::integer($redirects['max'], 0, 10, 'redirects.max', $problems)],
            'tls'       => ['requireVerification' => self::boolean($tls['requireVerification'], 'tls.requireVerification', $problems)],
            'logging'   => [
                'allowedSampleRate'      => self::rate($logging['allowedSampleRate'], 'logging.allowedSampleRate', $problems),
                'hostMode'               => self::choice($logging['hostMode'], ['hash', 'plain'], 'logging.hostMode', $problems),
                'hostHmacKeyEnv'         => self::variable($logging['hostHmacKeyEnv'], 'logging.hostHmacKeyEnv', $problems),
                'denyRateLimitPerMinute' => self::integer($logging['denyRateLimitPerMinute'], 1, 10000, 'logging.denyRateLimitPerMinute', $problems),
            ],
        ];

        return [$validated, self::connections($policy['connections'], is_array($policy['endpoints']) ? $policy['endpoints'] : [], $problems)];
    }

    /**
     * The known options in their configured order.
     *
     * @param array<array-key,mixed> $value
     * @param list<string>           $allowed
     * @param list<string>           $problems
     *
     * @return array<string,mixed>
     */
    private static function options(array $value, array $allowed, string $section, array &$problems): array
    {
        $options  = [];
        $position = 0;
        foreach ($value as $key => $option) {
            ++$position;
            if (in_array($key, $allowed, true)) {
                $options[$key] = $option;
                continue;
            }
            // A key that is no plain name, or longer than one, could itself hold a value such as the key for hosts:
            // its position names it instead. The longest option has 22 characters.
            $path = preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,29}$/D', (string) $key) === 1
                ? ltrim($section . '.' . $key, '.')
                : ($section === '' ? 'policy' : $section) . '#' . $position;
            $problems[] = $path . ' is not an option (possible here: ' . implode(', ', $allowed) . ')';
        }

        return $options;
    }

    /**
     * @param non-empty-array<string,mixed> $defaults
     * @param list<string>                  $problems
     *
     * @return non-empty-array<string,mixed>
     */
    private static function section(mixed $value, array $defaults, string $path, array &$problems): array
    {
        if (!is_array($value)) {
            $problems[] = $path . ' must be an array';

            return $defaults;
        }

        return array_replace($defaults, self::options($value, array_keys($defaults), $path, $problems));
    }

    /**
     * @template T of string
     *
     * @param non-empty-list<T> $allowed
     * @param list<string>      $problems
     *
     * @return T
     */
    private static function choice(mixed $value, array $allowed, string $path, array &$problems): string
    {
        if (in_array($value, $allowed, true)) {
            return $value;
        }
        $problems[] = $path . ' must be ' . implode(', ', array_slice($allowed, 0, -1)) . ' or ' . $allowed[count($allowed) - 1];

        return $allowed[0];
    }

    /** @param list<string> $problems */
    private static function boolean(mixed $value, string $path, array &$problems): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        $problems[] = $path . ' must be true or false';

        return false;
    }

    /** @param list<string> $problems */
    private static function integer(mixed $value, int $min, int $max, string $path, array &$problems): int
    {
        if (is_int($value) && $value >= $min && $value <= $max) {
            return $value;
        }
        $problems[] = sprintf('%s must be an integer from %d to %d', $path, $min, $max);

        return $max;
    }

    /** @param list<string> $problems */
    private static function rate(mixed $value, string $path, array &$problems): int|float
    {
        if ((is_int($value) || is_float($value)) && is_finite((float) $value) && $value >= 0 && $value <= 1) {
            return $value;
        }
        $problems[] = $path . ' must be a number from 0 to 1';

        return 0;
    }

    /** @param list<string> $problems */
    private static function variable(mixed $value, string $path, array &$problems): ?string
    {
        if ($value === null || is_string($value) && preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,127}$/D', $value) === 1) {
            return $value;
        }
        $problems[] = $path . ' must be null or the name of an environment variable, not the key itself';

        return null;
    }

    /**
     * @param list<string> $problems
     *
     * @return array<string,list<string>>
     */
    private static function staticHosts(mixed $value, int $maxAddresses, array &$problems): array
    {
        if (!is_array($value)) {
            $problems[] = 'resolver.staticHosts must be an array with host names as keys';

            return [];
        }
        $hosts    = [];
        $position = 0;
        foreach ($value as $key => $addresses) {
            $path = 'resolver.staticHosts#' . ++$position;
            $host = self::hostName($key);
            if ($host === null) {
                $problems[] = $path . ' must have a complete host name as its key: no scheme, no port, no wildcard and no IP address';
                continue;
            }
            if (isset($hosts[$host])) {
                $problems[] = $path . ' must not repeat the host of an entry before it';
                continue;
            }
            $hosts[$host] = self::addresses($addresses, $maxAddresses);
            if ($hosts[$host] === []) {
                $problems[] = $path . ' must be a list of at least one and at most resolver.maxAddresses IP addresses';
            }
        }
        ksort($hosts, SORT_STRING);

        return $hosts;
    }

    private static function hostName(int|string $key): ?string
    {
        if (!is_string($key)) {
            return null;
        }
        try {
            $host = TargetNormalizer::host($key);
        } catch (PolicyException) {
            return null;
        }

        return str_contains($host, ':') || preg_match('/^[0-9.]+$/D', $host) === 1 ? null : $host;
    }

    /** @return list<string> empty if the value is no list of addresses */
    private static function addresses(mixed $value, int $maximum): array
    {
        if (!is_array($value) || !array_is_list($value) || count($value) > $maximum) {
            return [];
        }
        $addresses = [];
        foreach ($value as $address) {
            if (!is_string($address)) {
                return [];
            }
            try {
                $addresses[] = Cidr::address($address);
            } catch (PolicyException) {
                return [];
            }
        }
        $addresses = array_unique($addresses);
        sort($addresses, SORT_STRING);

        return $addresses;
    }

    /**
     * @param list<string> $problems
     *
     * @return array<string,EndpointConfiguration>
     */
    private static function profiles(mixed $value, array &$problems): array
    {
        $profiles = [];
        foreach (self::entries($value, 'endpoints', 'origin, allowedCidrs, methods, purpose and owner', $problems) as $id => $profile) {
            $profiles[$id] = self::profile($profile, 'endpoints.' . $id, $problems);
        }
        ksort($profiles, SORT_STRING);

        return $profiles;
    }

    /**
     * The profiles of one kind that have a valid ID and the form of a profile.
     *
     * @param list<string> $problems
     *
     * @return array<string,array<array-key,mixed>>
     */
    private static function entries(mixed $value, string $section, string $required, array &$problems): array
    {
        if (!is_array($value) || count($value) > 128) {
            $problems[] = $section . ' must be an array of at most 128 profiles';

            return [];
        }
        $entries  = [];
        $position = 0;
        foreach ($value as $id => $entry) {
            ++$position;
            if (!is_string($id) || preg_match(self::PROFILE_ID, $id) !== 1) {
                $problems[] = $section . '#' . $position . ' must have an ID as its key: a letter or digit, then at most 63 letters, digits, dots, hyphens or underscores, and not digits only';
                continue;
            }
            // A valid profile ID is no secret: decision events and other diagnostics name it as well.
            if (!is_array($entry)) {
                $problems[] = $section . '.' . $id . ' must be an array with at least ' . $required;
                continue;
            }
            $entries[$id] = $entry;
        }

        return $entries;
    }

    /**
     * @param array<array-key,mixed> $value
     * @param list<string>           $problems
     *
     * @return EndpointConfiguration
     */
    private static function profile(array $value, string $path, array &$problems): array
    {
        $options = self::options(
            $value,
            ['origin', 'allowedCidrs', 'methods', 'redirects', 'allowLoopback', 'purpose', 'owner', 'reviewAfter', 'expiresAt'],
            $path,
            $problems,
        );
        $required = static fn (string $option): string => self::required($options, $path, $option);
        // The configured order of the options stays: the revision depends on it.
        $profile                  = array_replace(['redirects' => 'none', 'allowLoopback' => false, 'reviewAfter' => null, 'expiresAt' => null], $options);
        $profile['redirects']     = self::choice($profile['redirects'], ['none', 'same-origin'], $path . '.redirects', $problems);
        $profile['allowLoopback'] = self::boolean($profile['allowLoopback'], $path . '.allowLoopback', $problems);
        $profile['origin']        = self::origin($profile['origin'] ?? null, $required('origin'), $problems);
        $profile['allowedCidrs']  = self::networks($profile['allowedCidrs'] ?? null, true, $profile['allowLoopback'], $required('allowedCidrs'), $problems);
        $profile['methods']       = self::methods($profile['methods'] ?? null, $required('methods'), $problems);
        $profile['purpose']       = self::text($profile['purpose'] ?? null, 200, $required('purpose'), $problems);
        $profile['owner']         = self::text($profile['owner'] ?? null, 120, $required('owner'), $problems);
        $profile['reviewAfter']   = self::date($profile['reviewAfter'], false, $path . '.reviewAfter', $problems);
        $profile['expiresAt']     = self::date($profile['expiresAt'], true, $path . '.expiresAt', $problems);

        return $profile;
    }

    /**
     * The start of a problem of an option that has no default.
     *
     * @param array<string,mixed> $options
     */
    private static function required(array $options, string $path, string $option): string
    {
        return $path . '.' . $option . (array_key_exists($option, $options) ? '' : ' is missing and');
    }

    /**
     * @param array<array-key,mixed> $endpoints the configured endpoint profiles: an ID names one profile of either kind
     * @param list<string>           $problems
     *
     * @return array<string,ConnectionConfiguration>
     */
    private static function connections(mixed $value, array $endpoints, array &$problems): array
    {
        $profiles = [];
        foreach (self::entries($value, 'connections', 'target, allowedCidrs, purpose and owner', $problems) as $id => $profile) {
            if (array_key_exists($id, $endpoints)) {
                $problems[] = 'connections.' . $id . ' must not have the ID of an endpoint profile';
            }
            $profiles[$id] = self::connection($profile, 'connections.' . $id, $problems);
        }
        ksort($profiles, SORT_STRING);

        return $profiles;
    }

    /**
     * @param array<array-key,mixed> $value
     * @param list<string>           $problems
     *
     * @return ConnectionConfiguration
     */
    private static function connection(array $value, string $path, array &$problems): array
    {
        $options = self::options(
            $value,
            ['target', 'allowedCidrs', 'allowLoopback', 'hostPublicKeys', 'caFile', 'dataPorts', 'purpose', 'owner', 'reviewAfter', 'expiresAt'],
            $path,
            $problems,
        );
        $required = static fn (string $option): string => self::required($options, $path, $option);
        $profile  = array_replace(
            ['allowLoopback' => false, 'hostPublicKeys' => [], 'caFile' => null, 'dataPorts' => null, 'reviewAfter' => null, 'expiresAt' => null],
            $options,
        );
        [$scheme, $host, $port] = self::target($profile['target'] ?? null, $required('target'), $problems);
        $loopback               = self::boolean($profile['allowLoopback'], $path . '.allowLoopback', $problems);

        // The order of the options does not count here: the revision depends on this one.
        return [
            'scheme'         => $scheme ?? 'tls',
            'host'           => $host,
            'port'           => $port,
            'target'         => $scheme . '://' . (str_contains($host, ':') ? '[' . $host . ']' : $host) . ':' . $port,
            'allowedCidrs'   => self::networks($profile['allowedCidrs'] ?? null, true, $loopback, $required('allowedCidrs'), $problems),
            'allowLoopback'  => $loopback,
            'hostPublicKeys' => self::hostPublicKeys($profile['hostPublicKeys'], $scheme, $path . '.hostPublicKeys', $problems),
            'caFile'         => self::caFile($profile['caFile'], $scheme, $path . '.caFile', $problems),
            'dataPorts'      => self::dataPorts($profile['dataPorts'], $scheme, $path . '.dataPorts', $problems),
            'purpose'        => self::text($profile['purpose'] ?? null, 200, $required('purpose'), $problems),
            'owner'          => self::text($profile['owner'] ?? null, 120, $required('owner'), $problems),
            'reviewAfter'    => self::date($profile['reviewAfter'], false, $path . '.reviewAfter', $problems),
            'expiresAt'      => self::date($profile['expiresAt'], true, $path . '.expiresAt', $problems),
        ];
    }

    /**
     * Scheme, host and port. Without a scheme, nobody can tell which of the other options are possible.
     *
     * @param list<string> $problems
     *
     * @return array{'ftp'|'ftpes'|'ftps'|'sftp'|'ssh'|'tcp'|'tls'|null,string,int}
     */
    private static function target(mixed $value, string $path, array &$problems): array
    {
        if (is_string($value) && preg_match('~^([A-Za-z]{1,8})://(\[[0-9a-fA-F:.]+\]|[A-Za-z0-9.-]+)(?::([1-9][0-9]{0,4}))?$~D', $value, $parts) === 1) {
            $scheme = strtolower($parts[1]);
            $port   = (int) ($parts[3] ?? match ($scheme) {
                'ftp', 'ftpes' => 21,
                'ftps'         => 990,
                'sftp', 'ssh'  => 22,
                default        => 0,
            });
            try {
                $host = TargetNormalizer::host($parts[2]);
            } catch (PolicyException) {
                $host = '';
            }
            if ($host !== '' && $port <= 65535 && in_array($scheme, self::CONNECTION_SCHEMES, true)) {
                if ($port === 0) {
                    $problems[] = $path . ' must name a port, because tcp and tls have no default one';
                }

                return [$scheme, $host, $port];
            }
        }
        $problems[] = $path . ' must be a scheme (' . implode(', ', self::CONNECTION_SCHEMES) . '), a host and a port, such as sftp://files.example.com:22, without path, trailing slash or user name';

        return [null, '', 0];
    }

    /**
     * @param list<string> $problems
     *
     * @return list<string> Canonical "<key type> <base64>" entries, unique and sorted
     */
    private static function hostPublicKeys(mixed $values, ?string $scheme, string $path, array &$problems): array
    {
        if (!is_array($values) || !array_is_list($values) || count($values) > 8) {
            $problems[] = $path . ' must be a list of at most 8 public keys';

            return [];
        }
        $needed = in_array($scheme, ConnectionProfile::SSH_SCHEMES, true);
        if ($scheme !== null && $needed === ($values === [])) {
            $problems[] = $path . ($needed ? ' must contain at least one public key of the server, because the target is an SSH server' : ' must be empty, because only sftp and ssh have host keys');

            return [];
        }
        $keys = [];
        foreach ($values as $index => $value) {
            $key = is_string($value) ? SshHostKey::parse($value) : null;
            if (!$key instanceof SshHostKey || $key->canonical !== $value) {
                $problems[] = $path . '#' . ($index + 1) . ' must be a public key of the server: its type and its Base64 data, such as ssh-ed25519 AAAA..., without a comment';
                continue;
            }
            $keys[] = $key->canonical;
        }
        $keys = array_unique($keys);
        sort($keys, SORT_STRING);

        return $keys;
    }

    /** @param list<string> $problems */
    private static function caFile(mixed $value, ?string $scheme, string $path, array &$problems): ?string
    {
        if ($value === null) {
            return null;
        }
        if ($scheme !== null && !in_array($scheme, ['ftpes', 'ftps', 'tls'], true)) {
            $problems[] = $path . ' must be null, because only ftpes, ftps and tls verify a certificate';

            return null;
        }
        if (!is_string($value) || strlen($value) > 4096 || preg_match('//u', $value) !== 1 || preg_match('/[\x00-\x1f\x7f]/', $value) === 1 || preg_match('~^(?:/|[A-Za-z]:[\\\\/])~', $value) !== 1) {
            $problems[] = $path . ' must be null or the absolute path of a PEM file with certificate authorities';

            return null;
        }

        return $value;
    }

    /**
     * @param list<string> $problems
     *
     * @return array{int,int}|null First and last port
     */
    private static function dataPorts(mixed $value, ?string $scheme, string $path, array &$problems): ?array
    {
        if ($value === null) {
            return null;
        }
        if ($scheme !== null && !in_array($scheme, ConnectionProfile::FILE_TRANSFER_SCHEMES, true)) {
            $problems[] = $path . ' must be null, because only ftp, ftpes and ftps have a data connection';

            return null;
        }
        if (is_array($value) && array_is_list($value) && count($value) === 2) {
            [$first, $last] = $value;
            if (is_int($first) && is_int($last) && $first >= 1 && $last <= 65535 && $first <= $last) {
                return [$first, $last];
            }
        }
        $problems[] = $path . ' must be null or a list of the first and the last port, such as [50000, 50100]';

        return null;
    }

    /** @param list<string> $problems */
    private static function origin(mixed $value, string $path, array &$problems): string
    {
        if (is_string($value) && preg_match('~^https?://(?:\[[0-9a-fA-F:.]+\]|[A-Za-z0-9.-]+)(?::[1-9][0-9]{0,4})?$~iD', $value) === 1) {
            try {
                return (new TargetNormalizer())->normalize(new \GuzzleHttp\Psr7\Request('GET', $value))->origin;
            } catch (Throwable) {
                // The host or the port is not a valid one.
            }
        }
        $problems[] = $path . ' must be an origin such as https://erp.example.com or http://erp.example.com:8080, without path, trailing slash or user name';

        return '';
    }

    /**
     * @param list<string> $problems
     *
     * @return list<string>
     */
    private static function methods(mixed $value, string $path, array &$problems): array
    {
        if (!is_array($value) || !array_is_list($value) || $value === []) {
            $problems[] = $path . ' must be a list with at least one HTTP method';

            return [];
        }
        $methods = [];
        foreach ($value as $index => $method) {
            if (!is_string($method) || strlen($method) > 64 || preg_match("/^[!#\$%&'*+.^_`|~0-9A-Za-z-]+\$/D", $method) !== 1 || strtoupper($method) === 'CONNECT') {
                $problems[] = $path . '#' . ($index + 1) . ' must be an HTTP method such as GET, other than CONNECT';
                continue;
            }
            $methods[] = $method;
        }
        $methods = array_unique($methods);
        sort($methods, SORT_STRING);

        return $methods;
    }

    /** @param list<string> $problems */
    private static function text(mixed $value, int $max, string $path, array &$problems): string
    {
        if (!is_string($value) || trim($value) === '' || preg_match('//u', $value) !== 1 || preg_match('/[\x00-\x1f\x7f]/', $value) === 1 || preg_match_all('/./us', $value) > $max) {
            $problems[] = sprintf('%s must be a text of 1 to %d characters in UTF-8 without line breaks or other control characters', $path, $max);

            return '';
        }

        return $value;
    }

    /** @param list<string> $problems */
    private static function date(mixed $value, bool $instant, string $path, array &$problems): ?string
    {
        if ($value === null || is_string($value) && self::isDate($value, $instant)) {
            return $value;
        }
        $problems[] = $path . ' must be null or ' . ($instant ? 'a date and time with a time zone, such as 2027-06-30T12:00:00Z' : 'a date such as 2027-06-30');

        return null;
    }

    private static function isDate(string $value, bool $instant): bool
    {
        $pattern = $instant ? '~^([0-9]{4})-([0-9]{2})-([0-9]{2})T([0-9]{2}):([0-9]{2}):([0-9]{2})(?:\.[0-9]{1,6})?(Z|[+-][0-9]{2}:[0-9]{2})$~D' : '~^([0-9]{4})-([0-9]{2})-([0-9]{2})$~D';
        if (preg_match($pattern, $value, $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return false;
        }
        if ($instant) {
            if (!isset($m[4], $m[5], $m[6]) || (int) $m[4] > 23 || (int) $m[5] > 59 || (int) $m[6] > 59) {
                return false;
            }
            $zone = end($m);
            if ($zone !== 'Z' && ((int) substr($zone, 1, 2) > 23 || (int) substr($zone, 4, 2) > 59)) {
                return false;
            }
        }
        try {
            new DateTimeImmutable($value, new DateTimeZone('UTC'));
        } catch (Throwable) {
            return false;
        }

        return true;
    }

    /**
     * @param bool         $endpoint whether these are the networks of a profile, which must be narrow
     * @param bool         $loopback whether the profile permits a loopback address
     * @param list<string> $problems
     *
     * @return list<string>
     */
    private static function networks(mixed $values, bool $endpoint, bool $loopback, string $path, array &$problems): array
    {
        if (!is_array($values) || !array_is_list($values) || $endpoint && $values === []) {
            $problems[] = $path . ($endpoint ? ' must be a list with at least one network' : ' must be a list of networks');

            return [];
        }
        $networks = [];
        foreach ($values as $index => $value) {
            $entry   = $path . '#' . ($index + 1);
            $network = self::network($value);
            if (!$network instanceof Cidr) {
                $problems[] = $entry . ' must be a network in short notation without host bits, such as 10.23.4.0/24 or fd00:1234::/64';
                continue;
            }
            if ($endpoint && $network->prefix < ($network->family === 4 ? 24 : 64)) {
                $problems[] = $entry . ' must be /24 or narrower for IPv4 and /64 or narrower for IPv6';
                continue;
            }
            $isLoopback = $network->family === 4 ? Cidr::parse('127.0.0.0/8')->contains((string) inet_ntop($network->network)) : $network->contains('::1');
            if ($endpoint && $isLoopback && (!$loopback || $network->prefix !== ($network->family === 4 ? 32 : 128))) {
                $problems[] = $entry . ' must not be a loopback network, except for a single address (/32 or /128) with allowLoopback set to true';
                continue;
            }
            $networks[] = $network;
        }
        usort(
            $networks,
            static fn (
                Cidr $a,
                Cidr $b,
            ): int => ($a->family <=> $b->family) !== 0 ? $a->family <=> $b->family : (($a->prefix <=> $b->prefix) !== 0 ? $a->prefix <=> $b->prefix : strcmp($a->cidr, $b->cidr)),
        );
        $minimal = [];
        foreach ($networks as $network) {
            $covered = false;
            foreach ($minimal as $kept) {
                if ($kept->containsNetwork($network)) {
                    $covered = true;
                    break;
                }
            }
            if (!$covered) {
                $minimal[] = $network;
            }
        }

        return array_map(static fn (Cidr $n): string => $n->cidr, $minimal);
    }

    private static function network(mixed $value): ?Cidr
    {
        if (!is_string($value)) {
            return null;
        }
        $literal = explode('/', $value)[0];
        if (preg_match('/[^0-9a-fA-F:.]/D', $literal) === 1) {
            return null;
        }
        $raw = NativeOperation::attempt(static fn () => inet_pton($literal));
        if ($raw !== false && Cidr::isMapped($raw)) {
            return null;
        }
        try {
            return Cidr::parse($value);
        } catch (PolicyException) {
            return null;
        }
    }

    /** @param array<string,mixed> $data */
    private static function revision(array $data): string
    {
        $rulesHash = NativeOperation::attempt(
            static fn () => hash_file(
                'sha256',
                dirname(__DIR__, 2) . '/Resources/Private/HttpGuard/data/security-corpus/address-rules.json',
            ),
        );
        if ($rulesHash === false) {
            throw new PolicyException('configuration_invalid', AddressClassifier::RULES_DAMAGED);
        }

        return hash('sha256', json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . ':' . $rulesHash);
    }
}
