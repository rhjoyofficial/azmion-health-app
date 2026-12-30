<?php

declare(strict_types=1);

use App\Core\Documents\PrintPage;
use App\Modules\Prescriptions\Documents\PaperMark;
use App\Modules\Prescriptions\Documents\PrescriptionPage;
use App\Modules\Prescriptions\Documents\RxDrawings;
use App\Modules\Prescriptions\Enums\DoseUnit;
use App\Modules\Prescriptions\Enums\ScheduleKind;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use App\Modules\Prescriptions\Support\CheckAddress;
use App\Modules\Prescriptions\Support\DoseLine;
use App\Modules\Prescriptions\Support\DosePictures;
use App\Modules\Prescriptions\Support\DosePlan;
use App\Modules\Prescriptions\Support\PictureCell;
use App\Modules\Prescriptions\Support\PrescriptionWords;
use App\Modules\Prescriptions\Support\Words\PatientWords;
use App\Modules\Prescriptions\Support\Words\WordsLine;
use Carbon\CarbonImmutable;
use Tests\Support\MessageFixtures;
use Tests\Support\RxFixtures;

/* What stands on the paper of a prescription (plan-WP-17 decisions 27 to 31), drawn from the signed words alone. */

/** A sheet from the fixed file of format 1, or from other words. */
function rxSheet(?PatientWords $words = null, array $marks = [], ?string $check = '123456'): string
{
    $version = (new PrescriptionVersion)->forceFill(['version_no' => 2, 'check_number_enc' => $check,
        'patient_words_enc' => $words === null ? (string) file_get_contents(base_path('tests/Fixtures/prescriptions/words-format-1-patient.signed')) : (new PrescriptionWords)->patientBytes($words)]);
    $page = app(PrescriptionPage::class)->of((new Prescription)->forceFill(['qr_token' => 'ABCDEFGHJKMNPQRSTVWXYZ2345']), $version, $marks);
    expect($page)->toBeInstanceOf(PrintPage::class)->and($page->mayHave(1))->toBeTrue()->and($page->mayHave(3))->toBeTrue();

    return $page->html;
}

/** The text of the page as somebody reads it. */
function rxRead(string $html): string
{
    $body = (string) preg_replace(['~^.*<body>~s', '~<[^>]+>~'], ['', ' '], $html);

    return trim((string) preg_replace('~\s+~u', ' ', html_entity_decode($body, ENT_QUOTES | ENT_HTML5)));
}

function rxWords(array $over = []): PatientWords
{
    $words = [...get_object_vars((new PrescriptionWords)->readPatient((string) file_get_contents(base_path('tests/Fixtures/prescriptions/words-format-1-patient.signed')))), ...$over];

    return new PatientWords(...$words);
}

beforeEach(function (): void {
    RxFixtures::boot();
    config(['app.url' => 'https://dorodi.example']);
});

it('carries the words that were signed, in both languages', function (): void {
    $read = rxRead($html = rxSheet());

    expect($read)->toContain(
        'রহিমা খাতুন', '8 years', 'নারী / female', 'ওজন 24.5 কেজি / weight 24.5 kg', 'ডা. আয়েশা রহমান, Dr Ayesha Rahman', 'MBBS, FCPS (Medicine)', 'A-12345',
        'RX-2027-000456', '15/01/2027', 'First visit', 'Fever / "viral"',
        '1. SAMPLE CONTENT ONE 500 mg + SAMPLE CONTENT TWO', 'SAMPLE BRAND 500 500 mg + 65 mg', '2. SAMPLE CONTENT THREE 10 mg',
        'সকালে 1টি ট্যাবলেট, রাতে অর্ধেক ট্যাবলেট, 5 দিন', '1 tablet in the morning, half a tablet at night, for 5 days', 'বেশি করে পানি খাবেন',
        'CBC', 'Chest X-ray: PA view', 'বিশ্রাম নিন।', '22/01/2027', 'Medicines: 2. End of the list.',
    )->and($html)->toContain('counter(page) " / " counter(pages)', 'content: "RX-2027-000456, সংস্করণ 2 / version 2"');
});

