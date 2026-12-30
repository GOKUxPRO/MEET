<?php

namespace App\Worker\Cdp;

class WebSocketClient
{
    /** @var resource|null */
    private $socket = null;
    private string $rxBuf = '';
    private bool $closed = true;

    public function __construct(string $url, float $timeoutSec = 10.0)
    {
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            throw new \InvalidArgumentException("Invalid WebSocket URL: {$url}");
        }
        $scheme = strtolower($parts['scheme']);
        $host = $parts['host'];
        $port = (int)($parts['port'] ?? ($scheme === 'wss' ? 443 : 80));
        $path = ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
        $transport = $scheme === 'wss' ? 'ssl' : 'tcp';

        $errno = 0;
        $errstr = '';
        $ctx = stream_context_create([
            'ssl' => [
                'verify_peer' => false,
                'verify_peer_name' => false,
            ],
        ]);
        $sock = @stream_socket_client(
            "{$transport}://{$host}:{$port}",
            $errno,
            $errstr,
            $timeoutSec,
            STREAM_CLIENT_CONNECT,
            $ctx
        );
        if (!is_resource($sock)) {
            throw new \RuntimeException("WebSocket connect failed ({$errno}): {$errstr}");
        }

        stream_set_blocking($sock, true);
        stream_set_timeout($sock, max(1, (int)ceil($timeoutSec)));
        $this->socket = $sock;
        $this->closed = false;

        $key = base64_encode(random_bytes(16));
        $hostHeader = ($port === 80 || $port === 443) ? $host : "{$host}:{$port}";
        $req = "GET {$path} HTTP/1.1\r\n"
            . "Host: {$hostHeader}\r\n"
            . "Upgrade: websocket\r\n"
            . "Connection: Upgrade\r\n"
            . "Sec-WebSocket-Key: {$key}\r\n"
            . "Sec-WebSocket-Version: 13\r\n\r\n";

        $this->writeAll($req);

        $deadline = microtime(true) + $timeoutSec;
        $headerBuf = '';
        while (!str_contains($headerBuf, "\r\n\r\n")) {
            if (microtime(true) > $deadline) {
                $this->close();
                throw new \RuntimeException('WebSocket handshake timeout');
            }
            $chunk = @fread($this->socket, 4096);
            if ($chunk === false || ($chunk === '' && feof($this->socket))) {
                $this->close();
                throw new \RuntimeException('WebSocket handshake EOF');
            }
            $headerBuf .= $chunk;
        }

        $sep = strpos($headerBuf, "\r\n\r\n");
        $headers = substr($headerBuf, 0, $sep);
        $this->rxBuf = substr($headerBuf, $sep + 4);

