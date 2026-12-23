"""pages.py SITES — two sites of the live-updates service, a page of each open.

What one site publishes reaches its own page and never the other's, a site's
keys open nothing of the other's, and a page of another address is refused.
"""

import base64
import hashlib
import hmac
import json
import os
import socket
import sys
import time
import urllib.error
import urllib.request

config = json.load(open(sys.argv[1]))
staging, production = config['sites']


def check(what, holds):
    print(('ok   ' if holds else 'FAIL ') + what)
    if not holds:
        sys.exit(1)


def signature(site, text):
    return hmac.new(site['secret'].encode(), text.encode(), hashlib.sha256).hexdigest()


class Page:
    def __init__(self, site, origin=None):
        self.socket = socket.create_connection(('127.0.0.1', config['port']), timeout=5)
        self.buffer = b''
        self.socket.sendall((
            f"GET /app/{site['key']}?protocol=7&client=js&version=8 HTTP/1.1\r\nHost: localhost\r\n"
            f"Origin: https://{origin or site['hostnames'][0]}\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
            f"Sec-WebSocket-Version: 13\r\nSec-WebSocket-Key: {base64.b64encode(os.urandom(16)).decode()}\r\n\r\n"
        ).encode())
        while b'\r\n\r\n' not in self.buffer:
            more = self.socket.recv(4096)
            if not more:
                raise ConnectionError('closed before it answered')
            self.buffer += more
        self.buffer = self.buffer.split(b'\r\n\r\n', 1)[1]
        self.first = self.hear()

    def take(self, size):
        while len(self.buffer) < size:
            more = self.socket.recv(4096)
            if not more:
                raise ConnectionError
            self.buffer += more
        taken, self.buffer = self.buffer[:size], self.buffer[size:]
        return taken

    def hear(self, wait=5):
        """The next message, or None when none comes in time."""
        self.socket.settimeout(wait)
        try:
            size = self.take(2)[1] & 127
            if size == 126:
                size = int.from_bytes(self.take(2), 'big')
            return json.loads(self.take(size))
        except socket.timeout:
            return None

    def subscribe(self, site, channel):
        connection = json.loads(self.first['data'])['socket_id']
        message = json.dumps({'event': 'pusher:subscribe', 'data': {
            'channel': channel,
            'auth': f"{site['key']}:{signature(site, connection + ':' + channel)}",
        }}).encode()
        mask = os.urandom(4)
        self.socket.sendall(
            bytes([0x81, 0x80 | 126]) + len(message).to_bytes(2, 'big') + mask
            + bytes(byte ^ mask[place % 4] for place, byte in enumerate(message))
        )
        return self.hear()['event']


def publish(site, channel, number, signed_by=None):
    body = json.dumps({'name': 'bell', 'channels': [channel], 'data': json.dumps({'unread': number})})
    path = f"/apps/{site['id']}/events"
    query = (f"auth_key={site['key']}&auth_timestamp={int(time.time())}&auth_version=1.0"
             f"&body_md5={hashlib.md5(body.encode()).hexdigest()}")
    signed = signature(signed_by or site, f'POST\n{path}\n{query}')
    request = urllib.request.Request(
        f"http://127.0.0.1:{config['port']}{path}?{query}&auth_signature={signed}",
        data=body.encode(), headers={'Content-Type': 'application/json'},
    )
    try:
        return urllib.request.urlopen(request, timeout=5).status
    except urllib.error.HTTPError as refusal:
        return refusal.code


channel = 'private-user.1'
here, there = Page(staging), Page(production)
check('each site\'s page connects', here.first['event'] == there.first['event'] == 'pusher:connection_established')
check('and joins its own channel', {here.subscribe(staging, channel), there.subscribe(production, channel)} == {'pusher_internal:subscription_succeeded'})

check('a site publishes', publish(staging, channel, 7) == 200)
heard = here.hear()
check('its page hears it', heard is not None and json.loads(heard['data']) == {'unread': 7})
check('the other site\'s page on a channel of the same name does not', there.hear(wait=1) is None)

check('one site\'s secret publishes nothing for the other', publish(production, channel, 8, signed_by=staging) == 401)
check('nor opens a channel there', Page(production).subscribe(dict(staging, key=production['key']), channel) == 'pusher:error')
check('a page of another address is refused', 'Origin not allowed' in str(Page(production, origin='elsewhere.test').first))
