<?php

declare(strict_types=1);

use App\Modules\Payments\Models\DoctorEarning;
use App\Modules\Prescriptions\Jobs\FillPatientRowsJob;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use App\Modules\Prescriptions\Support\SealCheck;
use App\Modules\Services\Models\ServiceOrder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\HealthRecordFixtures;
use Tests\Support\PharmacyFixtures;

/*
 * What is left around a health record that ended (plan-WP-25 decision 7): the paper of an order at a pharmacy, the nightly check of the
 * seals, the page behind the QR code, and the numbers of the doctor and the money.
 */

beforeEach(function (): void {
    Storage::fake('local');
    $this->clock = HealthRecordFixtures::boot();
    $this->record = HealthRecordFixtures::whole();
    $this->version = (string) $this->record['prescription']->current_version_id;
});

/** An order of the first of three medicines of a second paper, long over. */
function w25p_ordered(): ServiceOrder
{
    $paper = HealthRecordFixtures::signedPaper(test()->record['person']);
    $first = PharmacyFixtures::items((string) $paper->current_version_id)[0];
    $order = PharmacyFixtures::sent(test()->record['user'], $paper, PharmacyFixtures::pharmacy(test()->record['person']), ['itemIds' => [$first]]);
    HealthRecordFixtures::pastGuards(fn () => DB::table('service_orders')->where('id', $order->id)->update(['status' => 'cancelled']));

    return $order;
}

it('keeps the paper of an order as long as the order, with what was ordered and nothing about the patient or the illness', function (): void {
    $order = w25p_ordered();
    $kept = (string) $order->prescription_version_id;
    $item = (string) DB::table('service_order_items')->where('order_id', $order->id)->value('prescription_item_id');
    DB::table('prescription_shares')->where('version_id', $kept)->existsOr(fn () => throw new LogicException('the pharmacy got no share'));
    $doctor = (string) DB::table('prescription_versions')->where('id', $kept)->value('signed_by_doctor_id');
    HealthRecordFixtures::older('5 years 1 hour');
    expect(HealthRecordFixtures::nights()->deleted)->toBe(1);

    $paper = DB::table('prescription_versions')->where('id', $kept)->first();
    $model = PrescriptionVersion::query()->withoutGlobalScopes()->findOrFail($kept);
    expect(DB::table('service_orders')->where('id', $order->id)->value('prescription_version_id'))->toBe($kept)
        ->and(DB::table('prescription_items')->where('version_id', $kept)->pluck('id')->all())->toBe([$item])
        ->and(DB::table('prescription_items')->where('id', $item)->first(['prior_evidence_vault_item_id', 'instructions_bn']))->toEqual((object) ['prior_evidence_vault_item_id' => null, 'instructions_bn' => null])
        ->and([$model->diagnosis_enc, $model->patient_words_enc, $model->record_words_enc, $model->safety_facts_enc])->toBe(array_fill(0, 4, '(erased text)'))
        ->and(array_filter([$paper?->diagnosis_code, $paper?->chief_complaint_enc, $paper?->findings_enc, $paper?->advice_bn, $paper?->advice_en, $paper?->check_number_enc, $paper?->pdf_file_id]))->toBe([])
        ->and($paper?->signed_by_doctor_id)->toBe($doctor)
        ->and(HealthRecordFixtures::left($this->record['person']))->toBe(['prescriptions' => 1])
        ->and(DB::table('files')->whereIn('id', $this->record['files'])->whereNull('deleted_at')->count())->toBe(0)
        ->and(DB::table('deletion_logs')->where('record_id', $kept)->value('method'))->toBe('anonymised')
        ->and(DB::table('prescription_versions')->where('id', $this->version)->exists())->toBeFalse();

    // It is on no page any more, and no night looks at it again.
    expect(Prescription::query()->count())->toBe(0)->and(PrescriptionVersion::query()->count())->toBe(0)
        ->and(HealthRecordFixtures::night()->only(['due', 'deleted']))->toBe(['due' => 0, 'deleted' => 0]);
});

it('puts no paper that ended back into the papers of the patient', function (): void {
    $order = w25p_ordered();
    HealthRecordFixtures::older('9 years');
    HealthRecordFixtures::nights();
    Exceptions::fake();
    app()->call([new FillPatientRowsJob, 'handle']);
    // Not even tried: a try each night would fill its list with papers it can do nothing for.
    Exceptions::assertNothingReported();

    expect(DB::table('prescription_versions')->where('id', $order->prescription_version_id)->whereNotNull('emptied_at')->exists())->toBeTrue()
        ->and(DB::table('vault_items')->where('person_id', $this->record['person']->id)->count())->toBe(0)
        ->and(DB::table('prescription_starts')->count())->toBe(0);
});

