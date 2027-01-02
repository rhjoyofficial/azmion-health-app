<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Sleep;

/**
 * Stands where the container `film-joiner` stands: a folder of the test, and at every wait it does what the script would do. The film is
 * the sounds and pictures glued together, so a test can see which pieces went in. JoinFilmTest tries the real container.
 */
final class FakeJoiner
{
    /** @var list<array{mark: string, v: list<int>, a: list<int>, seconds: int}> */
    public array $orders = [];

    /** The word it fails with; null: it works. */
    public ?string $fails = null;

    /** What happens elsewhere while the film is made, once. */
    public ?\Closure $meanwhile = null;

    /** Its container does not run: it never says "nothing to do" again by itself. */
    public bool $isAway = false;

    private function __construct(public readonly string $folder) {}

    public static function bind(): self
    {
        $joiner = new self(sys_get_temp_dir().'/joiner-'.bin2hex(random_bytes(6)));
        foreach (['in', 'out', 'signs'] as $name) {
            File::ensureDirectoryExists("{$joiner->folder}/{$name}");
        }
        config(['core.recordings.folder' => $joiner->folder]);
        $joiner->lives();
        Sleep::fake();
        Sleep::whenFakingSleep(fn () => $joiner->work());

        return $joiner;
    }

    /** "Nothing to do", on the clock of the test. */
    public function lives(): void
    {
        file_put_contents("{$this->folder}/signs/idle", '1');
        touch("{$this->folder}/signs/idle", now()->getTimestamp());
    }

    public function isEmpty(): bool
    {
        return File::files("{$this->folder}/in", true) === [] && File::files("{$this->folder}/out", true) === [];
    }

    public function remove(): void
    {
        Sleep::fake(false);
        File::deleteDirectory($this->folder);
    }

    private function work(): void
    {
        if (! is_file("{$this->folder}/in/go")) {
            // Like the real one (join.py): it says so only at its next look, half a second after the last film was taken away.
            $this->isAway || $this->lives();

            return;
        }
        File::delete("{$this->folder}/signs/idle");
        $order = json_decode((string) file_get_contents("{$this->folder}/in/order"), true, flags: JSON_THROW_ON_ERROR);
        $this->orders[] = $order;
        [$meanwhile, $this->meanwhile] = [$this->meanwhile, null];
        $meanwhile !== null && $meanwhile();
        if ($this->fails !== null) {
            file_put_contents("{$this->folder}/signs/failed", "{$order['mark']} {$this->fails}\n");

            return;
        }
        $film = "\0\0\0\x20ftypisom";
        foreach (['v', 'a'] as $kind) {
            foreach (array_keys($order[$kind]) as $i) {
                $film .= file_get_contents("{$this->folder}/in/{$kind}".($i + 1));
            }
        }
        file_put_contents("{$this->folder}/out/film.mp4", $film);
        file_put_contents("{$this->folder}/signs/done", "{$order['mark']} ".min([...$order['v'], ...$order['a']])." 90000\n");
    }
}
