<?php

declare(strict_types=1);

namespace App\Core\Health;

use RuntimeException;

/**
 * Opens and closes a TCP connection, to prove a service is listening.
 */
final class TcpProbe
{
    public static function open(string $host, int $port, float $timeoutSeconds): void
    {
        $socket = @stream_socket_client(
            "tcp://{$host}:{$port}",
            $errorCode,
            $errorText,
            $timeoutSeconds,
        );

        if ($socket === false) {
            throw new RuntimeException("Cannot reach {$host}:{$port} ({$errorCode} {$errorText})");
        }

        fclose($socket);
    }
}
