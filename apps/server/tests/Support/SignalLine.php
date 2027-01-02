<?php

declare(strict_types=1);

namespace Tests\Support;

use RuntimeException;

/**
 * The first door of a call server, as a browser knocks at it: one web socket with a token in its address (plan-WP-16, RemovedTest). It
 * reads only what the tests ask: was the token taken, and which token the server hands out by itself during a call.
 */
final class SignalLine
{
    /** SignalResponse.refresh_token of livekit_rtc.proto. */
    private const int REFRESH_TOKEN = 16;

    private string $buffer = '';

    /** @param  resource  $socket */
    private function __construct(private $socket) {}

    /** Null: refused. $url: http://host:port */
    public static function open(string $url, string $token): ?self
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        $port = (int) parse_url($url, PHP_URL_PORT);
        $socket = stream_socket_client("tcp://{$host}:{$port}", $code, $words, 5) ?: throw new RuntimeException("no call server at {$url}: {$words}");
        stream_set_timeout($socket, 5);
        $key = base64_encode(random_bytes(16));
        $query = http_build_query(['access_token' => $token, 'auto_subscribe' => '0', 'protocol' => 15, 'sdk' => 'js', 'version' => '2.26.3']);
        fwrite($socket, "GET /rtc?{$query} HTTP/1.1\r\nHost: {$host}:{$port}\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: {$key}\r\nSec-WebSocket-Version: 13\r\n\r\n");
        $status = (string) fgets($socket);
        while (trim((string) fgets($socket)) !== '') {
        }
        if (! str_contains($status, ' 101 ')) {
            fclose($socket);

            return preg_match('/ 40[134] /', $status) === 1 ? null : throw new RuntimeException('the call server answered: '.trim($status));
        }

        return new self($socket);
    }

    /** The next token the server hands out by itself; null: none came in time. */
    public function refreshedToken(float $seconds): ?string
    {
        for ($until = microtime(true) + $seconds; microtime(true) < $until;) {
            $message = $this->message();
            $token = $message === null ? null : self::field($message, self::REFRESH_TOKEN);
            if ($token !== null) {
                return $token;
            }
        }

        return null;
    }

    /** The server has shut this line. */
    public function isShut(float $seconds): bool
    {
        for ($until = microtime(true) + $seconds; microtime(true) < $until;) {
            $this->message();
            if (feof($this->socket)) {
                return true;
            }
        }

        return false;
    }

    public function close(): void
    {
        fclose($this->socket);
    }

    /** One whole message, or null when none came within a quarter of a second. */
    private function message(): ?string
    {
        stream_set_timeout($this->socket, 0, 250_000);
        $this->buffer .= (string) fread($this->socket, 65536);
        if (strlen($this->buffer) < 2) {
            return null;
        }
        $size = ord($this->buffer[1]) & 0x7F;
        $head = 2;
        if ($size === 126) {
            $size = unpack('n', substr($this->buffer, 2, 2))[1] ?? 0;
            $head = 4;
        } elseif ($size === 127) {
            $size = unpack('J', substr($this->buffer, 2, 8))[1] ?? 0;
            $head = 10;
        }
        if (strlen($this->buffer) < $head + $size) {
            return null;
        }
        $body = substr($this->buffer, $head, $size);
        $this->buffer = substr($this->buffer, $head + $size);

        return $body;
    }

    /** The bytes of one field of a protobuf message, when the message has it. */
    private static function field(string $message, int $wanted): ?string
    {
        for ($at = 0; $at < strlen($message);) {
            $tag = self::number($message, $at);
            if (($tag & 7) === 0) {
                self::number($message, $at);

                continue;
            }
            if (($tag & 7) !== 2) {
                return null;
            }
            $size = self::number($message, $at);
            if ($tag >> 3 === $wanted) {
                return substr($message, $at, $size);
            }
            $at += $size;
        }

        return null;
    }

    private static function number(string $message, int &$at): int
    {
        for ($value = 0, $shift = 0; $at < strlen($message); $shift += 7) {
            $byte = ord($message[$at++]);
            $value |= ($byte & 0x7F) << $shift;
            if ($byte < 0x80) {
                break;
            }
        }

        return $value;
    }
}
