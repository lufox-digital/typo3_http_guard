<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Research\RustFfi;

use FFI;
use FFI\CData;
use JsonException;
use Netresearch\HttpGuard\AddressClassification;
use Netresearch\HttpGuard\Cidr;
use Netresearch\HttpGuard\PolicyException;
use RuntimeException;

/**
 * PHP side of the ADR-0020 research prototype: what an adapter around the
 * native library has to do to return the values the PHP kernel returns.
 *
 * Nothing in the extension loads this class. It exists to measure the whole
 * cost of a call through FFI, including the conversion back to PHP values,
 * and to compare every result with the PHP kernel.
 */
final class NativeKernel
{
    public const ABI_VERSION = 1;

    private const STATUS_OK                    = 0;
    private const STATUS_TRUNCATED             = 1;
    private const STATUS_INVALID_TARGET        = -2;
    private const STATUS_RESOLUTION_UNVERIFIED = -3;
    private const STATUS_RESOLUTION_LIMIT      = -4;
    private const STATUS_BUFFER_TOO_SMALL      = -5;
    private const BUFFER_SIZE                  = 65536;
    /** Largest result that a call may ask a second buffer for: 64 MiB. */
    private const MAX_RESULT_SIZE = 67108864;
    /** Size of `hg_classification.canonical` in `http_guard_native.h`. */
    private const CANONICAL_CAPACITY = 47;

    /**
     * One binding per library and declarations for the lifetime of the
     * process. PHP caches the lookup of a struct field in the opcode that
     * reads it and compares only the address of the C type. A binding that
     * is created after an earlier one was released can get its type at that
     * address; the field reads of this class then return other fields or
     * throw. With PHP 8.3.6 that happened to 1,096 of 6,000 adapters created
     * one after the other, each with a binding of its own.
     *
     * @var array<string,FFI>
     */
    private static array $bindings = [];

    private int $handle = 0;
    /** @var array<int,string> */
    private array $classNames = [0 => 'ordinary_global_unicast', 1 => 'unallocated_or_non_global_ipv6'];
    private readonly CData $classification;
    private readonly CData $classificationPointer;
    private readonly CData $buffer;
    private readonly CData $length;
    private readonly CData $lengthPointer;
    private readonly CData $records;
    private readonly CData $recordsPointer;
    private readonly CData $distinct;
    private readonly CData $distinctPointer;

    private function __construct(public readonly FFI $ffi)
    {
        $this->classification        = self::allocate($ffi, 'hg_classification');
        $this->classificationPointer = FFI::addr($this->classification);
        $this->buffer                = self::allocate($ffi, 'char[' . self::BUFFER_SIZE . ']');
        $this->length                = self::allocate($ffi, 'size_t');
        $this->lengthPointer         = FFI::addr($this->length);
        $this->records               = self::allocate($ffi, 'uint64_t');
        $this->recordsPointer        = FFI::addr($this->records);
        $this->distinct              = self::allocate($ffi, 'uint64_t');
        $this->distinctPointer       = FFI::addr($this->distinct);
    }

    /**
     * Returns an adapter for the library. Fails when FFI is unavailable or
     * the binary does not implement the expected ABI; there is no fallback.
     *
     * Every adapter for the same library and declarations shares one binding,
     * which stays loaded until the process ends (see `$bindings`). The
     * library allows 16 classifiers at a time; each adapter that has built
     * its tables holds one until it is destroyed.
     */
    public static function load(string $library, string $header): self
    {
        $declarations = self::declarations($header);
        $key          = $library . "\0" . hash('sha256', $declarations);

        return new self(self::$bindings[$key] ??= self::bind($declarations, $library));
    }

    /**
     * What a process pays that cannot share a binding, as a web request
     * without preloading: reads and parses the declarations, loads the
     * library, checks the ABI version, allocates the buffers of an adapter
     * and releases all of it again. For timings only; the adapter does not
     * leave this method, so nothing reads a struct field through it.
     */
    public static function loadAndRelease(string $library, string $header): void
    {
        $adapter = new self(self::bind(self::declarations($header), $library));
        unset($adapter);
    }

