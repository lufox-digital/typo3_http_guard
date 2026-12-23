<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

/*
 * Loopback-only FTP server for wire tests. It runs as a child process of one test, serves an
 * in-memory file tree and records every command it receives.
 *
 * Configuration (JSON in argv[1]):
 *   log          file that receives one JSON object per event
 *   tls          "none", "explicit" (AUTH TLS) or "implicit"
 *   certificate  PEM file with certificate and private key, required for both TLS variants
 *   epsv         answer EPSV; otherwise the client has to fall back to PASV
 *   pasvAddress  IPv4 address announced in the PASV reply; the data listener itself always binds
 *                127.0.0.1. With another address the server also listens there on the same port as
 *                a decoy and records every connection the decoy receives.
 *   size         answer SIZE; otherwise the client learns the length only while it receives
 *   user, password, files (path => contents), directories (list of paths)
 */

$config = json_decode($argv[1] ?? '', true);
if (!is_array($config) || !is_string($config['log'] ?? null)) {
    exit(10);
}
$logFile = $config['log'];
$tls     = $config['tls'] ?? 'none';
$files   = is_array($config['files'] ?? null) ? $config['files'] : [];
$dirs    = ['/' => true];
foreach (array_merge(array_keys($files), is_array($config['directories'] ?? null) ? array_map(static fn (string $d): string => $d . '/x', $config['directories']) : []) as $path) {
    $parent = dirname((string) $path);
    while ($parent !== '/' && $parent !== '.') {
        $dirs[$parent] = true;
        $parent        = dirname($parent);
    }
}
$record = static function (array $event) use ($logFile): void {
    // A client that speaks TLS to a cleartext listener sends bytes that are not UTF-8.
    file_put_contents($logFile, json_encode($event, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) . "\n", FILE_APPEND | LOCK_EX);
};
$context = stream_context_create();
if ($tls !== 'none') {
    stream_context_set_option($context, 'ssl', 'local_cert', (string) ($config['certificate'] ?? ''));
    stream_context_set_option($context, 'ssl', 'verify_peer', false);
}
$control = stream_socket_server('tcp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
if (!is_resource($control)) {
    exit(11);
}
$name = (string) stream_socket_get_name($control, false);
echo json_encode(['status' => 'ready', 'port' => (int) substr($name, strrpos($name, ':') + 1)], JSON_THROW_ON_ERROR) . "\n";
flush();

$resolve = static function (string $cwd, string $argument): string {
    $path  = str_starts_with($argument, '/') ? $argument : rtrim($cwd, '/') . '/' . $argument;
    $parts = [];
    foreach (explode('/', $path) as $part) {
        if ($part === '' || $part === '.') {
            continue;
        }
        if ($part === '..') {
            array_pop($parts);
            continue;
        }
        $parts[] = $part;
    }

    return '/' . implode('/', $parts);
};
$secure = static function ($socket): bool {
    stream_set_blocking($socket, true);

    return @stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLSv1_2_SERVER | STREAM_CRYPTO_METHOD_TLSv1_3_SERVER) === true;
};

