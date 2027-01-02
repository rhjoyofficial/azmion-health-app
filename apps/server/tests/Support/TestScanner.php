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
    public bool $isThere = true;

    public ?CarbonImmutable $madeAt = null;

    /** It is there, and dies on every file with these words in it. */
    public ?string $diesOf = null;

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
            ? new Signatures('1.5.5/27885', $this->madeAt ?? app(Clock::class)->now()->utc()->subHour()->startOfSecond())
            : throw new ScannerUnavailable('switched off by the test');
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

        return str_contains($file, UploadPictures::eicar()) ? Verdict::refused('Eicar-Signature') : Verdict::clean();
    }
}