    private static function declarations(string $header): string
    {
        if (!extension_loaded('ffi')) {
            throw new RuntimeException('The FFI extension is not loaded.');
        }
        $declarations = file_get_contents($header);
        if ($declarations === false) {
            throw new RuntimeException('Cannot read the C declarations.');
        }

        return $declarations;
    }

    private static function bind(string $declarations, string $library): FFI
    {
        $ffi     = FFI::cdef($declarations, $library);
        $version = $ffi->hg_abi_version();
        if ($version !== self::ABI_VERSION) {
            throw new RuntimeException('The native library implements another ABI version.');
        }

        return $ffi;
    }

    public function __destruct()
    {
        if ($this->handle !== 0) {
            $this->ffi->hg_classifier_free($this->handle);
            $this->handle = 0;
        }
    }

    public function handle(): int
    {
        return $this->handle;
    }

    /**
     * Builds the native rule tables from the corpus file the PHP kernel reads.
     *
     * PHP stays the only reader of the corpus: the rules are parsed with the
     * kernel's `Cidr` and pushed through the C ABI one by one, in the order
     * and with the exclusions of `AddressClassifier::__construct()`. The
     * schema validation of the PHP constructor is not repeated here, so this
     * build does less work than `new AddressClassifier()`.
     */
    public function buildClassifier(string $rulesPath): void
    {
        $json = file_get_contents($rulesPath);
        if ($json === false) {
            throw new RuntimeException('Cannot read the address rules.');
        }
        try {
            $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('The address rules are not valid JSON.');
        }
        if (!is_array($data)) {
            throw new RuntimeException('The address rules have an unexpected shape.');
        }
        $this->buildClassifierFromRules($data);
    }

    /**
     * Builds the native rule tables from rules that PHP has already read, in
     * the shape of the corpus file. `measure-like-for-like.php` passes what
     * `AddressClassifier::loadRules()` read and validated, so that the build
     * does the work of the PHP constructor.
     *
     * @param array<mixed> $data
     */
    public function buildClassifierFromRules(array $data): void
    {
        if ($this->handle !== 0) {
            $this->ffi->hg_classifier_free($this->handle);
        }
        $this->classNames = [0 => 'ordinary_global_unicast', 1 => 'unallocated_or_non_global_ipv6'];
        $this->handle     = $this->ffi->hg_classifier_new();
        if ($this->handle === 0) {
            throw new RuntimeException('The native library refused to create a classifier.');
        }
        $classIds = [];
        foreach (['iana_special_rules', 'supplemental_rules', 'provider_hard_denies'] as $section) {
            foreach (self::rows($data, $section) as $rule) {
                $cidr     = self::text($rule, 'cidr');
                $class    = self::text($rule, 'class');
                $endpoint = self::text($rule, 'endpoint');
                if (str_starts_with($cidr, '::ffff:')) {
                    continue;
                }
                if (!isset($classIds[$class])) {
                    $classIds[$class]                    = count($this->classNames);
                    $this->classNames[$classIds[$class]] = $class;
                }
                $network = Cidr::parse($cidr, false);
                $this->expectSuccess($this->ffi->hg_classifier_add_rule(
                    $this->handle,
                    $network->network,
                    strlen($network->network),
                    $network->prefix,
                    $classIds[$class],
                    $endpoint !== 'forbidden' ? 1 : 0,
                ));
            }
        }
        foreach (self::rows($data, 'ipv6_allocated_global_prefixes') as $rule) {
            $network = Cidr::parse(self::text($rule, 'cidr'), false);
            $this->expectSuccess($this->ffi->hg_classifier_add_allocated(
                $this->handle,
                $network->network,
                strlen($network->network),
                $network->prefix,
            ));
        }
        $this->expectSuccess($this->ffi->hg_classifier_seal($this->handle));
    }

