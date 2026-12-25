#!/usr/bin/env python3
"""Synthetic HTTP/TLS target. Admin counters use a separate, uncounted port."""
import argparse
import base64
import collections
import gzip
import http.server
import json
import socket
import ssl
import threading
import time

lock = threading.Lock()
state = dict(tcp=0, closed=0, requests=0, active=0, max_active=0, aborted=0,
             paths=collections.Counter(), sni=[], clients=[])

class ConnectionLifecycle:
    """Keep all live TCP identities and a bounded completed-connection history."""
    def __init__(self, history_limit=256):
        if history_limit < 1:
            raise ValueError('Completed history must be nonempty')
        self.history_limit = history_limit
        self.sequence = 0
        self.socket_ids = {}
        self.active = {}
        self.completed = collections.OrderedDict()

    def accept(self, connection):
        key = id(connection)
        if key in self.socket_ids:
            raise ValueError('TCP connection already registered')
        self.sequence += 1
        self.socket_ids[key] = self.sequence
        self.active[str(self.sequence)] = dict(path=None, requests=0)
        return self.sequence

    def request(self, connection, path):
        record = self.active[str(self.socket_ids[id(connection)])]
        record['path'] = path
        record['requests'] += 1

    def rebind(self, original, wrapped):
        if id(wrapped) in self.socket_ids:
            raise ValueError('Wrapped TCP connection already registered')
        self.socket_ids[id(wrapped)] = self.socket_ids.pop(id(original))

    def close(self, connection):
        identity = str(self.socket_ids.pop(id(connection)))
        self.completed[identity] = self.active.pop(identity)
        while len(self.completed) > self.history_limit:
            self.completed.popitem(last=False)

    def snapshot(self):
        return dict(connections=dict(self.active), closed_connections=dict(self.completed))

lifecycle = ConnectionLifecycle()

class Target(http.server.ThreadingHTTPServer):
    daemon_threads = True
    def get_request(self):
        connection, address = super().get_request()
        with lock:
            state['tcp'] += 1
            state['active'] += 1
            state['max_active'] = max(state['max_active'], state['active'])
            lifecycle.accept(connection)
        if hasattr(self, 'tls_context'):
            original = connection
            try:
                connection = self.tls_context.wrap_socket(connection, server_side=True)
                with lock:
                    lifecycle.rebind(original, connection)
            except (ssl.SSLError, OSError):
                connection.close()
                with lock:
                    lifecycle.close(original)
                    state['closed'] += 1
                    state['active'] -= 1
                raise
        return connection, address
    def close_request(self, request):
        try:
            super().close_request(request)
        finally:
            with lock:
                lifecycle.close(request)
                state['closed'] += 1
                state['active'] -= 1

class Target6(Target):
    address_family = socket.AF_INET6
    def server_bind(self):
        self.socket.setsockopt(socket.IPPROTO_IPV6, socket.IPV6_V6ONLY, 1)
        super().server_bind()

