<?php

declare(strict_types=1);

use App\Modules\Prescriptions\Support\DoseLine;
use App\Modules\Prescriptions\Support\PrescriptionWords;
use App\Modules\Prescriptions\Support\Words\PatientWords;
use App\Modules\Prescriptions\Support\Words\RecordWords;
use App\Modules\Prescriptions\Support\Words\UnknownWordsFormat;
use App\Modules\Prescriptions\Support\Words\WordsLine;

/*
 * The signed bytes (plan-WP-17 decision 20). The two files in tests/Fixtures/prescriptions were made by another program. Red here means
 * that papers which are signed already can no longer be read or proved: a new field is format 2, these files never change.
 */

const PATIENT_HASH = 'cc0c45c65cbf616eefc2b78ad62306db9a4d8581f32af7353713559133071b84';
const RECORD_HASH = 'd2d52e11b894a9cd492da27122da88e8410ea4b34b5914fea1f5d708441b1fa1';
const WORDS_HASH = '73a67232369310d24cdb6f8d01978aaef3c3c5e33440f43a405a035ab54a3d30';

function signedBytes(string $part): string
{
    return (string) file_get_contents(base_path("tests/Fixtures/prescriptions/words-format-1-{$part}.signed"));
}

/** @param  callable(string): string  $spell  one of the two spellings of Bangla letters */
function patientWords(callable $spell): PatientWords
{
    return new PatientWords(
        number: 'RX-2027-000456', version: 2, date: '2027-01-15', label: 'first_visit',
        patientName: $spell('রহিমা খাতুন'), age: '8 years', sex: 'female', weightKg: '24.5',
        doctorNameBn: $spell('ডা. আয়েশা রহমান'), doctorNameEn: 'Dr Ayesha Rahman', doctorDegrees: 'MBBS, FCPS (Medicine)', bmdcNumber: 'A-12345',
        diagnosis: 'Fever / "viral"',
        lines: [
            new WordsLine(
                'SAMPLE BRAND 500', [['strength' => '500 mg', 'name' => 'sample content one'], ['name' => 'sample content two', 'strength' => null]],
                '500 mg + 65 mg', 'oral', typedByDoctor: false, continues: false,
                dose: DoseLine::fromFields(['kind' => 'marks', 'unit' => 'tablet', 'morning' => '1.0', 'noon' => '0', 'night' => '0.5', 'food' => 'after_food', 'food_minutes' => 30, 'days' => 5]),
                sentenceBn: $spell('সকালে 1টি ট্যাবলেট, রাতে অর্ধেক ট্যাবলেট, 5 দিন'),
                sentenceEn: '1 tablet in the morning, half a tablet at night, for 5 days', ownWords: $spell('বেশি করে পানি খাবেন'),
            ),
            new WordsLine(
                'WEEKLY SAMPLE', [['name' => 'sample content three', 'strength' => '10 mg']], '10 mg', 'oral', typedByDoctor: true, continues: false,
                dose: DoseLine::fromFields(['kind' => 'weekly', 'unit' => 'tablet', 'morning' => '1', 'noon' => '0', 'night' => '0', 'week_days' => [4, 1], 'days' => 28, 'times' => 8]),
                sentenceBn: $spell('শুধু সোমবার ও বৃহস্পতিবার: সকালে 1টি ট্যাবলেট, 4 সপ্তাহে মোট 8 বার'),
                sentenceEn: 'Only on Monday and Thursday: 1 tablet in the morning, 8 times in 4 weeks', ownWords: null,
            ),
        ],
        tests: [['note' => null, 'name' => 'CBC'], ['name' => 'Chest X-ray', 'note' => 'PA view']],
        adviceBn: $spell('বিশ্রাম নিন।'), adviceEn: null, followUpOn: '2027-01-22',
    );
}

function recordWords(): RecordWords
{
    return new RecordWords(
        number: 'RX-2027-000456', version: 2,
        facts: ['weight' => ['said_by' => 'mother', 'kg' => '24.5'], 'pregnancy' => 'not_asked', 'age' => null, 'allergies' => ['names' => ['red tablets'], 'answer' => 'these']],
        answers: ['rule-0001' => 'yes'],
        warnings: [
            ['code' => 'rule-0001', 'kind' => 'rule', 'severity' => 'warning', 'line' => 1, 'text' => 'Sample warning', 'reason' => null],
            ['code' => 'allergy-unread', 'kind' => 'allergy', 'severity' => 'serious', 'line' => null, 'text' => 'The app cannot check "red tablets".', 'reason' => 'Asked, it was a vitamin.'],
        ],
        checkedAgainst: ['pairs' => 12, 'rule_set' => '7', 'medicine_list' => 'sample-1'],
    );
}

test('the same words give the bytes of the fixed file, in either spelling of Bangla and any order of the keys', function (int $form): void {
    $words = new PrescriptionWords;
    $spell = static fn (string $text): string => (string) Normalizer::normalize($text, $form);

    expect($words->patientBytes(patientWords($spell)))->toBe(signedBytes('patient'))
        ->and($words->recordBytes(recordWords()))->toBe(signedBytes('record'))
        ->and($words->wordsHash(signedBytes('patient'), signedBytes('record')))->toBe(WORDS_HASH);
})->with(['composed' => Normalizer::FORM_C, 'taken apart' => Normalizer::FORM_D]);

test('the fixed files are the ones that were made', function (): void {
    expect(hash('sha256', signedBytes('patient')))->toBe(PATIENT_HASH)
        ->and(hash('sha256', signedBytes('record')))->toBe(RECORD_HASH)
        ->and(signedBytes('patient'))->toContain('"format":1,')
        ->and(signedBytes('record'))->toContain('"format":1,');
});

test('format 1 is read back into the same words', function (): void {
    $words = new PrescriptionWords;

    expect($words->readPatient(signedBytes('patient')))->toEqual(patientWords(static fn (string $text): string => (string) Normalizer::normalize($text)))
        ->and($words->readRecord(signedBytes('record'))->warnings)->toEqual(recordWords()->warnings)
        ->and($words->readRecord(signedBytes('record'))->checkedAgainst)->toEqual(recordWords()->checkedAgainst)
        ->and($words->patientBytes($words->readPatient(signedBytes('patient'))))->toBe(signedBytes('patient'))
        ->and($words->recordBytes($words->readRecord(signedBytes('record'))))->toBe(signedBytes('record'));
});

test('a format nobody knows is refused and never guessed', function (string $bytes): void {
    expect(fn () => (new PrescriptionWords)->readPatient($bytes))->toThrow(UnknownWordsFormat::class);
})->with([
    'format 2' => fn (): string => str_replace('"format":1', '"format":2', signedBytes('patient')),
    'format as text' => fn (): string => str_replace('"format":1', '"format":"1"', signedBytes('patient')),
    'no format' => fn (): string => str_replace('"format":1,', '', signedBytes('patient')),
    'the other part' => fn (): string => signedBytes('record'),
    'no words' => fn (): string => 'Fever',
    'nothing' => fn (): string => '',
]);

test('the patient\'s part has no place for the record', function (): void {
    foreach (['pregnan', 'warning', 'allerg', 'reason', 'facts'] as $word) {
        expect(signedBytes('patient'))->not->toContain($word);
    }
});

test('a number with a point is refused, it would not always give the same bytes', function (): void {
    $record = new RecordWords('RX-2027-000456', 1, ['weight' => 24.5], [], [], ['rule_set' => '7', 'medicine_list' => 'sample-1', 'pairs' => 0]);

    expect(fn () => (new PrescriptionWords)->recordBytes($record))->toThrow(InvalidArgumentException::class);
});
