<?php

declare(strict_types=1);

namespace App\Core\Files\Scan;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Config\Repository;

/**
 * Talks to clamd of ClamAV (docs.clamav.net/manual/Usage/ClamdProtocol.html): one connection for one question, each word ended by a zero byte.
 * A file goes as INSTREAM, in pieces with their length before them. Its limits (size, time, zip in zip) stand in infra/local/compose.yaml, and
 * clamd is told to report a file that goes past one as a finding, not to pass it over.
 *
 * Only its plain answers count: OK, and FOUND with a name. A name that says "limits exceeded" means that nobody read the file to the end.
 * Everything else is "the scanner is not there", so the file waits.
 */
final readonly class ClamdScanner implements Scanner
{
    private const int PIECE = 65536;

    private const int LONGEST_ANSWER = 4096;

    /** What clamd says with AlertExceedsMax when a file goes past a limit; without it, it says OK. */
    private const string PAST_A_LIMIT = 'Heuristics.Limits.Exceeded';

    /** Above MaxRecursion of infra/local/scanner/clamd.conf. */
    private const int TOO_DEEP = 30;

    public function __construct(private Repository $config) {}

    public function signatures(): Signatures
    {
        $line = $this->open();
        try {
            $this->send($line, "zVERSION\0");
            $said = $this->answer($line);
        } finally {
            fclose($line);
        }
        // "ClamAV 1.5.5/27885/Sat Jan  2 08:24:37 2027"; without signatures only the first part.
        if (preg_match('~\AClamAV ([0-9A-Za-z.-]{1,40})/(\d{1,9})/(\w{3} \w{3} [ \d]\d \d\d:\d\d:\d\d \d{4})\z~', $said, $part) !== 1) {
            throw new ScannerUnavailable('the scanner has no signatures, or is no clamd');
        }
        $madeAt = CarbonImmutable::createFromFormat('!D M j H:i:s Y', (string) preg_replace('~ +~', ' ', $part[3]), 'UTC');

        return new Signatures("{$part[1]}/{$part[2]}", $madeAt ?? throw new ScannerUnavailable('the signatures have no date'));
    }

    public function scan(iterable $pieces): Verdict
    {
        $line = $this->open();
        try {
            $this->send($line, "zINSTREAM\0");
            foreach ($pieces as $piece) {
                // An empty piece would be the end of the file.
                foreach ($piece === '' ? [] : str_split($piece, self::PIECE) as $part) {
                    $this->send($line, pack('N', strlen($part)).$part);
                }
            }
            $this->send($line, pack('N', 0));
            $said = $this->answer($line);
        } finally {
            fclose($line);
        }

        return match (true) {
            $said === 'stream: OK' => Verdict::clean(),
            preg_match('~\Astream: (\S{1,200}) FOUND\z~', $said, $part) === 1 => str_starts_with($part[1], self::PAST_A_LIMIT) ? Verdict::unchecked($part[1]) : Verdict::refused($part[1]),
            default => throw new ScannerUnavailable('the scanner gave no verdict: '.substr((string) preg_replace('~[^ -\~]~', '?', $said), 0, 80)),
        };
    }

    public function isSound(): bool
    {
        // The harmless text every scanner has to find. In two pieces, so that no scanner takes this file for one.
        $eicar = 'X5O!P%@AP[4\\PZX54(P^)7CC)7}$'.'EICAR-STANDARD-'.'ANTIVIRUS-TEST-FILE!$H+H*';
        $deep = 'harmless';
        for ($layer = 0; $layer < self::TOO_DEEP; $layer++) {
            $deep = (string) gzencode($deep);
        }

        return $this->scan(['harmless'])->isClean
            && $this->scan([$eicar])->state === ScanState::Refused
            && $this->scan([$deep])->state === ScanState::Unchecked;
    }

    /** @return resource */
    private function open()
    {
        $host = (string) $this->config->get('core.scanner.host');
        if ($host === '') {
            throw new ScannerUnavailable('no scanner is set up (SCANNER_HOST)');
        }
        $line = @stream_socket_client("tcp://{$host}:".(int) $this->config->get('core.scanner.port'), $code, $text, (float) $this->config->get('core.scanner.connect_seconds'));
        if ($line === false) {
            throw new ScannerUnavailable("the scanner does not answer ({$code})");
        }
        stream_set_timeout($line, (int) $this->config->get('core.scanner.answer_seconds'));

        return $line;
    }

    /** @param  resource  $line */
    private function send($line, string $bytes): void
    {
        while ($bytes !== '') {
            $sent = @fwrite($line, $bytes);
            if ($sent === false || $sent === 0) {
                throw new ScannerUnavailable('the scanner hung up');
            }
            $bytes = substr($bytes, $sent);
        }
    }

    /** @param  resource  $line */
    private function answer($line): string
    {
        $said = @stream_get_line($line, self::LONGEST_ANSWER, "\0");
        if ($said === false || $said === '' || stream_get_meta_data($line)['timed_out']) {
            throw new ScannerUnavailable('the scanner gave no answer in time');
        }

        return $said;
    }
}