    /**
     * Drop-in replacement for `AddressClassifier::classify()`.
     */
    public function classify(string $ip): AddressClassification
    {
        $status = $this->ffi->hg_classify_text($this->handle, $ip, strlen($ip), $this->classificationPointer);
        if ($status === self::STATUS_INVALID_TARGET) {
            throw new PolicyException('invalid_target');
        }
        $this->expectSuccess($status);
        $result = $this->classification;
        if ($result->canonical_len > self::CANONICAL_CAPACITY) {
            throw new RuntimeException('The native library returned an impossible text length.');
        }

        return new AddressClassification(
            FFI::string($result->canonical, $result->canonical_len),
            $this->classNames[$result->class_id] ?? throw new RuntimeException('The native library returned an unknown class.'),
            $result->is_public === 1,
            $result->endpoint_exceptable === 1,
            $result->hard_denied === 1,
        );
    }

    /**
     * The whole record that `hg_classify_text` wrote. `AddressClassification`
     * has no address family, so `classify()` cannot show a wrong one.
     *
     * @return array{canonical: string, class: string, public: bool, endpointExceptable: bool, hardDenied: bool, family: int}
     */
    public function classifyTextRecord(string $ip): array
    {
        return $this->record($this->ffi->hg_classify_text($this->handle, $ip, strlen($ip), $this->classificationPointer));
    }

    /**
     * One packed address of 4 or 16 bytes through `hg_classify_packed`.
     *
     * @return array{canonical: string, class: string, public: bool, endpointExceptable: bool, hardDenied: bool, family: int}
     */
    public function classifyPackedRecord(string $packedAddress): array
    {
        return $this->record($this->ffi->hg_classify_packed($this->handle, $packedAddress, strlen($packedAddress), $this->classificationPointer));
    }

    /**
     * Only the call, without building a PHP value from the result.
     */
    public function classifyStatus(string $ip): int
    {
        return $this->ffi->hg_classify_text($this->handle, $ip, strlen($ip), $this->classificationPointer);
    }

    /**
     * Classifies packed addresses of one family in a single call.
     *
     * @return list<array{class: string, public: bool, endpointExceptable: bool, hardDenied: bool, family: int}>
     */
    public function classifyPacked(string $packedAddresses, int $addressLength): array
    {
        $bytes  = $this->classifyPackedRaw($packedAddresses, $addressLength);
        $result = [];
        for ($offset = 0, $end = strlen($bytes); $offset < $end; $offset += 4) {
            $flags    = ord($bytes[$offset + 2]);
            $result[] = [
                'class'              => $this->classNames[ord($bytes[$offset]) | ord($bytes[$offset + 1]) << 8] ?? throw new RuntimeException('The native library returned an unknown class.'),
                'public'             => ($flags & 1) !== 0,
                'endpointExceptable' => ($flags & 2) !== 0,
                'hardDenied'         => ($flags & 4) !== 0,
                'family'             => ord($bytes[$offset + 3]),
            ];
        }

        return $result;
    }

    /**
     * Four bytes per address, as documented in `http_guard_native.h`.
     */
    public function classifyPackedRaw(string $packedAddresses, int $addressLength): string
    {
        if ($addressLength !== 4 && $addressLength !== 16 || strlen($packedAddresses) % $addressLength !== 0) {
            throw new RuntimeException('Packed addresses must all have 4 or all have 16 bytes.');
        }
        $count = intdiv(strlen($packedAddresses), $addressLength);
        $bytes = $this->withBuffer(
            fn (CData $buffer, int $capacity): int => $this->ffi->hg_classify_packed_batch(
                $this->handle,
                $packedAddresses,
                $addressLength,
                $count,
                $buffer,
                $capacity,
                $this->lengthPointer,
            ),
        );
        if (strlen($bytes) !== 4 * $count) {
            throw new RuntimeException('The native library returned a batch result of the wrong size.');
        }

        return $bytes;
    }