it('gives the pharmacy the total of tablets, halves rounded up, and only where it can be counted', function (): void {
    $drops = rxWords()->lines[0];
    $read = rxRead(rxSheet());

    // One and a half a day for five days, and one on two days of four weeks.
    expect($read)->toContain('8টি ট্যাবলেট / 8 tablets')->and(substr_count($read, 'মোট / Total'))->toBe(2);
    $fluid = new WordsLine('SYRUP', $drops->contents, null, 'oral', false, false, new DoseLine(ScheduleKind::Marks, DoseUnit::Ml, morning: 50, noon: 0, night: 0, days: 5), 'x', 'y', null);
    expect(rxRead(rxSheet(rxWords(['lines' => [$fluid]]))))->not->toContain('মোট / Total');
});

it('says how to check it: the code, the address in letters and the number beside it', function (): void {
    $html = rxSheet();

    expect(rxRead($html))->toContain('Pharmacy: please scan before you sell.', 'https://dorodi.example', '123 456')
        // The code itself tells nobody the number that is meant for who holds the paper.
        ->and($html)->not->toContain('123456')
        ->and(rxRead(rxSheet(check: null)))->not->toContain('Check number');
});

it('carries another address when the office has set one', function (): void {
    config(['app.trusted_hosts' => ['check.dorodi.example']]);
    RxFixtures::checkAddress('https://check.dorodi.example');

    expect(rxRead(rxSheet()))->toContain('https://check.dorodi.example')
        ->and(app(CheckAddress::class)->ofPaper('https://check.dorodi.example', 'ABC', 2))->toBe('https://check.dorodi.example/bn/rx/ABC/2');
});

it('prints no empty part', function (): void {
    $read = rxRead(rxSheet(rxWords(['tests' => [], 'adviceBn' => null, 'adviceEn' => null, 'followUpOn' => null, 'weightKg' => null, 'age' => '', 'lines' => []])));

    expect($read)->not->toContain('Tests', 'Advice', 'Next visit', 'weight', 'End of the list')->toContain('No medicine was prescribed.', 'রহিমা খাতুন, নারী / female');
});

it('prints what somebody typed as text and nothing else', function (): void {
    $html = rxSheet(rxWords(['diagnosis' => '<img src=x onerror=1><script>alert(1)</script>', 'patientName' => '"><svg onload=x>', 'adviceEn' => '</main><iframe src="file:///etc/passwd">']));

    expect($html)->not->toContain('<img', '<script', '<iframe', '<svg onload')->toContain('&lt;script&gt;');
});

it('says in a frame what a later print is', function (): void {
    $day = CarbonImmutable::parse('2027-02-03 10:00', 'UTC');

    expect(rxRead(rxSheet(marks: [PaperMark::replaced($day)])))->toContain('REPLACED on 03/02/2027')
        ->and(rxRead(rxSheet(marks: [PaperMark::cancelled($day), PaperMark::printedAgain($day)])))->toContain('CANCELLED on 03/02/2027. Do not use.', 'Printed again on 03/02/2027')
        ->and(rxRead(rxSheet()))->not->toContain('REPLACED', 'CANCELLED', 'Printed again');
});

it('looks like a sample as long as the program practises', function (): void {
    MessageFixtures::setting('system.sample_mode', true);
    expect(rxRead(rxSheet()))->toContain('Sample, not a real prescription');

    MessageFixtures::setting('system.sample_mode', false);
    expect(rxRead(rxSheet()))->not->toContain('Sample, not');
});

