<?php

declare(strict_types=1);

use App\Core\DataRights\ErasureRun;
use App\Core\DataRights\HealthRecord\HealthRecordRule;
use App\Core\DataRights\Retention\RetentionTerm;
use App\Models\User;
use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Models\PersonAllergy;
use App\Modules\Booking\Models\AssistSession;
use App\Modules\Services\Models\ServiceOrder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;
use Tests\Support\ErasureFixtures;
use Tests\Support\HealthRecordFixtures;
use Tests\Support\IncidentFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\SignUpFixtures;

/*
 * The end of a health record, five years after the last thing anybody did with it (plan-WP-25 decision 7). The whole record goes, person
 * by person, with its files. What the law of money keeps stays: the booking, the consult, the checkout, without a word about health.
 */

beforeEach(function (): void {
    $this->clock = HealthRecordFixtures::boot();
});

/** @return list<string> the run in short */
function w25h_run(object $run): array
{
    return $run->only(['status', 'due', 'held', 'deleted']);
}

it('ends the whole record of a person after its years, with every file, and writes a line for each row', function (): void {
    $gone = HealthRecordFixtures::whole();
    HealthRecordFixtures::older('5 years 1 hour');
    $young = HealthRecordFixtures::whole('Karim Ali');
    $before = HealthRecordFixtures::left($young['person']);
    expect(array_keys(HealthRecordFixtures::left($gone['person'])))->toEqualCanonicalizing(array_keys(HealthRecordFixtures::GONE));

    expect(w25h_run(HealthRecordFixtures::nights()))->toBe(['status' => 'done', 'due' => 1, 'held' => 0, 'deleted' => 1])
        ->and(HealthRecordFixtures::left($gone['person']))->toBe([])
        ->and(HealthRecordFixtures::left($young['person']))->toBe($before)
        ->and(DB::table('files')->whereIn('id', $gone['files'])->whereNull('deleted_at')->count())->toBe(0)
        ->and(DB::table('files')->whereIn('id', $young['files'])->whereNull('deleted_at')->count())->toBe(count($young['files']));

    $lines = DB::table('deletion_logs')->get();
    expect($lines->pluck('person_id')->unique()->all())->toBe([$gone['person']->id])
        ->and($lines->pluck('rule_key')->unique()->all())->toBe(['retention.health_records.years_after_last_activity'])
        ->and($lines->pluck('data_type')->unique()->values()->all())->toEqualCanonicalizing([...array_keys(HealthRecordFixtures::GONE), 'prescription_versions', 'critical_alerts', 'vault_item_pages', 'files',
            'doctor_chat_messages', 'follow_up_plans', 'prescription_starts', 'bookings', 'consults']);
});

it('leaves the visit and its money, without the words and without a way back to the record', function (): void {
    $gone = HealthRecordFixtures::whole();
    HealthRecordFixtures::older('5 years 1 hour');
    $kept = fn (): array => [DB::table('bookings')->where('person_id', $gone['person']->id)->count(), DB::table('consults')->where('person_id', $gone['person']->id)->count(), DB::table('checkouts')->count()];
    $before = $kept();
    HealthRecordFixtures::nights();

    $consult = DB::table('consults')->where('id', $gone['consult']->id)->first();
    expect($kept())->toBe($before)
        ->and(DB::table('bookings')->where('person_id', $gone['person']->id)->whereNotNull('critical_alert_id')->orWhereNotNull('danger_check_id')->count())->toBe(0)
        ->and($gone['consult']->refresh()->close_reason_enc)->toBe('(erased text)')
        ->and($consult?->doctor_id)->toBe($gone['consult']->doctor_id);
});

it('ends beside a closed incident and the session of a health worker, which stay for their own years', function (): void {
    $gone = HealthRecordFixtures::whole();
    $about = ['person_id' => $gone['person']->id, 'consult_id' => $gone['consult']->id];
    $incident = IncidentFixtures::closed(User::factory()->kind('staff')->create(), $about);
    $helped = AssistSession::factory()->registeredHere()->closed()->create([...$about, 'booking_id' => $gone['consult']->booking_id]);
    HealthRecordFixtures::older('5 years 1 hour');
    HealthRecordFixtures::pastGuards(fn () => DB::update("UPDATE assist_sessions SET created_at = created_at - interval '6 years', expires_at = expires_at - interval '6 years', closed_at = closed_at - interval '6 years'"));

    expect(w25h_run(HealthRecordFixtures::nights()))->toBe(['status' => 'done', 'due' => 1, 'held' => 0, 'deleted' => 1])
        ->and(HealthRecordFixtures::left($gone['person']))->toBe([])
        ->and($incident->refresh()->consult_id)->toBe($gone['consult']->id)
        ->and($helped->refresh()->consult_id)->toBe($gone['consult']->id);
});