class Handler(http.server.BaseHTTPRequestHandler):
    protocol_version = 'HTTP/1.1'
    def log_message(self, *unused):
        pass
    def do_GET(self):
        self.respond()
    do_HEAD = do_POST = do_PUT = do_PATCH = do_DELETE = do_GET
    def respond(self):
        body = self.rfile.read(int(self.headers.get('Content-Length', '0')))
        with lock:
            lifecycle.request(self.connection, self.path)
            state['requests'] += 1
            state['paths'][self.path] += 1
            peer = self.connection.getpeercert() if isinstance(self.connection, ssl.SSLSocket) else None
            if peer:
                state['clients'].append(peer.get('subject', []))
        if self.path.startswith('/redirect-status/'):
            # /redirect-status/<status>/<same|cross|downgrade>: a Location header on any status code.
            status, target = self.path.split('?')[0].split('/')[2:4]
            self.redirect({'same': '/echo', 'cross': 'http://other.test:8090/echo',
                           'downgrade': 'http://guard.test:8090/echo'}[target], int(status))
            return
        if self.path.startswith('/redirect-same'):
            self.redirect('/echo')
            return
        if self.path.startswith('/redirect-cross'):
            self.redirect('http://other.test:8090/echo')
            return
        if self.path.startswith('/redirect-private'):
            self.redirect('http://10.23.4.12:8090/echo' if self.path.startswith('/redirect-private-ip') else 'http://erp.test:8090/echo')
            return
        if self.path.startswith('/redirect-downgrade'):
            self.redirect('http://guard.test:8090/echo')
            return
        if self.path.startswith('/redirect-body'):
            self.redirect('/echo', body=b'moved ' * 1000)
            return
        if self.path.startswith('/redirect-post-get'):
            self.redirect('/echo')
            return
        if self.path.startswith('/loop'):
            self.redirect('/loop')
            return
        if self.path.startswith('/reset'):
            self.connection.shutdown(socket.SHUT_RDWR)
            self.close_connection = True
            return
        if self.path.startswith('/slow'):
            chunks = [b'first-', b'middle-', b'last']
            self.send_response(200)
            self.send_header('Content-Length', str(sum(map(len, chunks))))
            self.end_headers()
            try:
                for chunk in chunks:
                    self.wfile.write(chunk)
                    self.wfile.flush()
                    time.sleep(0.3)
            except (BrokenPipeError, ConnectionResetError):
                with lock:
                    state['aborted'] += 1
            return
        if self.path.startswith('/large'):
            self.send_response(200)
            self.send_header('Content-Length', str(4 * 1024 * 1024))
            self.end_headers()
            for unused in range(64):
                self.wfile.write(b'x' * 65536)
            self.wfile.flush()
            return
        if self.path.startswith('/compressed'):
            # 20 MiB that need about 20 KiB on the wire.
            packed = gzip.compress(bytes(20 * 1024 * 1024), mtime=0)
            self.send_response(200)
            self.send_header('Content-Encoding', 'gzip')
            self.send_header('Content-Length', str(len(packed)))
            self.end_headers()
            self.wfile.write(packed)
            return
        if self.path.startswith('/nested'):
            packed = gzip.compress(gzip.compress(b'body', mtime=0), mtime=0)
            self.send_response(200)
            self.send_header('Content-Encoding', 'gzip, gzip')
            self.send_header('Content-Length', str(len(packed)))
            self.end_headers()
            self.write(packed)
            return
        if self.path.startswith('/hidden-codings'):
            # Guzzle before 7.17.4 and 8.6.4 forgets every line before the second one that looks like a status line.
            packed = gzip.compress(gzip.compress(b'body', mtime=0), mtime=0)
            self.write(b'HTTP/1.1 200 OK\r\nContent-Encoding: gzip, gzip\r\nHTTP/1.1 200 a:b\r\nContent-Length: %d\r\n\r\n' % len(packed) + packed)
            return
        if self.path.startswith('/forwarded-coding'):
            # The header with which Guzzle names the coding of an answer that it has unpacked, as a proxy may pass it on.
            packed = gzip.compress(b'body', mtime=0)
            self.write(b'HTTP/1.1 200 OK\r\nX-Encoded-Content-Encoding: gzip\r\nContent-Encoding: gzip\r\nContent-Length: %d\r\n\r\n' % len(packed) + packed)
            return
        if self.path.startswith('/trailers/'):
            # /trailers/<number>: lines of 1 KB after the body, which no size that libcurl reports includes.
            self.send_response(200)
            self.send_header('Transfer-Encoding', 'chunked')
            self.end_headers()
            self.write(b'4\r\nbody\r\n0\r\n' + (b'X-Filler: ' + b'x' * 1000 + b'\r\n') * int(self.path.split('/')[2]) + b'\r\n')
            return
        if self.path.startswith('/names/'):
            # /names/<number>: header lines that have nothing but a name of their own.
            names = b''.join(b'X%d:\r\n' % number for number in range(int(self.path.split('/')[2])))
            self.write(b'HTTP/1.1 200 OK\r\nContent-Length: 4\r\n' + names + b'\r\nbody')
            return
        if self.path.startswith('/cut'):
            # The connection ends within a header line: libcurl reports no error, and Guzzle repeats such a request itself.
            self.write(b'HTTP/1.1 200 OK\r\nContent-Le')
            self.connection.shutdown(socket.SHUT_RDWR)
            self.close_connection = True
            return
        if self.path.startswith('/long-headers'):
            # About 270 KiB. Every libcurl accepts that: releases before 8.3.0 have no limit, the others one of 300 KiB.
            self.send_response(200)
            for number in range(270):
                self.send_header('X-Filler-%d' % number, 'x' * 1000)
            self.send_header('Content-Length', '4')
            self.end_headers()
            self.write(b'body')
            return
        if self.path.startswith('/timeout'):
            time.sleep(2)
        if self.path.startswith('/digest') and not self.headers.get('Authorization', '').startswith('Digest username="synthetic-user"'):
            refusal = b'login required'
            self.send_response(401)
            self.send_header('WWW-Authenticate', 'Digest realm="synthetic", qop="auth", nonce="0123456789abcdef", algorithm=MD5')
            self.send_header('Content-Length', str(len(refusal)))
            self.end_headers()
            self.wfile.write(refusal)
            return
        payload = json.dumps(dict(label=args.label, method=self.command, path=self.path,
                                  host=self.headers.get('Host'), headers=dict(self.headers),
                                  body=base64.b64encode(body).decode())).encode()
        self.send_response(200)
        self.send_header('Content-Type', 'application/json')
        self.send_header('Content-Length', str(len(payload)))
        self.end_headers()
        if self.command != 'HEAD':
            self.write(payload)
    def write(self, data):
        """Counts a client that has gone away instead of failing."""
        try:
            self.wfile.write(data)
        except (BrokenPipeError, ConnectionResetError):
            with lock:
                state['aborted'] += 1
    def redirect(self, location, status=302, body=b''):
        self.send_response(status)
        self.send_header('Location', location)
        self.send_header('Content-Length', str(len(body)))
        self.end_headers()
        self.wfile.write(body)