    /**
     * Batch calls that state a count the caller does not own. The library
     * must answer them with a status before it reads addresses or reserves
     * memory: an unknown handle is an invalid argument, and a buffer that is
     * too small reports the required length.
     *
     * @return array<string,array{status: int, length: int}>
     */
    public function hostileBatchCalls(): array
    {
        $result = [];
        foreach (['unknown handle' => 0, 'buffer too small' => $this->handle] as $name => $handle) {
            $this->length->cdata = 0;
            $status              = $this->ffi->hg_classify_packed_batch($handle, "\xC0\x00\x02\x01", 4, 1 << 60, $this->buffer, 4, $this->lengthPointer);
            $result[$name]       = ['status' => $status, 'length' => self::integer($this->length)];
        }

        return $result;
    }

    /**
     * Drop-in replacement for `DnsPacketCodec::decode()`.
     *
     * @return array{records: list<array{host: string, type: string, ttl: int, ip?: string, ipv6?: string, target?: string}>, truncated: bool}
     */
    public function decodeDns(string $packet, int $id, string $absoluteFqdn, int $qtype): array
    {
        $bytes = $this->decodeDnsRaw($packet, $id, $absoluteFqdn, $qtype);
        if ($bytes === null) {
            return ['records' => [], 'truncated' => true];
        }
        $count   = ord($bytes[0]) << 8 | ord($bytes[1]);
        $offset  = 2;
        $records = [];
        for ($index = 0; $index < $count; ++$index) {
            $type   = ord($bytes[$offset]);
            $ttl    = ord($bytes[$offset + 1]) << 24 | ord($bytes[$offset + 2]) << 16 | ord($bytes[$offset + 3]) << 8 | ord($bytes[$offset + 4]);
            $length = ord($bytes[$offset + 5]);
            $owner  = substr($bytes, $offset + 6, $length);
            $offset += 6 + $length;
            if ($type === 5) {
                $length    = ord($bytes[$offset]);
                $records[] = ['host' => $owner, 'type' => 'CNAME', 'ttl' => $ttl, 'target' => substr($bytes, $offset + 1, $length)];
                $offset += 1 + $length;
            } elseif ($type === 1) {
                $records[] = ['host' => $owner, 'type' => 'A', 'ttl' => $ttl, 'ip' => (string) inet_ntop(substr($bytes, $offset, 4))];
                $offset += 4;
            } elseif ($type === 28) {
                $records[] = ['host' => $owner, 'type' => 'AAAA', 'ttl' => $ttl, 'ipv6' => (string) inet_ntop(substr($bytes, $offset, 16))];
                $offset += 16;
            } else {
                throw new RuntimeException('The native library returned a record of an unknown type.');
            }
        }
        if ($offset !== strlen($bytes)) {
            throw new RuntimeException('The native library returned malformed records.');
        }

        return ['records' => $records, 'truncated' => false];
    }

    /**
     * The serialized records, or null for a truncated response.
     */
    public function decodeDnsRaw(string $packet, int $id, string $absoluteFqdn, int $qtype): ?string
    {
        $truncated = false;
        $bytes     = $this->withBuffer(
            function (CData $buffer, int $capacity) use ($packet, $id, $absoluteFqdn, $qtype, &$truncated): int {
                $status = $this->ffi->hg_dns_decode(
                    $packet,
                    strlen($packet),
                    $id,
                    $absoluteFqdn,
                    strlen($absoluteFqdn),
                    $qtype,
                    $buffer,
                    $capacity,
                    $this->lengthPointer,
                );
                if ($status === self::STATUS_TRUNCATED) {
                    $truncated = true;

                    return self::STATUS_OK;
                }
                if ($status === self::STATUS_RESOLUTION_UNVERIFIED) {
                    throw new PolicyException('resolution_unverified');
                }
                if ($status === self::STATUS_RESOLUTION_LIMIT) {
                    throw new PolicyException('resolution_limit');
                }

                return $status;
            },
        );

        return $truncated ? null : $bytes;
    }