it('takes nothing one day too early, and nothing the second time', function (): void {
    $record = HealthRecordFixtures::whole();
    HealthRecordFixtures::older('4 years 363 days');
    $before = HealthRecordFixtures::left($record['person']);
    expect(w25h_run(HealthRecordFixtures::nights()))->toBe(['status' => 'done', 'due' => 0, 'held' => 0, 'deleted' => 0])->and(HealthRecordFixtures::left($record['person']))->toBe($before);

    HealthRecordFixtures::older('3 days');
    expect(w25h_run(HealthRecordFixtures::night()))->toBe(['status' => 'done', 'due' => 1, 'held' => 0, 'deleted' => 1])
        ->and(w25h_run(HealthRecordFixtures::night()))->toBe(['status' => 'done', 'due' => 0, 'held' => 0, 'deleted' => 0]);
});

it('keeps everything of somebody under a legal hold, on the person or on one consult, and counts them apart', function (Closure $hold): void {
    $record = HealthRecordFixtures::whole();
    // Somebody else is due, so the night does walk through its list.
    $other = HealthRecordFixtures::whole('Karim Ali');
    HealthRecordFixtures::older('9 years');
    $before = HealthRecordFixtures::left($record['person']);
    $placed = $hold($record);
    Exceptions::fake();
    expect(w25h_run(HealthRecordFixtures::nights()))->toBe(['status' => 'done', 'due' => 1, 'held' => 1, 'deleted' => 1])->and(HealthRecordFixtures::left($record['person']))->toBe($before)
        ->and(HealthRecordFixtures::left($other['person']))->toBe([]);
    // The database refuses it as well, but nobody even tried.
    Exceptions::assertNothingReported();

    $placed->forceFill(['released_by' => $placed->placed_by, 'released_at' => now(), 'release_reason' => 'The court order was lifted'])->save();
    expect(HealthRecordFixtures::night()->deleted)->toBe(1)->and(HealthRecordFixtures::left($record['person']))->toBe([]);
})->with([
    'the person' => [fn (array $record) => LegalHold::factory()->create(['person_id' => $record['person']->id])],
    'a consult' => [fn (array $record) => LegalHold::factory()->onConsult($record['consult']->id)->create()],
]);

it('asks again behind the lock of the person: a hold, an order or a new paper of the last second stops it', function (Closure $meanwhile): void {
    $record = HealthRecordFixtures::whole();
    HealthRecordFixtures::older('9 years');
    $before = HealthRecordFixtures::left($record['person']);
    $isDone = false;
    DB::listen(function (QueryExecuted $query) use ($meanwhile, $record, &$isDone): void {
        if (! $isDone && str_contains($query->sql, 'UPDATE persons SET updated_at = updated_at')) {
            $isDone = true;
            $meanwhile($record);
        }
    });
    Exceptions::fake();
    $swept = app(HealthRecordRule::class)->sweep(new RetentionTerm('retention.health_records.years_after_last_activity', 5, $this->clock->now()),
        new ErasureRun('retention', 'retention.health_records.years_after_last_activity', '5', (string) Str::uuid7()), null, 10);

    Exceptions::assertNothingReported();
    expect($isDone)->toBeTrue()->and($swept->rows)->toBe(0)->and(HealthRecordFixtures::left($record['person']))->toMatchArray(array_diff_key($before, ['person_allergies' => 0]));
})->with([
    'a hold' => [fn (array $record) => LegalHold::factory()->create(['person_id' => $record['person']->id])],
    'an order' => [fn (array $record) => ServiceOrder::factory()->create(['person_id' => $record['person']->id])],
    'an entry' => [fn (array $record) => PersonAllergy::factory()->create(['person_id' => $record['person']->id, 'recorded_by' => $record['user']->id])],
]);