class Admin(http.server.BaseHTTPRequestHandler):
    def log_message(self, *unused):
        pass
    def do_GET(self):
        with lock:
            payload = json.dumps(dict(state, **lifecycle.snapshot())).encode()
        self.send_response(200)
        self.send_header('Content-Length', str(len(payload)))
        self.end_headers()
        self.wfile.write(payload)

def tls_server(port, require_client):
    server = Target((args.bind, port + args.port_offset), Handler)
    context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    context.load_cert_chain(args.cert_dir + '/server.crt', args.cert_dir + '/server.key')
    def sni(connection, name, unused):
        with lock:
            state['sni'].append(name)
    context.set_servername_callback(sni)
    if require_client:
        context.load_verify_locations(args.cert_dir + '/ca.crt')
        context.verify_mode = ssl.CERT_REQUIRED
    server.tls_context = context
    return server

def main():
    global args
    parser = argparse.ArgumentParser()
    parser.add_argument('--label', required=True)
    parser.add_argument('--cert-dir', required=True)
    parser.add_argument('--bind', default='0.0.0.0')
    parser.add_argument('--bind6', default='::')
    parser.add_argument('--port-offset', type=int, default=0)
    args = parser.parse_args()
    servers = [Target((args.bind, 8090 + args.port_offset), Handler), tls_server(8443, False), tls_server(8444, True),
               http.server.ThreadingHTTPServer((args.bind, 8091 + args.port_offset), Admin)]
    servers.append(Target6((args.bind6, 8090 + args.port_offset), Handler))
    for server in servers:
        threading.Thread(target=server.serve_forever, daemon=True).start()
    threading.Event().wait()

if __name__ == '__main__':
    main()
