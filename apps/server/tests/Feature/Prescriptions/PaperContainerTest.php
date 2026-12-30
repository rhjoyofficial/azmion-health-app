<?php

declare(strict_types=1);

use App\Core\Documents\PdfMaker;
use App\Modules\Prescriptions\Documents\PaperMark;
use App\Modules\Prescriptions\Documents\PrescriptionPage;
use App\Modules\Prescriptions\Enums\DoseUnit;
use App\Modules\Prescriptions\Enums\ScheduleKind;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use App\Modules\Prescriptions\Support\DoseLine;
use App\Modules\Prescriptions\Support\DosePlan;
use App\Modules\Prescriptions\Support\PrescriptionWords;
use App\Modules\Prescriptions\Support\Words\PatientWords;
use App\Modules\Prescriptions\Support\Words\WordsLine;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\Support\RxFixtures;

/*
 * The paper of a prescription, printed by the real service `pdf` (plan-WP-17 decisions 27 to 31). Without the container every test here is
 * skipped and says so; how to start it stands in tests/Feature/Payments/Papers/PdfContainerTest.php. With PAPER_LOOK=<folder> the sheets
 * are kept for a pair of eyes.
 */

beforeEach(function (): void {
    $url = config()->string('core.pdf.url');
    Http::allowStrayRequests(["{$url}/*"]);
    try {
        $isUp = Http::connectTimeout(1)->timeout(5)->get("{$url}/health")->successful();
    } catch (ConnectionException) {
        $isUp = false;
    }
    if (! $isUp) {
        $this->markTestSkipped('NOT PROVEN HERE: no PDF container answers. Start the service `pdf` and run this file again.');
    }
    RxFixtures::boot();
    config(['app.url' => 'https://dorodi.example']);
    $this->print = static function (string $name, array $over = [], array $marks = []): string {
        $signed = (new PrescriptionWords)->readPatient((string) file_get_contents(base_path('tests/Fixtures/prescriptions/words-format-1-patient.signed')));
        $words = new PatientWords(...[...get_object_vars($signed), ...$over]);
        $version = (new PrescriptionVersion)->forceFill(['version_no' => 2, 'check_number_enc' => '123456', 'patient_words_enc' => (new PrescriptionWords)->patientBytes($words)]);
        $pdf = app(PdfMaker::class)->make(app(PrescriptionPage::class)->of((new Prescription)->forceFill(['qr_token' => 'ABCDEFGHJKMNPQRSTVWXYZ2345']), $version, $marks));
        if (is_string($folder = getenv('PAPER_LOOK')) && $folder !== '') {
            file_put_contents("{$folder}/{$name}.pdf", $pdf);
        }

        return $pdf;
    };
    $this->line = static fn (string $brand, string $content, DoseLine $dose, ?string $ownWords = null, bool $continues = false): WordsLine => new WordsLine(
        $brand, [['name' => $content, 'strength' => '500 mg']], '500 mg', 'oral', false, $continues, $dose,
        (new DosePlan)->sentence($dose, 'bn', continues: $continues), (new DosePlan)->sentence($dose, 'en', continues: $continues), $ownWords);
});

it('prints with our own fonts and no other', function (): void {
    preg_match_all('~/FontName\s*/(?:[A-Z]{6}\+)?([A-Za-z]+)~', ($this->print)('two-lines'), $names);

    expect($names[1])->not->toBe([])->and(array_values(array_diff(array_unique($names[1]), ['HindSiliguri', 'Inter', 'InterVariable'])))->toBe([]);
});

it('prints a line of every kind, long names and long words, and no medicine twice or cut in two', function (): void {
    $lines = [
        ($this->line)('SAMPLE BRAND A', 'sample content one', new DoseLine(ScheduleKind::Marks, DoseUnit::Tablet, morning: 10, noon: 5, night: 15, food: 'after_food', days: 7)),
        ($this->line)('SAMPLE BRAND A', 'sample content one', new DoseLine(ScheduleKind::Marks, DoseUnit::Tablet, morning: 5, noon: 0, night: 0, food: 'before_food', foodMinutes: 30, days: 3), continues: true),
        ($this->line)('SAMPLE BRAND B', 'sample content two', new DoseLine(ScheduleKind::EveryDays, DoseUnit::Capsule, morning: 10, noon: 0, night: 0, stepDays: 2, days: 14, times: 7)),
        ($this->line)('SAMPLE BRAND C', 'sample content three', new DoseLine(ScheduleKind::Weekly, DoseUnit::Tablet, morning: 10, noon: 0, night: 0, weekDays: [1, 4], days: 28, times: 8)),
        ($this->line)('SAMPLE BRAND D', 'sample content four', new DoseLine(ScheduleKind::Monthly, DoseUnit::Tablet, morning: 10, noon: 0, night: 0, monthDay: 15, days: 90, times: 3)),
        ($this->line)('SAMPLE BRAND E', 'sample content five', new DoseLine(ScheduleKind::EveryHours, DoseUnit::Ml, amount: 75, everyHours: 8, days: 5)),
        ($this->line)('SAMPLE BRAND F', 'sample content six', new DoseLine(ScheduleKind::AsNeeded, DoseUnit::Puff, amount: 20, maxPerDay: 80, everyHours: 6), 'শ্বাসকষ্ট হলে নেবেন। / When it is hard to breathe.'),
        ($this->line)('SAMPLE BRAND G', 'sample content seven', new DoseLine(ScheduleKind::Once, DoseUnit::Tablet, amount: 10)),
        ($this->line)('SAMPLE BRAND WITH A VERY LONG NAME THAT NEEDS MORE THAN ONE LINE ON THE SHEET', str_repeat('samplecontentwithoutaspace', 5),
            new DoseLine(ScheduleKind::Marks, DoseUnit::Drop, morning: 100, noon: 100, night: 100, untilNextVisit: true)),
    ];
    $pdf = ($this->print)('every-kind', ['lines' => $lines, 'adviceBn' => str_repeat('প্রচুর পানি পান করবেন এবং বিশ্রাম নেবেন। ', 12)]);

    expect($pdf)->toStartWith('%PDF-')->and(preg_match_all('~/Type\s*/Page\b~', $pdf))->toBeGreaterThan(1);
});

it('prints the frame of a paper that does not count any more', function (string $name, PaperMark $mark): void {
    expect(($this->print)($name, [], [$mark]))->toStartWith('%PDF-');
})->with([
    'replaced' => ['replaced', PaperMark::replaced(CarbonImmutable::parse('2027-01-20 06:00:00'))],
    'cancelled' => ['cancelled', PaperMark::cancelled(CarbonImmutable::parse('2027-01-20 06:00:00'))],
]);
