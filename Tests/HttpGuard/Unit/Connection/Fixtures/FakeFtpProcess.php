<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Tests\Unit\Connection\Fixtures;

use RuntimeException;

/** Runs FakeFtpServer.php as a child process and reads the events it records. */
final class FakeFtpProcess
{
    public readonly int $port;

    /** @var resource */
    private $process;

    /** @var array<int,resource> */
    private array $pipes = [];

    private readonly string $log;

    /** @param array<string,mixed> $options See FakeFtpServer.php */
    public function __construct(array $options = [])
    {
        $log = tempnam(sys_get_temp_dir(), 'nr-http-guard-ftp-');
        if ($log === false) {
            throw new RuntimeException('Cannot create the fixture log');
        }
        $this->log = $log;
        // Trusted PHP binary and committed fixture argv; no request-controlled executable.
        // nosemgrep: php.lang.security.exec-use.exec-use
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/FakeFtpServer.php', json_encode(['log' => $log] + $options, JSON_THROW_ON_ERROR)],
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
            $this->pipes,
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Cannot start the fixture server');
        }
        $this->process = $process;
        stream_set_timeout($this->pipes[1], 5);
        $ready = json_decode((string) fgets($this->pipes[1]), true);
        if (!is_array($ready) || ($ready['status'] ?? null) !== 'ready' || !is_int($ready['port'] ?? null)) {
            $this->stop();
            throw new RuntimeException('The fixture server did not become ready');
        }
        $this->port = $ready['port'];
    }

    /** Deterministic contents without a short period, for transfers that span several chunks. */
    public static function generated(string $seed, int $bytes): string
    {
        $contents = '';
        for ($block = 0; strlen($contents) < $bytes; ++$block) {
            $contents .= hash('sha256', $seed . ':' . $block, true);
        }

        return substr($contents, 0, $bytes);
    }

    /**
     * Events recorded so far. Waits until every accepted connection is closed on the server side.
     *
     * @return list<array<string,mixed>>
     */
    public function events(): array
    {
        $events = [];
        for ($attempt = 0; $attempt < 100; ++$attempt) {
            $events = [];
            foreach (explode("\n", (string) file_get_contents($this->log)) as $line) {
                $event = json_decode($line, true);
                if (is_array($event)) {
                    $events[] = $event;
                }
            }
            $names = array_column($events, 'event');
            if (count(array_keys($names, 'connection', true)) === count(array_keys($names, 'closed', true))) {
                break;
            }
            usleep(20000);
        }

        return $events;
    }

    /**
     * Number of connections the server accepted before this call.
     *
     * The server handles one connection after the other. The probe opened here is therefore
     * recorded after every earlier connection, so the answer does not depend on timing.
     */
    public function connectionsSoFar(): int
    {
        $probe = @stream_socket_client('tcp://127.0.0.1:' . $this->port, $errorNumber, $errorText, 2);
        if (!is_resource($probe)) {
            throw new RuntimeException('The fixture server is not reachable');
        }
        stream_set_timeout($probe, 2);
        fwrite($probe, "QUIT\r\n");
        while (fgets($probe) !== false) {
        }
        fclose($probe);

        return count(array_keys($this->names(), 'connection', true)) - 1;
    }

    /** @return list<string> Event names in order */
    public function names(): array
    {
        return array_column($this->events(), 'event');
    }

    /** @return list<string> Command lines in the order the server received them */
    public function commands(): array
    {
        $commands = [];
        foreach ($this->events() as $event) {
            if (($event['event'] ?? null) === 'command' && is_string($event['line'] ?? null)) {
                $commands[] = $event['line'];
            }
        }

        return $commands;
    }

    public function stop(): void
    {
        foreach ($this->pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        $this->pipes = [];
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }
        if (is_file($this->log)) {
            // Exactly the log file the constructor created with tempnam(); no caller supplies its path.
            // nosemgrep: php.lang.security.unlink-use.unlink-use
            unlink($this->log);
        }
    }
}
