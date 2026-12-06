<?php

/*
 * SPDX-License-Identifier: MIT
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard;

/**
 * File operations on one bound FTP or FTPS server.
 *
 * Every path is absolute on the server and is validated by RemotePath. Every operation is one
 * policy decision and one single-use transfer. A denied operation throws
 * OutboundPolicyExceptionInterface; a permitted one that fails throws OutboundConnectionException.
 */
interface FileTransferClientInterface
{
    /** Returns the file. Fails with size_limit_exceeded as soon as more than $maxBytes arrive. */
    public function download(string $path, int $maxBytes): string;

    /**
     * Writes the file to an open stream and returns the number of bytes written.
     * After a failure the stream may hold the bytes that arrived before it.
     *
     * @param resource $sink
     */
    public function downloadTo(string $path, $sink, int $maxBytes): int;

    /** Creates or replaces the file. Missing directories are not created. */
    public function upload(string $path, string $contents): void;

    /**
     * Creates or replaces the file with exactly $bytes bytes read from an open stream.
     *
     * @param resource $source
     */
    public function uploadFrom(string $path, $source, int $bytes): void;

    /**
     * Returns the entry names the server reports for a directory. The names are untrusted data.
     *
     * @return list<string>
     */
    public function listDirectory(string $path, int $maxBytes = 1048576): array;

    public function delete(string $path): void;
}