        if (!preg_match('/^HTTP\/1\.[01]\s+101\b/i', $headers)) {
            $this->close();
            throw new \RuntimeException('WebSocket handshake rejected: ' . strtok($headers, "\r\n"));
        }
        $expectedAccept = base64_encode(sha1($key . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
        if (!preg_match('/^Sec-WebSocket-Accept:\s*(.+)$/im', $headers, $m) || trim($m[1]) !== $expectedAccept) {
            $this->close();
            throw new \RuntimeException('WebSocket Sec-WebSocket-Accept mismatch');
        }
    }

    public function isClosed(): bool
    {
        return $this->closed || !is_resource($this->socket) || feof($this->socket);
    }

    private function writeAll(string $data): void
    {
        $len = strlen($data);
        $written = 0;
        while ($written < $len) {
            if (!is_resource($this->socket)) {
                $this->closed = true;
                throw new \RuntimeException('WebSocket socket closed during write');
            }
            $n = @fwrite($this->socket, substr($data, $written));
            if ($n === false || $n === 0) {
                $this->closed = true;
                throw new \RuntimeException('WebSocket write failed');
            }
            $written += $n;
        }
    }

    public function sendText(string $payload): void
    {
        $this->sendFrame(0x1, $payload);
    }

    private function sendFrame(int $opcode, string $payload): void
    {
        if ($this->isClosed()) {
            throw new \RuntimeException('WebSocket is closed');
        }
        $len = strlen($payload);
        $header = chr(0x80 | ($opcode & 0x0F));
        if ($len <= 125) {
            $header .= chr(0x80 | $len);
        } elseif ($len <= 65535) {
            $header .= chr(0x80 | 126) . pack('n', $len);
        } else {
            $header .= chr(0x80 | 127) . pack('J', $len);
        }
        $mask = random_bytes(4);
        $header .= $mask;

        $masked = $payload;
        if ($len > 0) {
            $maskLong = str_repeat($mask, intdiv($len + 3, 4));
            $masked = $payload ^ substr($maskLong, 0, $len);
        }
        $this->writeAll($header . $masked);
    }

    private function readExact(int $needed, float $deadline): ?string
    {
        while (strlen($this->rxBuf) < $needed) {
            $rem = $deadline - microtime(true);
            if ($rem <= 0) {
                return null;
            }
            if (!is_resource($this->socket) || feof($this->socket)) {
                $this->closed = true;
                throw new \RuntimeException('WebSocket EOF');
            }
            $read = [$this->socket];
            $write = null;
            $except = null;
            $sec = (int)floor($rem);
            $usec = (int)(($rem - $sec) * 1_000_000);
            $ready = @stream_select($read, $write, $except, $sec, $usec);
            if ($ready === false) {
                return null;
            }
            if ($ready === 0) {
                return null;
            }
            $chunk = @fread($this->socket, max(4096, $needed - strlen($this->rxBuf)));
            if ($chunk === false || ($chunk === '' && feof($this->socket))) {
                $this->closed = true;
                throw new \RuntimeException('WebSocket closed by peer');
            }
            $this->rxBuf .= $chunk;
        }
        $out = substr($this->rxBuf, 0, $needed);
        $this->rxBuf = substr($this->rxBuf, $needed);
        return $out;
    }

    public function receive(float $timeoutSec = 10.0): ?string
    {
        if ($this->isClosed()) {
            return null;
        }
        $deadline = microtime(true) + $timeoutSec;
        $fragBuf = '';
        $inFrag = false;

        while (true) {
            $hdr = $this->readExact(2, $deadline);
            if ($hdr === null) {
                return null;
            }
            $b0 = ord($hdr[0]);
            $b1 = ord($hdr[1]);
            $fin = ($b0 & 0x80) !== 0;
            $opcode = $b0 & 0x0F;
            $masked = ($b1 & 0x80) !== 0;
            $len = $b1 & 0x7F;

            if ($len === 126) {
                $ext = $this->readExact(2, $deadline);
                if ($ext === null) {
                    return null;
                }
                $len = unpack('n', $ext)[1];
            } elseif ($len === 127) {
                $ext = $this->readExact(8, $deadline);
                if ($ext === null) {
                    return null;
                }
                $len = unpack('J', $ext)[1];
            }

            $mask = '';
            if ($masked) {
                $mask = $this->readExact(4, $deadline);
                if ($mask === null) {
                    return null;
                }
            }

            $payload = $len > 0 ? $this->readExact($len, $deadline) : '';
            if ($payload === null) {
                return null;
            }
            if ($masked && $len > 0) {
                $maskLong = str_repeat($mask, intdiv($len + 3, 4));
                $payload = $payload ^ substr($maskLong, 0, $len);
            }

            if ($opcode === 0x8) {
                $this->close();
                return null;
            }
            if ($opcode === 0x9) {
                try {
                    $this->sendFrame(0xA, $payload);
                } catch (\Throwable) {}
                continue;
            }
            if ($opcode === 0xA) {
                continue;
            }
            if ($opcode === 0x0) {
                $fragBuf .= $payload;
                if ($fin && $inFrag) {
                    return $fragBuf;
                }
                continue;
            }
            if ($opcode === 0x1 || $opcode === 0x2) {
                if ($fin) {
                    return $payload;
                }
                $fragBuf = $payload;
                $inFrag = true;
            }
        }
    }

    public function close(): void
    {
        if (!$this->closed && is_resource($this->socket)) {
            try {
                $header = chr(0x88) . chr(0x80) . random_bytes(4);
                @fwrite($this->socket, $header);
            } catch (\Throwable) {}
            @fclose($this->socket);
        }
        $this->socket = null;
        $this->closed = true;
    }

    public function __destruct()
    {
        $this->close();
    }
}
