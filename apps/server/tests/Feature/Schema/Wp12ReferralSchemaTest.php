<?php

declare(strict_types=1);

use App\Modules\Accounts\Models\ConsentRecord;
use App\Modules\Booking\Models\Referral;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * The database rules of 2026_12_30_012050 (plan-WP-12 decision 43): one open referral of a kind per consult, no yes without its
 * consent, a day on which it ends. Two connections are in Concurrency/Wp12ReferralRaceTest.
 */

function w12c_migration(): object
{
    return require database_path('migrations/2026_12_30_012050_extend_referrals.php');
}

it('always says until when the patient may answer', function (): void {
    schemaRefuses(fn () => Referral::factory()->create(['expires_at' => null]), 'null value in column "expires_at"');
});

it('keeps one open referral of a kind for each consult, and any number that is over', function (): void {
    $first = Referral::factory()->create();
    $again = ['from_consult_id' => $first->from_consult_id];

    schemaRefuses(fn () => Referral::factory()->create($again), 'referrals_one_open_unique');
    schemaRefuses(fn () => Referral::factory()->create([...$again, 'status' => 'patient_consented', 'consent_record_id' => ConsentRecord::factory()]), 'referrals_one_open_unique');
    schemaAccepts(fn () => Referral::factory()->create([...$again, 'kind' => 'second_opinion']));
    foreach (['declined', 'expired'] as $over) {
        schemaAccepts(fn () => Referral::factory()->create([...$again, 'status' => $over]));
    }
    DB::table('referrals')->where('id', $first->id)->update(['status' => 'declined']);
    schemaAccepts(fn () => Referral::factory()->create($again));
});

it('sends nobody on without the consent that allowed it', function (string $status): void {
    schemaRefuses(fn () => Referral::factory()->create(['status' => $status]), 'referrals_agreed_check');
    schemaAccepts(fn () => Referral::factory()->create(['status' => $status, 'consent_record_id' => ConsentRecord::factory()]));
})->with(['patient_consented', 'booked']);

it('goes back whole, and gives a row of before thirty days from its first day', function (): void {
    $referral = Referral::factory()->create(['created_at' => '2027-01-02 10:00+00']);
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    w12c_migration()->down();

    expect(Schema::hasColumn('referrals', 'expires_at'))->toBeFalse()->and(Schema::hasColumn('referrals', 'decided_at'))->toBeFalse()
        ->and(DB::table('pg_indexes')->whereIn('indexname', ['referrals_open_expiry_index', 'referrals_one_open_unique', 'users_staff_without_number_index'])->count())->toBe(0);

    w12c_migration()->up();
    expect(DB::table('referrals')->where('id', $referral->id)->whereRaw("expires_at = '2027-02-01 10:00+00'")->exists())->toBeTrue()
        ->and(DB::table('pg_indexes')->whereIn('indexname', ['referrals_open_expiry_index', 'referrals_one_open_unique', 'users_staff_without_number_index'])->count())->toBe(3);
});

it('stops before it changes anything when two open ones stand there', function (): void {
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    w12c_migration()->down();
    $consult = Referral::factory()->raw()['from_consult_id'];
    foreach ([1, 2] as $_) {
        DB::table('referrals')->insert(['from_consult_id' => $consult, 'from_doctor_id' => DB::table('doctors')->value('id'), 'kind' => 'referral', 'to_doctor_id' => DB::table('doctors')->value('id'), 'reason_enc' => 'x', 'status' => 'proposed']);
    }

    expect(fn () => w12c_migration()->up())->toThrow(RuntimeException::class, 'two open referrals of one kind');
    DB::table('referrals')->delete();
    w12c_migration()->up();
});