describe('the row of pictures', function (): void {
    beforeEach(function (): void {
        $this->cells = fn (array $fields, string $locale = 'en'): array => array_map(
            static fn (PictureCell $cell): array => [$cell->drawing ?? $cell->picture, $cell->label, $cell->value],
            (new DosePictures(new DosePlan))->cells(DoseLine::fromFields(['unit' => 'tablet', ...$fields]), $locale),
        );
    });

    it('has its words and numbers for each kind', function (array $fields, array $cells): void {
        expect(($this->cells)($fields))->toBe($cells);
    })->with([
        'marks' => [
            ['kind' => 'marks', 'morning' => '1', 'noon' => '0', 'night' => '0.5', 'food' => 'before_food', 'food_minutes' => 30, 'days' => 5],
            [['sunrise', 'morning', '1'], ['sun', 'noon', '0'], ['moon', 'night', 'half'], ['plate', null, 'before food'], ['clock', null, '30 minutes']],
        ],
        'every 8 hours' => [['kind' => 'every_hours', 'every_hours' => 8, 'amount' => '1.5', 'days' => 5], [['clock', 'every', '8 hours'], ['amount', 'each time', '1 and a half']]],
        'when needed' => [
            ['kind' => 'as_needed', 'amount' => '1', 'max_per_day' => '4', 'days' => 5],
            [['word_as_needed', null, 'WHEN NEEDED'], ['amount', 'each time', '1'], ['at_most', 'at most in one day', '4']],
        ],
        'once' => [['kind' => 'once', 'amount' => '2'], [['word_once', null, 'ONCE'], ['amount', 'each time', '2']]],
        'monthly' => [
            ['kind' => 'monthly', 'month_day' => 5, 'morning' => '1', 'noon' => '0', 'night' => '0', 'days' => 90, 'times' => 3],
            [['calendar_sheet', 'day of the month', '5'], ['sunrise', 'morning', '1'], ['sun', 'noon', '0'], ['moon', 'night', '0']],
        ],
    ]);

    it('names the unit where nobody would guess it: ten drops are not ten tablets', function (): void {
        $drops = ['kind' => 'marks', 'unit' => 'drop', 'morning' => '10', 'noon' => '0', 'night' => '1', 'days' => 5];

        expect(array_column(($this->cells)($drops), 2))->toBe(['10 drops', '0', '1 drop'])
            ->and(array_column(($this->cells)($drops, 'bn'), 2))->toBe(['10 ফোঁটা', '0', '1 ফোঁটা'])
            ->and(array_column(($this->cells)(['kind' => 'every_hours', 'unit' => 'ml', 'every_hours' => 8, 'amount' => '7.5', 'days' => 5]), 2))->toBe(['8 hours', '7.5 ml'])
            ->and(array_column(($this->cells)(['kind' => 'as_needed', 'unit' => 'capsule', 'amount' => '1', 'max_per_day' => '4']), 2))->toBe(['WHEN NEEDED', '1', '4']);
    });

    it('fills the days of a week and the days of a strip', function (): void {
        $boxes = static fn (array $fields): array => (new DosePictures(new DosePlan))->cells(DoseLine::fromFields(['unit' => 'tablet', 'morning' => '1', 'noon' => '0', 'night' => '0', ...$fields]), 'en')[0]->boxes;
        $on = static fn (array $all): array => array_column(array_filter($all, static fn (array $box): bool => $box['on']), 'text');

        expect(array_column($week = $boxes(['kind' => 'weekly', 'week_days' => [1, 4], 'days' => 28, 'times' => 8]), 'text'))->toBe(['Sat', 'Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri'])
            ->and($on($week))->toBe(['Mon', 'Thu'])
            ->and($on($boxes(['kind' => 'every_days', 'step_days' => 3, 'days' => 30, 'times' => 10])))->toBe(['1', '4', '7'])
            ->and($boxes(['kind' => 'every_days', 'step_days' => 30, 'days' => 90, 'times' => 3]))->toBe([]);
    });

    it('has a drawing in our folder for every name', function (): void {
        foreach (RxDrawings::NAMES as $name) {
            expect(array_filter(RxDrawings::shapes($name)))->not->toBe([], $name);
        }
        expect(fn () => RxDrawings::shapes('../secret'))->toThrow(InvalidArgumentException::class);
    });
});

describe('the address of the check page', function (): void {
    it('knows every address that was ever printed, and no other', function (): void {
        config(['app.trusted_hosts' => ['old.dorodi.example', 'new.dorodi.example']]);
        RxFixtures::checkAddress('https://old.dorodi.example');
        RxFixtures::checkAddress('https://new.dorodi.example');
        $address = app(CheckAddress::class);

        expect($address->forNewPapers())->toBe('https://new.dorodi.example')
            ->and($address->printedAs('old.dorodi.example'))->toBe('https://old.dorodi.example')
            ->and($address->printedAs('NEW.dorodi.example'))->toBe('https://new.dorodi.example')
            ->and($address->printedAs('dorodi.example'))->toBe('https://dorodi.example')
            ->and($address->printedAs('evil.example'))->toBeNull();
    });
});
