<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Documents;

use App\Core\Documents\PrintPage;
use App\Core\Documents\QrDrawing;
use App\Core\Settings\SettingsService;
use App\Core\Time\DateFormat;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use App\Modules\Prescriptions\Support\CheckAddress;
use App\Modules\Prescriptions\Support\DosePictures;
use App\Modules\Prescriptions\Support\PrescriptionWords;
use App\Modules\Prescriptions\Support\RxText;
use App\Modules\Prescriptions\Support\Words\PatientWords;
use App\Modules\Prescriptions\Support\Words\WordsLine;
use Carbon\CarbonImmutable;
use RuntimeException;

/**
 * The sheet of a prescription (plan-WP-17 decisions 27 to 31), drawn from the signed words of the patient's part and from nothing else, so
 * neither the three facts nor a warning can stand on it. Beside the words: our name and address, the QR and its number. Both languages.
 */
final readonly class PrescriptionPage
{
    /** Twenty lines, the most a draft takes, with room for long advice. More is a fault and not a paper. */
    private const int MOST_SHEETS = 12;

    public function __construct(
        private PrescriptionWords $words,
        private LineText $text,
        private DosePictures $pictures,
        private CheckAddress $address,
        private SettingsService $settings,
    ) {}

    /** @param  list<PaperMark>  $marks  what a print of a later day says in a frame */
    public function of(Prescription $prescription, PrescriptionVersion $version, array $marks = []): PrintPage
    {
        $words = $this->words->readPatient($version->patient_words_enc ?? throw new RuntimeException('a prescription that is not signed has no paper'));
        $base = $this->address->forNewPapers();
        $issuer = $this->settings->fresh('documents.issuer');
        $check = $version->check_number_enc;

        return new PrintPage(view('documents.prescription', [
            'words' => $words,
            'date' => self::date($words->date),
            'followUpOn' => $words->followUpOn === null ? null : self::date($words->followUpOn),
            'patient' => $this->patient($words),
            'lines' => array_map($this->line(...), $words->lines),
            'marks' => array_map(static fn (PaperMark $mark): array => self::both("mark.{$mark->kind}", ['date' => DateFormat::date($mark->at)]), $marks),
            'issuer' => array_filter(array_map(static fn (string $key): string => is_array($issuer) && is_string($issuer[$key] ?? null) ? $issuer[$key] : '',
                ['name' => 'name', 'address' => 'address', 'phone' => 'phone']), static fn (string $text): bool => $text !== ''),
            // Asked past every cache, like a paper about money: a practice paper must never look like a real one.
            'isSample' => $this->settings->fresh('system.sample_mode') === true,
            'qr' => QrDrawing::of($this->address->ofPaper($base, $prescription->qr_token, $version->version_no)),
            'address' => $base,
            'checkNumber' => $check === null ? null : substr($check, 0, 3).' '.substr($check, 3),
            'drawings' => array_combine(RxDrawings::NAMES, array_map(RxDrawings::shapes(...), RxDrawings::NAMES)),
            'say' => self::both(...),
            'both' => static fn (string $key, array $values = []): string => implode(' / ', array_unique(self::both($key, $values))),
        ])->render(), 1, self::MOST_SHEETS);
    }

    /** @return array<string, mixed> */
    private function line(WordsLine $line): array
    {
        $toSell = $this->text->toSell($line, 'bn');
        $bangla = $this->pictures->cells($line->dose, 'bn');
        $english = $this->pictures->cells($line->dose, 'en');

        return [
            'contents' => $this->text->contents($line),
            'name' => $this->text->name($line),
            'route' => self::both("route.{$line->route}"),
            'pictures' => array_map(null, $bangla, $english),
            'sentenceBn' => $line->sentenceBn,
            'sentenceEn' => $line->sentenceEn,
            'ownWords' => $line->ownWords,
            'toSell' => $toSell === null ? null : ['bn' => $toSell, 'en' => (string) $this->text->toSell($line, 'en')],
        ];
    }

    /** @return list<array{bn: string, en: string}> age, sex and the weight of a child; what nobody knew is not printed */
    private function patient(PatientWords $words): array
    {
        return array_values(array_filter([
            $words->age === '' ? null : ['bn' => $words->age, 'en' => ''],
            in_array($words->sex, ['male', 'female', 'other'], true) ? self::both("sex.{$words->sex}") : null,
            $words->weightKg === null ? null : self::both('weight', ['kg' => $words->weightKg]),
        ]));
    }

    /**
     * @param  array<string, string>  $values
     * @return array{bn: string, en: string}
     */
    private static function both(string $key, array $values = []): array
    {
        return ['bn' => RxText::in('bn', "rx_paper.{$key}", $values), 'en' => RxText::in('en', "rx_paper.{$key}", $values)];
    }

    private static function date(string $day): string
    {
        return CarbonImmutable::parse($day, 'UTC')->format(DateFormat::DATE);
    }
}
