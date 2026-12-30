<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Reads;

use App\Core\Http\RateLimits;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Modules\Prescriptions\Documents\LineText;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use App\Modules\Prescriptions\Support\BrokenSeal;
use App\Modules\Prescriptions\Support\CheckedPaper;
use App\Modules\Prescriptions\Support\ComparedPaper;
use App\Modules\Prescriptions\Support\CourseDays;
use App\Modules\Prescriptions\Support\PaperState;
use App\Modules\Prescriptions\Support\PrescriptionWords;
use App\Modules\Prescriptions\Support\RxProblem;
use App\Modules\Prescriptions\Support\RxText;
use App\Modules\Prescriptions\Support\Words\PatientWords;
use App\Modules\Prescriptions\Support\Words\WordsLine;
use App\Modules\Prescriptions\Support\WordsSeal;
use Illuminate\Support\Facades\Cache;

/**
 * Is the paper in the hand of a pharmacist ours, and does it still count (plan-WP-17 decisions 32 to 35)? Asked of the version, its seal and
 * its words, never of a label beside them. Who owns the prescription or wrote it is not asked: a paper stays checkable when the login of the
 * patient is gone and when the doctor has left.
 */
final readonly class CheckPaper
{
    private const string LIMITER = 'qr_check_number';

    private const int A_DAY = 86400;

    public function __construct(
        private WordsSeal $seal,
        private PrescriptionWords $words,
        private CourseDays $course,
        private LineText $text,
        private Clock $clock,
    ) {}

    public function look(string $code, int $versionNo): CheckedPaper
    {
        $version = self::find($code, $versionNo);
        if ($version === null) {
            return new CheckedPaper(PaperState::NotFound);
        }
        if (! $this->isWhole($version)) {
            return new CheckedPaper(PaperState::NotConfirmed);
        }
        $words = $this->wordsOf($version);
        $today = DhakaTime::date($this->clock->now());
        $end = $this->course->end($words);
        $endedAt = $version->endedAt();

        return new CheckedPaper(
            match ($version->status) {
                'signed' => PaperState::Genuine, 'superseded' => PaperState::Replaced, 'cancelled' => PaperState::Cancelled,
                default => PaperState::NotConfirmed,
            },
            $version->version_no, $words->doctorNameBn, $words->doctorNameEn, $words->bmdcNumber, $words->date, $today,
            $end === null ? null : $end < $today, count($words->lines), $endedAt === null ? null : DhakaTime::date($endedAt), $version->check_number_enc !== null,
        );
    }

    /**
     * The medicines of a paper that still counts, for somebody who types the number printed on it. Null: it is not that number.
     *
     * @throws RxProblem too_many_numbers
     */
    public function compare(string $code, int $versionNo, string $number, string $address, string $locale): ?ComparedPaper
    {
        $version = self::find($code, $versionNo);
        if ($version?->status !== 'signed' || $version->check_number_enc === null || ! $this->isWhole($version)) {
            return null;
        }
        // Counted before it is compared, and given back when it was right: many guesses at the same moment are all counted.
        $counts = ['per_hour' => "{$code}:{$address}", 'per_day' => $code];
        foreach ($counts as $part => $key) {
            if (RateLimits::hitPart(self::LIMITER, $part, $key) !== null) {
                throw new RxProblem('too_many_numbers', 429);
            }
        }
        if (! hash_equals($version->check_number_enc, $number)) {
            return null;
        }
        foreach ($counts as $part => $key) {
            RateLimits::giveBack(self::LIMITER, $part, $key);
        }
        $words = $this->wordsOf($version);

        return new ComparedPaper(self::initials($words->patientName), self::ageFrom($words->age), array_map(fn (WordsLine $line): array => [
            'contents' => $this->text->contents($line), 'name' => $this->text->name($line), 'route' => RxText::in($locale, "rx_paper.route.{$line->route}"),
            'how' => $locale === 'bn' ? $line->sentenceBn : $line->sentenceEn, 'toSell' => $this->text->toSell($line, $locale),
        ], $words->lines));
    }

    private static function find(string $code, int $versionNo): ?PrescriptionVersion
    {
        $prescriptionId = Prescription::query()->where('qr_token', $code)->value('id');

        return $prescriptionId === null ? null : PrescriptionVersion::query()->where('prescription_id', $prescriptionId)->where('version_no', $versionNo)
            ->whereNotNull('signed_at')->first();
    }

    /** A broken seal is trouble for people of ours, once a day for each paper and not for each look at it. */
    private function isWhole(PrescriptionVersion $version): bool
    {
        if ($this->seal->holds($version)) {
            return true;
        }
        if (rescue(static fn (): bool => Cache::add("prescriptions.broken_seal.{$version->id}", true, self::A_DAY), true)) {
            report(new BrokenSeal($version->id));
        }

        return false;
    }

    private function wordsOf(PrescriptionVersion $version): PatientWords
    {
        return $this->words->readPatient((string) $version->patient_words_enc);
    }

    private static function initials(string $name): string
    {
        $words = preg_split('/[\s.]+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return implode(' ', array_map(static fn (string $word): string => mb_strtoupper((string) grapheme_substr($word, 0, 1)).'.', $words));
    }

    /** "34 years" is 30, "8 months" is 0. */
    private static function ageFrom(string $age): ?int
    {
        return match (true) {
            preg_match('/^(\d{1,3}) years?$/', $age, $found) === 1 => intdiv((int) $found[1], 10) * 10,
            $age === '' => null,
            default => 0,
        };
    }
}
