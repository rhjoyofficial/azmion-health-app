<?php

declare(strict_types=1);

/*
 * A small program that speaks the protocol of clamd (VERSION and INSTREAM, with the z framing), started by FakeClamd. It answers as the real
 * one did when it was tried on 2 January 2027. What it finds is the harmless EICAR text.
 *
 * argv: 1 the date of the signatures as clamd writes it ('' = it has none), 2 the way it behaves: well | error | toolarge | silent | cut | garbage |
 * nolimits (says OK to what it did not read to the end, as clamd does without AlertExceedsMax) | blind (finds nothing) | wild (finds something in everything)
 */

[, $date, $way] = $argv;
$server = stream_socket_server('tcp://127.0.0.1:0', $code, $text);
if ($server === false) {
    fwrite(STDERR, $text);
    exit(1);
}
fwrite(STDOUT, substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1)."\n");

/** Exactly so many bytes, or null when the other side went away. */
$take = static function ($line, int $many): ?string {
    $got = '';
    while (strlen($got) < $many) {
        $read = fread($line, $many - strlen($got));
        if ($read === false || $read === '') {
            return null;
        }
        $got .= $read;
    }

    return $got;
};

/** Packed in itself more than twelve times: past MaxRecursion of infra/local/scanner/clamd.conf. */
$deep = static function (string $file): bool {
    for ($times = 0; str_starts_with($file, "\x1f\x8b"); $times++) {
        $file = (string) gzdecode($file);
    }

    return $times > 12;
};

while (true) {
    $line = @stream_socket_accept($server, 60);
    if ($line === false) {
        exit(0);
    }
    $asked = (string) stream_get_line($line, 100, "\0");
    if ($asked === 'zVERSION') {
        fwrite($line, $date === '' ? "ClamAV 1.5.5\0" : "ClamAV 1.5.5/27885/{$date}\0");
        fclose($line);

        continue;
    }
    if ($asked !== 'zINSTREAM') {
        fwrite($line, "UNKNOWN COMMAND\0");
        fclose($line);

        continue;
    }
    $file = '';
    $isWhole = false;
    while (($head = $take($line, 4)) !== null) {
        $many = unpack('N', $head)[1];
        if ($many === 0) {
            $isWhole = true;
            break;
        }
        $part = $take($line, $many);
        if ($part === null) {
            break;
        }
        $file .= $part;
        if ($way === 'cut') {
            break;
        }
    }
    if ($way === 'silent') {
        sleep(30);
    }
    $answer = match (true) {
        ! $isWhole, $way === 'cut' => '',
        $way === 'error' => "stream: Can't allocate memory ERROR\0",
        $way === 'toolarge' => "INSTREAM size limit exceeded. ERROR\0",
        $way === 'garbage' => "stream: OK, perhaps\0",
        $way === 'wild' => "stream: Something FOUND\0",
        $deep($file) => $way === 'nolimits' ? "stream: OK\0" : "stream: Heuristics.Limits.Exceeded.MaxRecursion FOUND\0",
        $way !== 'blind' && str_contains($file, 'EICAR-STANDARD-'.'ANTIVIRUS-TEST-FILE') => "stream: Eicar-Signature FOUND\0",
        default => "stream: OK\0",
    };
    fwrite($line, $answer);
    fclose($line);
}
