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
 *   sizeReply    number of bytes that SIZE claims, whatever the file holds
 *   openingReply reply to RETR, NLST and LIST in place of "150 opening data connection"
 *   cutAfter     RETR sends this many bytes of the file and ends the data connection
 *   cutAbrupt    end it with a bare TCP FIN, without the TLS closure alert
 *   endReply     reply to RETR after the data in place of "226 transfer complete"
 *   generate     path => number of bytes: files with the contents of FakeFtpProcess::generated()
 *   listEol      line ending of a listing; "\r\n" unless given
 *   stall        accept a connection, say nothing for four seconds and close it
 *   authMode     "accept-no-tls": answer AUTH TLS with 234 and go on in cleartext
 *   protReply    reply to PROT in place of "200 ok"; the data connections then stay cleartext
 *   epsvReply    reply to EPSV; "PORT" stands for the port of the data listener
 *   decoyAddress second address that listens on the port of the data listener and records every
 *                connection it receives
 *   dataCertificate PEM file for the data connections, when it differs from "certificate"
 *   lateHandshake   answer the ClientHello of a data connection and finish the handshake only after
 *                300 milliseconds. A client that sends its file and closes the connection meanwhile
 *                receives the session tickets of TLS 1.3 when it is gone.
 *   acceptTimeout   seconds the server waits for a data connection; 5 unless given
 *   foreignService  the passive reply names the port of a second listener on 127.0.0.1 that is no
 *                   part of the FTP server. It records the first bytes a client sends to it.
 *   refuse       command => reply: the server answers the command with this line and does not carry
 *                it out. With RETR, STOR and NLST it also closes the data connection, without a TLS
 *                handshake and a moment before the reply, or a moment after it when the reply opens
 *                the transfer (1xx).
 *   brokenData   end each data connection after its first bytes, before a command for a transfer comes
 *   endless      command => line: the server answers the command with this line again and again, for
 *                four seconds or until the client closes the connection
 *   user, password, files (path => contents), directories (list of paths)
 *
 * Every accepted connection on a passive listener is recorded as "data-contact" before anything
 * else happens on it, also when the client never sends a transfer command.
 */

require_once __DIR__ . '/FakeFtpProcess.php';

