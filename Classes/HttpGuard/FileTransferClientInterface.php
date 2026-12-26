<?php

/*
 * SPDX-License-Identifier: MIT
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard;

use SensitiveParameter;

/**
 * File operations on one bound FTP or FTPS server.
 *
 * Every path is absolute on the server and is validated by RemotePath. Every operation is one
 * policy decision and one single-use transfer. A denied operation throws
 * OutboundPolicyExceptionInterface; a permitted one that fails throws OutboundConnectionException.
 *
 * Paths and contents are marked sensitive: the trace of an error holds a placeholder for them.
 * PHP reads the attribute from the called method, so an implementation repeats it.
 *
 * @api
 */
interface FileTransferClientInterface
{
    /** Returns the file. Fails with size_limit_exceeded as soon as more than $maxBytes arrive. */
    public function download(#[SensitiveParameter] string $path, int $maxBytes): string;

    /**
     * Writes the file to an open stream and returns the number of bytes written.
     * After a failure the stream may hold the bytes that arrived before it.
     *
     * @param resource $sink
     */
    public function downloadTo(#[SensitiveParameter] string $path, $sink, int $maxBytes): int;

    /** Creates or replaces the file. Missing directories are not created. */
    public function upload(#[SensitiveParameter] string $path, #[SensitiveParameter] string $contents): void;

    /**
     * Creates or replaces the file with exactly $bytes bytes read from an open stream.
     *
     * @param resource $source
     */
    public function uploadFrom(#[SensitiveParameter] string $path, $source, int $bytes): void;

    /**
     * Returns the entry names the server reports for a directory. The names are untrusted data.
     *
     * @return list<string>
     */
    public function listDirectory(#[SensitiveParameter] string $path, int $maxBytes = 1048576): array;

    public function delete(#[SensitiveParameter] string $path): void;
}