while (true) {
    $client = @stream_socket_accept($control, 20);
    if (!is_resource($client)) {
        exit(0);
    }
    stream_set_timeout($client, 10);
    $record(['event' => 'connection']);
    if ($tls === 'implicit' && !$secure($client)) {
        $record(['event' => 'tls-handshake-failed']);
        fclose($client);
        $record(['event' => 'closed']);
        continue;
    }
    $reply = static function (string $line) use ($client): void {
        fwrite($client, $line . "\r\n");
    };
    $reply('220 loopback fixture');
    $cwd        = '/';
    $user       = null;
    $authorized = false;
    $encrypted  = $tls === 'implicit';
    $protected  = false;
    $listener   = null;
    $decoy      = null;
    $accept     = static function () use (&$listener, &$decoy, &$protected, $record, $secure) {
        $data = false;
        if (is_resource($listener)) {
            // Wait for the client on the real listener and on the decoy at the same time.
            $read   = is_resource($decoy) ? [$listener, $decoy] : [$listener];
            $write  = null;
            $except = null;
            if (@stream_select($read, $write, $except, 5) > 0 && in_array($listener, $read, true)) {
                $data = @stream_socket_accept($listener, 0);
            }
        }
        if (is_resource($decoy)) {
            // A client that follows the announced address arrives here instead.
            $stray = @stream_socket_accept($decoy, 0.2);
            if (is_resource($stray)) {
                $record(['event' => 'decoy-connection']);
                fclose($stray);
            }
            fclose($decoy);
            $decoy = null;
        }
        if (is_resource($listener)) {
            fclose($listener);
            $listener = null;
        }
        if (!is_resource($data)) {
            return null;
        }
        stream_set_timeout($data, 10);
        if ($protected && !$secure($data)) {
            $record(['event' => 'data-tls-handshake-failed']);
            fclose($data);

            return null;
        }
        $record(['event' => 'data-connection', 'protected' => $protected]);

        return $data;
    };
    while (($line = fgets($client)) !== false) {
        $line = rtrim($line, "\r\n");
        $record(['event' => 'command', 'line' => $line, 'encrypted' => $encrypted]);
        [$verb, $argument] = array_pad(explode(' ', $line, 2), 2, '');
        $verb              = strtoupper($verb);
        if ($verb === 'AUTH') {
            if ($tls !== 'explicit' || strtoupper($argument) !== 'TLS') {
                $reply('502 not available');
                continue;
            }
            $reply('234 proceed');
            if (!$secure($client)) {
                $record(['event' => 'tls-handshake-failed']);
                break;
            }
            $encrypted = true;
            continue;
        }
        if ($verb === 'USER') {
            $user = $argument;
            $reply('331 password required');
            continue;
        }
        if ($verb === 'PASS') {
            $authorized = $user === ($config['user'] ?? 'transfer') && $argument === ($config['password'] ?? 'fixture pass 9');
            $reply($authorized ? '230 logged in' : '530 login incorrect');
            continue;
        }
        if ($verb === 'QUIT') {
            $reply('221 bye');
            break;
        }
        if (!$authorized) {
            $reply('530 not logged in');
            continue;
        }
        switch ($verb) {
            case 'PBSZ':
                $reply('200 ok');
                break;
            case 'PROT':
                $protected = strtoupper($argument) === 'P';
                $reply('200 ok');
                break;
            case 'SYST':
                $reply('215 UNIX Type: L8');
                break;
            case 'PWD':
                $reply('257 "' . $cwd . '" is the current directory');
                break;
            case 'TYPE':
                $reply('200 ok');
                break;
            case 'CWD':
                $target = $resolve($cwd, $argument);
                if (isset($dirs[$target])) {
                    $cwd = $target;
                    $reply('250 ok');
                } else {
                    $reply('550 no such directory');
                }
                break;
            case 'EPSV':
            case 'PASV':
                if ($verb === 'EPSV' && ($config['epsv'] ?? true) !== true) {
                    $reply('500 not understood');
                    break;
                }
                $listener = stream_socket_server('tcp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
                $bound    = (string) stream_socket_get_name($listener, false);
                $port     = (int) substr($bound, strrpos($bound, ':') + 1);
                $announce = (string) ($config['pasvAddress'] ?? '127.0.0.1');
                if ($verb === 'EPSV') {
                    $reply('229 Entering Extended Passive Mode (|||' . $port . '|)');
                    break;
                }
                if ($announce !== '127.0.0.1') {
                    $decoy = @stream_socket_server('tcp://' . $announce . ':' . $port);
                    $record(['event' => 'decoy-listener', 'bound' => is_resource($decoy)]);
                }
                $reply('227 Entering Passive Mode (' . str_replace('.', ',', $announce) . ',' . intdiv($port, 256) . ',' . $port % 256 . ')');
                break;
            case 'SIZE':
                $target = $resolve($cwd, $argument);
                if (($config['size'] ?? true) !== true) {
                    $reply('502 not implemented');
                    break;
                }
                $reply(isset($files[$target]) ? '213 ' . strlen((string) $files[$target]) : '550 no such file');
                break;
            case 'REST':
                $reply('350 ok');
                break;
            case 'RETR':
                $target = $resolve($cwd, $argument);
                if (!isset($files[$target])) {
                    $accept();
                    $reply('550 no such file');
                    break;
                }
                $reply('150 opening data connection');
                $data = $accept();
                if ($data === null) {
                    $reply('425 no data connection');
                    break;
                }
                fwrite($data, (string) $files[$target]);
                fclose($data);
                $reply('226 transfer complete');
                break;
            case 'STOR':
                $target = $resolve($cwd, $argument);
                $reply('150 opening data connection');
                $data = $accept();
                if ($data === null) {
                    $reply('425 no data connection');
                    break;
                }
                $contents = (string) stream_get_contents($data);
                fclose($data);
                $files[$target] = $contents;
                $record(['event' => 'stored', 'path' => $target, 'contents' => base64_encode($contents)]);
                $reply('226 transfer complete');
                break;
            case 'NLST':
            case 'LIST':
                $reply('150 opening data connection');
                $data = $accept();
                if ($data === null) {
                    $reply('425 no data connection');
                    break;
                }
                $names = [];
                foreach (array_merge(array_keys($files), array_keys($dirs)) as $entry) {
                    if ($entry !== '/' && dirname((string) $entry) === $cwd) {
                        $names[] = basename((string) $entry);
                    }
                }
                sort($names, SORT_STRING);
                fwrite($data, $names === [] ? '' : implode("\r\n", $names) . "\r\n");
                fclose($data);
                $reply('226 transfer complete');
                break;
            case 'DELE':
                $target = $resolve($cwd, $argument);
                if (isset($files[$target])) {
                    unset($files[$target]);
                    $record(['event' => 'deleted', 'path' => $target]);
                    $reply('250 deleted');
                } else {
                    $reply('550 no such file');
                }
                break;
            default:
                $reply('502 not implemented');
        }
    }
    foreach ([$listener, $decoy] as $socket) {
        if (is_resource($socket)) {
            fclose($socket);
        }
    }
    fclose($client);
    $record(['event' => 'closed']);
}