it('goes through all when a prescription has more versions than the one that was ordered', function (): void {
    $first = w25p_ordered()->prescription_version_id;
    $second = (string) Str::uuid7();
    HealthRecordFixtures::pastGuards(function () use ($first, $second): void {
        DB::table('prescription_versions')->where('id', $first)->update(['status' => 'superseded']);
        DB::statement("INSERT INTO prescription_versions SELECT (jsonb_populate_record(v, jsonb_build_object('id', ?::text, 'version_no', 2, 'status', 'signed', 'amend_reason', 'A word was wrong', 'pdf_file_id', NULL))).* FROM prescription_versions v WHERE id = ?", [$second, $first]);
        DB::table('prescriptions')->where('current_version_id', $first)->update(['current_version_id' => $second, 'status' => 'amended']);
    });
    HealthRecordFixtures::older('9 years');

    expect(HealthRecordFixtures::nights()->deleted)->toBe(1)
        ->and(DB::table('prescription_versions')->whereNotNull('emptied_at')->pluck('id')->all())->toEqualCanonicalizing([$first, $second]);
});

it('does not take a paper that ended for a lost one, and still finds one that is gone without a line', function (): void {
    $other = HealthRecordFixtures::whole('Karim Ali');
    $signed = fn (array $record): string => (string) HealthRecordFixtures::signedPaper($record['person'])->current_version_id;
    [$ended, $lost] = [$signed($this->record), $signed($other)];
    $problems = function (): string {
        app()->forgetScopedInstances();

        return implode("\n", app(SealCheck::class)->run()['problems']);
    };
    // The first look writes both into a list, which is a file and knows nothing of the database.
    expect($problems())->not->toContain($ended)->not->toContain($lost);
    HealthRecordFixtures::older('9 years');
    DB::table('person_allergies')->where('person_id', $other['person']->id)->update(['created_at' => now()]);
    HealthRecordFixtures::nights();
    expect(DB::table('prescription_versions')->where('id', $ended)->exists())->toBeFalse()->and(DB::table('prescription_versions')->where('id', $lost)->exists())->toBeTrue()
        ->and($problems())->not->toContain($ended);

    HealthRecordFixtures::pastGuards(fn () => DB::table('prescription_versions')->where('id', $lost)->delete());
    expect($problems())->not->toContain($ended)->toContain("version {$lost}: stands in the list of")->toContain('is gone from the database');
    // A line of another rule is no answer: only the end of the record takes a signed paper.
    DB::table('deletion_logs')->insert(['data_type' => 'prescription_versions', 'record_id' => $lost, 'person_id' => $other['person']->id, 'method' => 'deleted', 'trigger' => 'retention',
        'rule_key' => 'retention.finance.years', 'rule_value' => '6', 'job_run_id' => (string) Str::uuid7(), 'files_deleted' => 0, 'deleted_at' => now()]);
    expect($problems())->toContain("version {$lost}: stands in the list of");
});

it('answers the QR code of a paper that ended like one that never was', function (bool $wasOrdered): void {
    $paper = $wasOrdered ? Prescription::query()->whereKey(PrescriptionVersion::query()->findOrFail(w25p_ordered()->prescription_version_id)->prescription_id)->firstOrFail()
        : HealthRecordFixtures::signedPaper($this->record['person']);
    auth()->logout();
    $page = fn (string $code): string => str_replace($code, '', (string) $this->get("/en/rx/{$code}/1")->assertNotFound()->getContent());
    $this->get("/en/rx/{$paper->qr_token}/1")->assertOk();
    HealthRecordFixtures::older('9 years');
    HealthRecordFixtures::nights();

    expect($page((string) $paper->qr_token))->toBe($page(str_repeat('A', 26)));
})->with(['gone' => [false], 'kept for an order' => [true]]);

it('changes no number of the doctor, of the statistics or of the money', function (): void {
    w25p_ordered();
    DoctorEarning::factory()->create(['booking_id' => $this->record['booking']->id, 'doctor_id' => $this->record['consult']->doctor_id]);
    $sums = fn (): array => array_map(static fn (string $sql): string => (string) json_encode(DB::select($sql)), [
        'consults of each doctor' => 'SELECT doctor_id, status, close_kind, service_outcome, count(*), sum(video_seconds) FROM consults GROUP BY 1, 2, 3, 4 ORDER BY 1, 2, 3, 4',
        'bookings of each kind' => 'SELECT doctor_id, kind, status, count(*), sum(fee_taka) FROM bookings GROUP BY 1, 2, 3 ORDER BY 1, 2, 3',
        'earnings' => 'SELECT to_jsonb(e) FROM doctor_earnings e ORDER BY id',
        'baskets' => 'SELECT to_jsonb(c) FROM checkouts c ORDER BY id',
        'payments' => 'SELECT to_jsonb(p) FROM payments p ORDER BY id',
        'refunds' => 'SELECT to_jsonb(r) FROM refunds r ORDER BY id',
        'invoices' => 'SELECT to_jsonb(i) FROM invoices i ORDER BY id',
        'ledger' => 'SELECT account_id, sum(debit_amount), sum(credit_amount) FROM journal_lines GROUP BY 1 ORDER BY 1',
        'orders' => 'SELECT id, status, total_taka, partner_share_taka FROM service_orders ORDER BY id',
        'lines of orders' => 'SELECT to_jsonb(l) FROM service_order_items l ORDER BY id',
        'ratings' => 'SELECT to_jsonb(r) FROM reviews r ORDER BY id',
        'visits' => 'SELECT to_jsonb(q) FROM queue_entries q ORDER BY booking_id',
    ]);
    HealthRecordFixtures::older('9 years');
    $before = $sums();
    expect(HealthRecordFixtures::nights()->deleted)->toBe(1)->and($sums())->toBe($before);
});
