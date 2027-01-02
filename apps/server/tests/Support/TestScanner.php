<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Files\Scan\Scanner;
use App\Core\Files\Scan\ScannerUnavailable;
use App\Core\Files\Scan\Signatures;
use App\Core\Files\Scan\Verdict;
use App\Core\Time\Clock;
use Carbon\CarbonImmutable;

/**
 * The scanner of every test that is not about scanning: it is there, its signatures are an hour old, and it finds nothing but the EICAR text.
 * The test of the real client uses FakeClamd.
 */
final class TestScanner implements Scanner
{
    /** A file with these words in it goes past the limits. */
    public const string TOO_DEEP = 'a zip in a zip in a zip';

    public bool $isThere = true;

    public ?CarbonImmutable $madeAt = null;

    public string $version = '1.5.5/27885';

    /** It is there, and dies on every file with these words in it. */
    public ?string $diesOf = null;

    /** It stops EICAR and says so when a file goes past its limits. */
    public bool $isSound = true;

    /** How often it had to prove that. */
    public int $proofs = 0;

    /** How many files it was given. */
    public int $seen = 0;

    public static function get(): self
    {
        $scanner = app(Scanner::class);

        return $scanner instanceof self ? $scanner : throw new \LogicException('this test has another scanner');
    }

    public function signatures(): Signatures
    {
        return $this->isThere
            ? new Signatures($this->version, $this->madeAt ?? app(Clock::class)->now()->utc()->subHour()->startOfSecond())
            : throw new ScannerUnavailable('switched off by the test');
    }

    public function isSound(): bool
    {
        $this->proofs++;

        return $this->isThere ? $this->isSound : throw new ScannerUnavailable('switched off by the test');
    }

    public function scan(iterable $pieces): Verdict
    {
        if (! $this->isThere) {
            throw new ScannerUnavailable('switched off by the test');
        }
        $this->seen++;
        $file = '';
        foreach ($pieces as $piece) {
            $file .= $piece;
        }

        if ($this->diesOf !== null && str_contains($file, $this->diesOf)) {
            throw new ScannerUnavailable('it died over this file');
        }

        if (str_contains($file, self::TOO_DEEP)) {
            return Verdict::unchecked('Heuristics.Limits.Exceeded.MaxRecursion');
        }

        return str_contains($file, UploadPictures::eicar()) ? Verdict::refused('Eicar-Signature') : Verdict::clean();
    }
}