$config = json_decode($argv[1] ?? '', true);
if (!is_array($config) || !is_string($config['log'] ?? null)) {
    exit(10);
}
$logFile = $config['log'];
$tls     = $config['tls'] ?? 'none';
$files   = is_array($config['files'] ?? null) ? $config['files'] : [];
foreach (is_array($config['generate'] ?? null) ? $config['generate'] : [] as $path => $bytes) {
    $files[$path] = Netresearch\HttpGuard\Tests\Unit\Connection\Fixtures\FakeFtpProcess::generated((string) $path, (int) $bytes);
}
$dirs = ['/' => true];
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
$dataContext = stream_context_create();
if ($tls !== 'none') {
    stream_context_set_option($dataContext, 'ssl', 'local_cert', (string) ($config['dataCertificate'] ?? $config['certificate'] ?? ''));
    stream_context_set_option($dataContext, 'ssl', 'verify_peer', false);
}
$acceptTimeout = (float) ($config['acceptTimeout'] ?? 5);
$control       = stream_socket_server('tcp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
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
$secure = static function ($socket, bool $late = false): bool {
    $method = STREAM_CRYPTO_METHOD_TLSv1_2_SERVER | STREAM_CRYPTO_METHOD_TLSv1_3_SERVER;
    stream_set_blocking($socket, !$late);
    do {
        // On a stream that does not block, 0 means that the client has to answer first.
        $done = @stream_socket_enable_crypto($socket, true, $method);
        if ($done === 0) {
            usleep(300000);
        }
        $read  = [$socket];
        $write = $except = null;
    } while ($done === 0 && stream_select($read, $write, $except, 5) > 0);
    stream_set_blocking($socket, true);

    return $done === true;
};

while (true) {
    $client = @stream_socket_accept($control, 20);
    if (!is_resource($client)) {
        exit(0);
    }
    stream_set_timeout($client, 10);
    $record(['event' => 'connection']);
    if (($config['stall'] ?? false) === true) {
        // The server never greets. A client without a working time limit waits for the close.
        sleep(4);
        fclose($client);
        $record(['event' => 'closed']);
        continue;
    }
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
    $foreign    = null;
    $late       = ($config['lateHandshake'] ?? false) === true;
    // Ends the data connection without a TLS handshake.
    $break = static function () use (&$listener, &$protected, $record, $acceptTimeout): void {
        $data = @stream_socket_accept($listener, $acceptTimeout);
        if (is_resource($data)) {
            $record(['event' => 'data-contact']);
            if ($protected) {
                // Closed with an unread ClientHello, the connection ends with a reset, as with ProFTPD.
                $read  = [$data];
                $write = $except = null;
                stream_select($read, $write, $except, 2);
            }
            fclose($data);
        }
        fclose($listener);
        $listener = null;
    };
    $accept = static function () use (&$listener, &$decoy, &$foreign, &$protected, $record, $secure, $acceptTimeout, $late) {
        $data = false;
        if (is_resource($listener)) {
            // Wait for the client on the real listener and on the other listeners at the same time.
            $read   = array_values(array_filter([$listener, $decoy, $foreign], is_resource(...)));
            $write  = null;
            $except = null;
            if (@stream_select($read, $write, $except, (int) $acceptTimeout, (int) (fmod($acceptTimeout, 1) * 1000000)) > 0 && in_array($listener, $read, true)) {
                $data = @stream_socket_accept($listener, 0);
                if (is_resource($data)) {
                    $record(['event' => 'data-contact']);
                }
            }
        }
        if (is_resource($foreign)) {
            // A client that follows the announced port arrives at the service that is not FTP.
            $stray = @stream_socket_accept($foreign, 0.2);
            if (is_resource($stray)) {
                stream_set_timeout($stray, 0, 400000);
                $received = '';
                while (strlen($received) < 4096 && ($bytes = fread($stray, 4096)) !== false && $bytes !== '') {
                    $received .= $bytes;
                }
                $record(['event' => 'foreign-connection', 'received' => base64_encode($received)]);
                fclose($stray);
            }
            fclose($foreign);
            $foreign = null;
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
        if ($protected && !$secure($data, $late)) {
            $record(['event' => 'data-tls-handshake-failed']);
            fclose($data);

            return null;
        }
        $record(['event' => 'data-connection', 'protected' => $protected]);

        return $data;
    };
    // Contacts that no transfer command asked for: without this they would leave no trace.
    $drain = static function () use (&$listener, &$decoy, &$foreign, $record): void {
        foreach ([['data-contact', $listener], ['decoy-connection', $decoy], ['foreign-connection', $foreign]] as [$event, $socket]) {
            if (!is_resource($socket)) {
                continue;
            }
            $stray = @stream_socket_accept($socket, 0.1);
            if (is_resource($stray)) {
                $record(['event' => $event] + ($event === 'foreign-connection' ? ['received' => ''] : []));
                fclose($stray);
            }
            fclose($socket);
        }
        $listener = $decoy = $foreign = null;
    };
    while (($line = fgets($client)) !== false) {
        $line = rtrim($line, "\r\n");
        $record(['event' => 'command', 'line' => $line, 'encrypted' => $encrypted]);
        [$verb, $argument] = array_pad(explode(' ', $line, 2), 2, '');
        $verb              = strtoupper($verb);
        if (is_string($config['endless'][$verb] ?? null)) {
            $lines = str_repeat($config['endless'][$verb] . "\r\n", 4096);
            $end   = hrtime(true) + 4000000000;
            while (hrtime(true) < $end && @fwrite($client, $lines) === strlen($lines)) {
            }
            break;
        }
        if ($verb === 'AUTH') {
            if ($tls !== 'explicit' || strtoupper($argument) !== 'TLS') {
                $reply('502 not available');
                continue;
            }
            $reply('234 proceed');
            if (($config['authMode'] ?? null) === 'accept-no-tls') {
                // The server claims the upgrade and stays in cleartext.
                continue;
            }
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
        $refusal = $config['refuse'][$verb] ?? null;
        if (is_string($refusal)) {
            $opens = str_starts_with($refusal, '1');
            if ($opens) {
                $reply($refusal);
                // The client has to read this reply before the data connection breaks.
                sleep(1);
            }
            if (in_array($verb, ['RETR', 'STOR', 'NLST'], true) && is_resource($listener)) {
                $break();
                usleep(200000);
            }
            $reply($opens ? '425 no data connection' : $refusal);
            continue;
        }
        switch ($verb) {
            case 'PBSZ':
                $reply('200 ok');
                break;
            case 'PROT':
                if (is_string($config['protReply'] ?? null)) {
                    $reply($config['protReply']);
                    break;
                }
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
                $drain();
                $listener = stream_socket_server('tcp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $dataContext);
                $bound    = (string) stream_socket_get_name($listener, false);
                $port     = (int) substr($bound, strrpos($bound, ':') + 1);
                $announce = (string) ($config['pasvAddress'] ?? '127.0.0.1');
                $aside    = $config['decoyAddress'] ?? ($verb === 'PASV' && $announce !== '127.0.0.1' ? $announce : null);
                if (is_string($aside)) {
                    $decoy = @stream_socket_server('tcp://' . $aside . ':' . $port);
                    $record(['event' => 'decoy-listener', 'bound' => is_resource($decoy)]);
                }
                if (($config['foreignService'] ?? false) === true) {
                    $foreign = stream_socket_server('tcp://127.0.0.1:0');
                    $bound   = (string) stream_socket_get_name($foreign, false);
                    $port    = (int) substr($bound, strrpos($bound, ':') + 1);
                }
                $reply($verb === 'EPSV'
                    ? str_replace('PORT', (string) $port, (string) ($config['epsvReply'] ?? '229 Entering Extended Passive Mode (|||PORT|)'))
                    : '227 Entering Passive Mode (' . str_replace('.', ',', $announce) . ',' . intdiv($port, 256) . ',' . $port % 256 . ')');
                if (($config['brokenData'] ?? false) === true) {
                    $break();
                }
                break;
            case 'SIZE':
                $target = $resolve($cwd, $argument);
                if (($config['size'] ?? true) !== true) {
                    $reply('502 not implemented');
                    break;
                }
                $reply(isset($files[$target]) ? '213 ' . ($config['sizeReply'] ?? strlen((string) $files[$target])) : '550 no such file');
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
                $reply((string) ($config['openingReply'] ?? '150 opening data connection'));
                $data = $accept();
                if ($data === null) {
                    $reply('425 no data connection');
                    break;
                }
                fwrite($data, substr((string) $files[$target], 0, $config['cutAfter'] ?? null));
                if (($config['cutAbrupt'] ?? false) === true) {
                    stream_socket_shutdown($data, STREAM_SHUT_WR);
                    $reply((string) ($config['endReply'] ?? '226 transfer complete'));
                    while (($rest = fread($data, 4096)) !== false && $rest !== '') {
                    }
                    fclose($data);
                    break;
                }
                fclose($data);
                $reply((string) ($config['endReply'] ?? '226 transfer complete'));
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
                $protocol = stream_get_meta_data($data)['crypto']['protocol'] ?? null;
                fclose($data);
                $files[$target] = $contents;
                $record(['event' => 'stored', 'path' => $target, 'bytes' => strlen($contents), 'sha256' => hash('sha256', $contents), 'protocol' => $protocol] + (strlen($contents) > 100000 ? [] : ['contents' => base64_encode($contents)]));
                $reply('226 transfer complete');
                break;
            case 'NLST':
            case 'LIST':
                $reply((string) ($config['openingReply'] ?? '150 opening data connection'));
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
                $eol = (string) ($config['listEol'] ?? "\r\n");
                fwrite($data, $names === [] ? '' : implode($eol, $names) . $eol);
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
    $drain();
    fclose($client);
    $record(['event' => 'closed']);
}
