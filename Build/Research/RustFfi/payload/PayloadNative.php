<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Research\RustFfi\Payload;

use FFI;
use FFI\CData;
use RuntimeException;

/**
 * PHP side of the ADR-0020 payload prototype: every method passes PHP
 * strings to the native library and returns a PHP string, or what
 * `json_decode()` builds from one.
 *
 * Nothing in the extension loads this class. A result lives in memory of the
 * library until it is freed, so every method copies it into a PHP string and
 * frees it before it returns, also when it throws. The address of a result
 * never leaves this class.
 */
final class PayloadNative
{
    public const ABI_VERSION = 1;

    public const CSV_NDJSON     = 1;
    public const CSV_LOSSY_UTF8 = 2;

    private const STATUS_OK = 0;

    /** Largest result the library builds; a longer length is not believed. */
    private const MAX_RESULT = 1 << 30;

    private const REASON_CAPACITY = 512;

    private const STATUS_NAMES = [
        -1   => 'invalid argument',
        -2   => 'malformed input',
        -3   => 'limit reached',
        -4   => 'not supported',
        -5   => 'buffer too small',
        -6   => 'unknown result',
        -7   => 'file error',
        -128 => 'internal failure',
    ];

    private readonly CData $result;
    private readonly CData $resultPointer;
    private readonly CData $length;
    private readonly CData $lengthPointer;
    private readonly CData $rows;
    private readonly CData $rowsPointer;
    private readonly CData $bytes;
    private readonly CData $bytesPointer;
    private readonly CData $data;
    private readonly CData $dataPointer;
    private readonly CData $reason;

    private function __construct(private readonly FFI $ffi)
    {
        $this->result        = self::allocate($ffi, 'uint64_t');
        $this->resultPointer = FFI::addr($this->result);
        $this->length        = self::allocate($ffi, 'size_t');
        $this->lengthPointer = FFI::addr($this->length);
        $this->rows          = self::allocate($ffi, 'uint64_t');
        $this->rowsPointer   = FFI::addr($this->rows);
        $this->bytes         = self::allocate($ffi, 'uint64_t');
        $this->bytesPointer  = FFI::addr($this->bytes);
        $this->data          = self::allocate($ffi, 'const char *');
        $this->dataPointer   = FFI::addr($this->data);
        $this->reason        = self::allocate($ffi, 'char[' . self::REASON_CAPACITY . ']');
    }

    /**
     * Loads the library. Fails when FFI is unavailable or the binary does not
     * implement the expected ABI; there is no fallback.
     */
    public static function load(string $library, string $header): self
    {
        if (!extension_loaded('ffi')) {
            throw new RuntimeException('The FFI extension is not loaded.');
        }
        $declarations = file_get_contents($header);
        if ($declarations === false) {
            throw new RuntimeException('Cannot read the C declarations.');
        }
        $ffi = FFI::cdef($declarations, $library);
        if ($ffi->hgp_abi_version() !== self::ABI_VERSION) {
            throw new RuntimeException('The native library implements another ABI version.');
        }

        return new self($ffi);
    }

    public function noop(): void
    {
        $this->ffi->hgp_noop();
    }

    /** Passes a string and reads nothing of it. */
    public function length(string $input): int
    {
        $this->check($this->ffi->hgp_length($input, strlen($input), $this->lengthPointer));

        return $this->reported($this->length->cdata, strlen($input));
    }

    /** Lets the library read every byte of the string in place. */
    public function checksum(string $input): int
    {
        $this->check($this->ffi->hgp_checksum($input, strlen($input), $this->rowsPointer));

        return $this->rows->cdata;
    }

    /** One copy inside the library and one into the PHP string. */
    public function echo(string $input): string
    {
        return $this->take($this->ffi->hgp_echo($input, strlen($input), $this->resultPointer, $this->lengthPointer));
    }

    /**
     * The same with a buffer of the caller: the library copies the result
     * into an FFI buffer and PHP copies that into a string, one copy more
     * than `echo()`.
     */
    public function echoThroughBuffer(string $input): string
    {
        $this->check($this->ffi->hgp_echo($input, strlen($input), $this->resultPointer, $this->lengthPointer));
        $handle = $this->result->cdata;
        try {
            $length = $this->reported($this->length->cdata, self::MAX_RESULT);
            if ($length === 0) {
                return '';
            }
            $buffer = $this->ffi->new('char[' . $length . ']', false);
            if ($buffer === null) {
                throw new RuntimeException('Cannot allocate the buffer.');
            }
            try {
                $this->check($this->ffi->hgp_result_copy($handle, $buffer, $length, $this->lengthPointer));
                if ($this->length->cdata !== $length) {
                    throw new RuntimeException('The library reported two lengths for one result.');
                }

                return FFI::string($buffer, $length);
            } finally {
                FFI::free($buffer);
            }
        } finally {
            $this->ffi->hgp_result_free($handle);
        }
    }

    /**
     * One JSON object per element named `$record`; see `hgp_xml_rows` in the
     * header for the keys.
     */
    public function xmlRowsJson(string $xml, string $record, string $inherit = ''): string
    {
        return $this->take($this->ffi->hgp_xml_rows(
            $xml,
            strlen($xml),
            $record,
            strlen($record),
            $inherit,
            strlen($inherit),
            $this->resultPointer,
            $this->lengthPointer,
            $this->rowsPointer,
        ));
    }