    /**
     * @return array{records: int, distinct: int, top: list<array{count: int, line: string}>}
     */
    public function aggregateLines(string $lines, int $top): array
    {
        $report = $this->withBuffer(
            fn (CData $buffer, int $capacity): int => $this->ffi->hg_aggregate_lines(
                $lines,
                strlen($lines),
                $top,
                $buffer,
                $capacity,
                $this->lengthPointer,
                $this->recordsPointer,
                $this->distinctPointer,
            ),
        );
        $entries = [];
        foreach (explode("\n", $report) as $entry) {
            if ($entry === '') {
                continue;
            }
            $separator = strpos($entry, "\t");
            if ($separator === false) {
                throw new RuntimeException('The native library returned a malformed summary.');
            }
            $entries[] = ['count' => (int) substr($entry, 0, $separator), 'line' => substr($entry, $separator + 1)];
        }

        return ['records' => self::integer($this->records), 'distinct' => self::integer($this->distinct), 'top' => $entries];
    }

    /**
     * Runs a call that writes into a caller-owned buffer and repeats it once
     * with the required size if the preallocated buffer is too small.
     *
     * @param callable(CData, int): int $call
     */
    private function withBuffer(callable $call): string
    {
        $this->length->cdata = 0;
        $status              = $call($this->buffer, self::BUFFER_SIZE);
        if ($status === self::STATUS_OK) {
            return FFI::string($this->buffer, self::integer($this->length));
        }
        if ($status !== self::STATUS_BUFFER_TOO_SMALL) {
            throw new RuntimeException('Native call failed with status ' . $status . '.');
        }
        $required = self::integer($this->length);
        if ($required <= self::BUFFER_SIZE || $required > self::MAX_RESULT_SIZE) {
            throw new RuntimeException('The native library asked for a result buffer of an impossible size.');
        }
        $buffer = self::allocate($this->ffi, 'char[' . $required . ']');
        $this->expectSuccess($call($buffer, $required));

        return FFI::string($buffer, self::integer($this->length));
    }

    /**
     * Reads the classification that the last call wrote.
     *
     * @return array{canonical: string, class: string, public: bool, endpointExceptable: bool, hardDenied: bool, family: int}
     */
    private function record(int $status): array
    {
        if ($status === self::STATUS_INVALID_TARGET) {
            throw new PolicyException('invalid_target');
        }
        $this->expectSuccess($status);
        $result = $this->classification;
        if ($result->canonical_len > self::CANONICAL_CAPACITY) {
            throw new RuntimeException('The native library returned an impossible text length.');
        }

        return [
            'canonical'          => FFI::string($result->canonical, $result->canonical_len),
            'class'              => $this->classNames[$result->class_id] ?? throw new RuntimeException('The native library returned an unknown class.'),
            'public'             => $result->is_public === 1,
            'endpointExceptable' => $result->endpoint_exceptable === 1,
            'hardDenied'         => $result->hard_denied === 1,
            'family'             => $result->family,
        ];
    }

    private function expectSuccess(int $status): void
    {
        if ($status !== self::STATUS_OK) {
            throw new RuntimeException('Native call failed with status ' . $status . '.');
        }
    }

    private static function allocate(FFI $ffi, string $type): CData
    {
        $data = $ffi->new($type);
        if (!$data instanceof CData) {
            throw new RuntimeException('Cannot allocate C data.');
        }

        return $data;
    }

    /**
     * PHP FFI hands `size_t` and `uint64_t` over as signed integers: a value
     * of 2^63 or more arrives as a negative number.
     */
    private static function integer(CData $number): int
    {
        $value = $number->cdata;
        if (!is_int($value) || $value < 0) {
            throw new RuntimeException('The native library returned a number outside the PHP integer range.');
        }

        return $value;
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @return list<array<array-key, mixed>>
     */
    private static function rows(array $data, string $section): array
    {
        $rows = $data[$section] ?? null;
        if (!is_array($rows) || !array_is_list($rows)) {
            throw new RuntimeException('The address rules have an unexpected shape.');
        }
        $result = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new RuntimeException('The address rules have an unexpected shape.');
            }
            $result[] = $row;
        }

        return $result;
    }

    /**
     * @param array<array-key, mixed> $row
     */
    private static function text(array $row, string $key): string
    {
        $value = $row[$key] ?? null;
        if (!is_string($value)) {
            throw new RuntimeException('The address rules have an unexpected shape.');
        }

        return $value;
    }
}