it('goes on with the next person when one cannot be ended, takes nothing of that one, and says so', function (): void {
    [$first, $second] = collect([HealthRecordFixtures::whole(), HealthRecordFixtures::whole('Karim Ali')])->sortBy(fn (array $record): string => $record['person']->id)->values()->all();
    HealthRecordFixtures::older('9 years');
    $before = HealthRecordFixtures::left($first['person']);
    // A foreign key of a table that a later module brings and nobody told this rule about.
    DB::statement('CREATE TABLE w25h_later (note uuid REFERENCES consult_notes (id))');
    DB::statement('INSERT INTO w25h_later SELECT id FROM consult_notes WHERE consult_id = ?', [$first['consult']->id]);

    $run = HealthRecordFixtures::nights();
    expect(HealthRecordFixtures::left($first['person']))->toBe($before)->and(HealthRecordFixtures::left($second['person']))->toBe([])
        ->and($run->only(['due', 'deleted']))->toBe(['due' => 2, 'deleted' => 1])
        ->and(DB::table('deletion_logs')->where('person_id', $first['person']->id)->count())->toBe(0);
});

it('tries a file again that the storage did not let go, and the record is gone all the same', function (): void {
    $record = HealthRecordFixtures::whole();
    HealthRecordFixtures::older('9 years');
    $storage = ErasureFixtures::storageRefuses($record['files'][0]);
    HealthRecordFixtures::nights();
    $alive = fn (): array => DB::table('files')->whereIn('id', $record['files'])->whereNull('deleted_at')->pluck('id')->all();
    expect(HealthRecordFixtures::left($record['person']))->toBe([])->and($alive())->toBe([$record['files'][0]]);

    $storage->down = false;
    HealthRecordFixtures::night();
    expect($alive())->toBe([])->and(DB::table('deletion_logs')->where('data_type', 'files')->where('record_id', $record['files'][0])->where('person_id', $record['person']->id)->count())->toBe(1);
});

it('stops at the brake when too many are due at once, and takes nobody', function (): void {
    SignUpFixtures::setting('retention.brake_least_rows', 1);
    SignUpFixtures::setting('retention.brake_rows', 1);
    [$one, $two] = [HealthRecordFixtures::whole(), HealthRecordFixtures::whole('Karim Ali')];
    HealthRecordFixtures::older('9 years');

    expect(w25h_run(HealthRecordFixtures::nights()))->toBe(['status' => 'stopped', 'due' => 2, 'held' => 0, 'deleted' => 0])
        ->and(HealthRecordFixtures::left($one['person']))->not->toBe([])->and(HealthRecordFixtures::left($two['person']))->not->toBe([]);
});

it('takes nothing in the night after somebody changed the years', function (): void {
    $record = HealthRecordFixtures::whole();
    HealthRecordFixtures::older('6 years');
    SignUpFixtures::setting('retention.access_logs.years', 9);
    SignUpFixtures::setting('retention.health_records.years_after_last_activity', 7);
    HealthRecordFixtures::nights();
    $this->clock->advance('24 hours');
    SignUpFixtures::setting('retention.health_records.years_after_last_activity', 5);

    expect(HealthRecordFixtures::night()->only(['status', 'reason', 'due', 'deleted']))->toBe(['status' => 'counted', 'reason' => 'new_value', 'due' => 1, 'deleted' => 0])
        ->and(HealthRecordFixtures::left($record['person']))->not->toBe([]);
    $this->clock->advance('24 hours');
    expect(HealthRecordFixtures::night()->deleted)->toBe(1);
});

it('ends the record of somebody who was erased long ago, and of a child who never had a login', function (): void {
    $record = HealthRecordFixtures::whole();
    HealthRecordFixtures::older('9 years');
    DB::table('persons')->where('id', $record['person']->id)->update(['erased_at' => now()->subYears(6), 'birth_date' => null, 'display_name' => 'Erased person']);
    $group = PeopleFixtures::group(PeopleFixtures::patient('Karim Ali')[1]);
    $child = PeopleFixtures::dependant($group, 'Tuni');
    PersonAllergy::factory()->create(['person_id' => $child->id, 'created_at' => now()->subYears(9)]);
    Person::query()->whereKey($child->id)->update(['birth_date' => now()->subYears(20)->format('Y-m-d'), 'created_at' => now()->subYears(9)]);
    HealthRecordFixtures::nights();

    expect(HealthRecordFixtures::left($record['person']))->toBe([])->and(DB::table('person_allergies')->where('person_id', $child->id)->count())->toBe(1);
    Person::query()->whereKey($child->id)->update(['birth_date' => now()->subYears(24)->format('Y-m-d')]);
    HealthRecordFixtures::night();
    expect(DB::table('person_allergies')->where('person_id', $child->id)->count())->toBe(0);
});