    /**
     * @return list<array<string, string>>
     */
    public function xmlRows(string $xml, string $record, string $inherit = ''): array
    {
        /** @var list<array<string, string>> */
        return json_decode($this->xmlRowsJson($xml, $record, $inherit), true, 8, JSON_THROW_ON_ERROR);
    }

    /** CSV with a header line to a JSON array, or to NDJSON with `CSV_NDJSON`. */
    public function csvJson(string $csv, string $delimiter = ',', int $flags = 0): string
    {
        return $this->take($this->ffi->hgp_csv_json(
            $csv,
            strlen($csv),
            self::delimiter($delimiter),
            $flags,
            $this->resultPointer,
            $this->lengthPointer,
            $this->rowsPointer,
        ));
    }

    /**
     * Streams a CSV file into an NDJSON file. The library opens both paths
     * itself, outside `open_basedir` and PHP stream wrappers.
     *
     * @return array{rows: int, bytes: int}
     */
    public function csvFileToNdjson(string $source, string $target, string $delimiter = ',', int $flags = 0): array
    {
        $this->check($this->ffi->hgp_csv_file_ndjson(
            $source,
            strlen($source),
            $target,
            strlen($target),
            self::delimiter($delimiter),
            $flags,
            $this->rowsPointer,
            $this->bytesPointer,
        ));

        return ['rows' => $this->reported($this->rows->cdata, PHP_INT_MAX), 'bytes' => $this->reported($this->bytes->cdata, PHP_INT_MAX)];
    }

    /**
     * Keeps the named members of every object of a JSON array. `$key` names
     * the top-level member that holds the array, or is empty when the
     * document is the array.
     *
     * @param list<string> $fields
     */
    public function jsonProject(string $json, array $fields, string $key = ''): string
    {
        $list = json_encode($fields, JSON_THROW_ON_ERROR);

        return $this->take($this->ffi->hgp_json_project(
            $json,
            strlen($json),
            $key,
            strlen($key),
            $list,
            strlen($list),
            $this->resultPointer,
            $this->lengthPointer,
            $this->rowsPointer,
        ));
    }

    /** A JSON array of flat objects to an XML document. */
    public function jsonToXml(string $json, string $root, string $record): string
    {
        return $this->take($this->ffi->hgp_json_to_xml(
            $json,
            strlen($json),
            $root,
            strlen($root),
            $record,
            strlen($record),
            $this->resultPointer,
            $this->lengthPointer,
            $this->rowsPointer,
        ));
    }

    /**
     * @return array{title: string|null, links: list<string>, textLength: int}
     */
    public function htmlExtract(string $html): array
    {
        $json = $this->take($this->ffi->hgp_html_extract($html, strlen($html), $this->resultPointer, $this->lengthPointer));

        /** @var array{title: string|null, links: list<string>, textLength: int} */
        return json_decode($json, true, 8, JSON_THROW_ON_ERROR);
    }

    /** Records counted by the last transformation. */
    public function rows(): int
    {
        return $this->rows->cdata;
    }

    public function resultsAlive(): int
    {
        $this->check($this->ffi->hgp_results_alive($this->lengthPointer));

        return $this->reported($this->length->cdata, PHP_INT_MAX);
    }

    private static function allocate(FFI $ffi, string $type): CData
    {
        $data = $ffi->new($type);
        if ($data === null) {
            throw new RuntimeException('Cannot allocate ' . $type . '.');
        }

        return $data;
    }

    private static function delimiter(string $delimiter): int
    {
        if (strlen($delimiter) !== 1) {
            throw new RuntimeException('The delimiter must be one byte.');
        }

        return ord($delimiter);
    }

    /**
     * A count or length the library wrote. PHP reads `size_t` and `uint64_t`
     * as signed integers, so a value above the limit or below zero is a
     * broken contract and never used as a length.
     */
    private function reported(int $value, int $limit): int
    {
        if ($value < 0 || $value > $limit) {
            throw new RuntimeException('The library reported an impossible length.');
        }

        return $value;
    }

    private function check(int $status): void
    {
        if ($status === self::STATUS_OK) {
            return;
        }
        $reason = '';
        if ($this->ffi->hgp_last_error($this->reason, self::REASON_CAPACITY, $this->lengthPointer) === self::STATUS_OK) {
            $reason = FFI::string($this->reason, $this->reported($this->length->cdata, self::REASON_CAPACITY));
        }
        $name = self::STATUS_NAMES[$status] ?? 'status ' . $status;

        throw new RuntimeException($reason === '' ? $name : $name . ': ' . $reason, $status);
    }

    /**
     * Copies the result of a transformation into a PHP string and frees it.
     * The length the transformation reported and the length of the stored
     * result must agree before a byte is read.
     */
    private function take(int $status): string
    {
        $this->check($status);
        $handle   = $this->result->cdata;
        $expected = $this->length->cdata;
        try {
            $this->check($this->ffi->hgp_result_data($handle, $this->dataPointer, $this->lengthPointer));
            $length = $this->reported($this->length->cdata, self::MAX_RESULT);
            if ($length !== $expected) {
                throw new RuntimeException('The library reported two lengths for one result.');
            }
            if ($length === 0) {
                return '';
            }
            if (FFI::isNull($this->data)) {
                throw new RuntimeException('The library reported a result without an address.');
            }

            return FFI::string($this->data, $length);
        } finally {
            $this->ffi->hgp_result_free($handle);
        }
    }
}
