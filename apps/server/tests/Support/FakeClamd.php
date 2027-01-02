<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Files\Scan\ClamdScanner;
use App\Core\Files\Scan\Scanner;
use Carbon\CarbonImmutable;
use RuntimeException;

/** A program beside the test that speaks as clamd does (fake-clamd.php). It ends with the test, or when stop() is called. */
final class FakeClamd
{
    /** @var resource|null */
    private $program;

    /** @param  resource  $program */
    private function __construct($program, public readonly int $port)
    {
        $this->program = $program;
    }

    /** Started, and the app asks it from now on. */
    public static function start(?CarbonImmutable $signaturesAt, string $way = 'well'): self
    {
        $program = proc_open([PHP_BINARY, __DIR__.'/fake-clamd.php', $signaturesAt?->utc()->format('D M j H:i:s Y') ?? '', $way], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        $port = $program === false ? '' : trim((string) fgets($pipes[1]));
        if ($program === false || ! ctype_digit($port)) {
            throw new RuntimeException('the false clamd did not start');
        }
        $self = new self($program, (int) $port);
        self::ask('127.0.0.1', $self->port);

        return $self;
    }

    /** The app asks the real client at this address. */
    public static function ask(string $host, int $port, float $answerSeconds = 3): void
    {
        config(['core.scanner' => ['host' => $host, 'port' => $port, 'connect_seconds' => 1, 'answer_seconds' => $answerSeconds]]);
        app()->forgetInstance(Scanner::class);
        app()->bind(Scanner::class, ClamdScanner::class);
    }

    public function stop(): void
    {
        if ($this->program !== null) {
            proc_terminate($this->program, 9);
            proc_close($this->program);
            $this->program = null;
        }
    }

    public function __destruct()
    {
        $this->stop();
    }
}
