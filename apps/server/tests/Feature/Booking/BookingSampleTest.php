<?php

declare(strict_types=1);

use App\Core\Files\Models\StoredFile;
use App\Core\Http\ETag;
use App\Core\Sample\Models\SampleDataRun;
use App\Core\Sample\SampleAction;
use App\Core\Sample\SampleRunFailed;
use App\Core\Sample\SampleRunner;
use App\Core\Sample\SampleRunStatus;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Accounts\Models\ConsentRecord;
use App\Modules\Accounts\Models\Person;
use App\Modules\Booking\Actions\Intake\SaveVoiceNote;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\IntakeForm;
use App\Modules\Calls\Models\Consult;
use App\Modules\Foundation\SignIn\Surface;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\OfficeFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\ReviewPages;
use Tests\Support\VaultPapers;

/*
 * The sample bookings (plan-WP-12, "Sample data", decision 47): every state somebody wants to try is there for a login that can
 * sign in, the pages show it, and after the pages were used `sample:reset` takes it all away and a seed brings it back. The seed
 * day is Friday, 15 January 2027, noon in Dhaka.
 */

beforeEach(function (): void {
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    Storage::fake('local');
    $this->seed(DatabaseSeeder::class);
});

// A sample seed stores a real picture for every document.
afterEach(fn () => ReviewPages::sweep());

const WP12A_E_TABLES = ['bookings', 'booking_status_history', 'booking_moves', 'consults', 'intake_forms', 'danger_sign_checks'];

function wp12a_e_run(SampleAction $action): void
{
    app()->forgetScopedInstances();
    expect(app(SampleRunner::class)->run($action)->status)->toBe(SampleRunStatus::Ok);
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    DB::statement('SET CONSTRAINTS ALL DEFERRED'); // as at the start of the transaction of the next run
}

function wp12a_e_login(string $code): User
{
    return User::query()->where('email', strtolower($code).'@sample.dorodi.invalid')->sole();
}

/** The person of a login, or the child of the sample family. */
function wp12a_e_person(string $code): string
{
    return (string) ($code === 'DEP' ? DB::table('persons')->where('display_name', 'Sample DEP (child)')->value('id')
        : DB::table('persons')->where('user_id', wp12a_e_login($code)->id)->value('id'));
}

/** @return list<string> the bookings of this person as "status", the coming ones with a form as "status, form" */
function wp12a_e_bookings(string $code): array
{
    $rows = DB::table('bookings as b')->leftJoin('intake_forms as f', 'f.booking_id', '=', 'b.id')->where('b.person_id', wp12a_e_person($code))
        ->get(['b.status', 'b.scheduled_start', 'b.doctor_out_since', 'b.cancel_reason', 'f.id as form'])
        ->map(fn (object $b): string => implode(', ', array_filter([
            $b->status, $b->form === null ? null : 'form', $b->doctor_out_since === null ? null : 'doctor out', $b->cancel_reason === null ? null : 'by the office',
        ])))->all();
    sort($rows);

    return $rows;
}

function wp12a_e_flag(): string
{
    return (string) DB::scalar("SELECT coalesce(current_setting('dorodi.sample_reset', true), '')");
}

it('gives every login that books each state to try', function (): void {
    wp12a_e_run(SampleAction::Seed);

    expect(wp12a_e_bookings('PAT'))->toBe(['cancelled', 'completed, form', 'confirmed, doctor out', 'confirmed, form', 'pending_payment'])
        ->and(wp12a_e_bookings('DEP'))->toBe(['cancelled, by the office', 'completed, form', 'confirmed, form'])
        ->and(wp12a_e_bookings('CG'))->toBe(['confirmed, form'])
        // The other person CG looks after: that link was agreed to on the older text, so the form stays closed.
        ->and(wp12a_e_bookings('FAD'))->toBe(['confirmed'])
        ->and(DB::table('booking_moves')->count())->toBe(1)
        // Time enough for a walk: the job that lets unpaid times go every minute leaves it for a day. The two whose money is held at the
        // bank (MoneySampleTest) wait too, and belong to others.
        ->and(DB::table('bookings')->where('person_id', wp12a_e_person('PAT'))->where('status', 'pending_payment')->where('pay_by', '>=', '2027-01-16 06:00:00+00')->count())->toBe(1)
        ->and(DB::table('slots as s')->join('bookings as b', 'b.slot_id', '=', 's.id')->where('b.person_id', wp12a_e_person('PAT'))->where('s.status', 'held')->where('s.hold_expires_at', '>=', '2027-01-16 06:00:00+00')->count())->toBe(1)
        // No sound: nobody's voice, and nothing that sounds like it.
        ->and(DB::table('voice_notes')->count())->toBe(0)
        // Every live booking has its time, and every booking its consult and its history.
        ->and(DB::table('bookings as b')->join('slots as s', 's.id', '=', 'b.slot_id')->whereIn('b.status', ['confirmed', 'completed'])->whereColumn('s.booking_id', '<>', 'b.id')->count())->toBe(0)
        ->and(DB::table('bookings as b')->leftJoin('consults as c', 'c.booking_id', '=', 'b.id')->whereNull('c.id')->count())->toBe(0)
        ->and(DB::table('bookings as b')->whereNotExists(fn ($h) => $h->from('booking_status_history as h')->whereColumn('h.booking_id', 'b.id')->whereColumn('h.to_status', 'b.status'))->count())->toBe(0);
});

it('fills the pages: two pages for the office, a call to make, and something for each of the three doctors', function (): void {
    wp12a_e_run(SampleAction::Seed);

    OfficeFixtures::signIn(wp12a_e_login('OPS'));
    $first = OfficeFixtures::props('/admin/bookings')['bookings'];
    $calls = OfficeFixtures::props('/admin/bookings?filter[doctor_out]=1')['bookings']['data'];
    expect($first['data'])->toHaveCount(20)
        ->and($first['meta']['next_cursor'] ?? null)->not->toBeNull()
        ->and($calls)->toHaveCount(1)
        ->and($calls[0]['doctorCannotCome'])->toBeTrue();

    foreach (['DOC', 'DUT', 'SUP'] as $code) {
        $login = wp12a_e_login($code);
        $start = DB::table('bookings')->where('doctor_id', DB::table('doctors')->where('user_id', $login->id)->value('id'))->where('status', 'confirmed')
            ->where('scheduled_start', '>', '2027-01-15 06:00:00+00')->min('scheduled_start');
        OfficeFixtures::signIn($login, Surface::Console);
        $day = (string) DB::scalar("SELECT to_char(?::timestamptz AT TIME ZONE 'Asia/Dhaka', 'YYYY-MM-DD')", [$start]);
        expect(OfficeFixtures::props("/console/bookings?day={$day}")['bookings']['data'])->not->toBe([], $code);
    }
});

it('shows the patient the choice when the doctor cannot come, and the caregiver the form of one person and not of the other', function (): void {
    wp12a_e_run(SampleAction::Seed);
    $show = function (string $login, string $person, string $status, bool $doctorOut = false): array {
        $id = DB::table('bookings')->where('person_id', wp12a_e_person($person))->where('status', $status)->whereNull('doctor_out_since', not: $doctorOut)->value('id');
        PeopleFixtures::web(wp12a_e_login($login));

        return PeopleFixtures::page('/app/people/'.wp12a_e_person($person)."/bookings/{$id}")[1];
    };

    $out = $show('PAT', 'PAT', 'confirmed', doctorOut: true);
    expect($out['doctorCannotCome'])->toBeTrue()
        ->and($show('CG', 'PAT', 'confirmed')['own']['formClosed'])->toBeNull()
        ->and($show('CG', 'FAD', 'confirmed')['own']['formClosed'])->toBeString()
        // The child of the family, opened by its parent.
        ->and($show('PAT', 'DEP', 'confirmed')['own']['formClosed'])->toBeNull();
});

it('goes away after the pages were used, a consent among it, and comes back; a real person keeps every row', function (): void {
    wp12a_e_run(SampleAction::Seed);
    // A real person beside the samples, with a consult they said yes to.
    $real = Consult::factory()->create(['status' => 'waiting']);
    DB::table('persons')->where('id', $real->person_id)->update(['is_sample' => false]);
    DB::table('doctors')->where('id', $real->doctor_id)->update(['is_sample' => false]);
    $yes = ConsentRecord::factory()->create(['person_id' => $real->person_id, 'context' => 'consult', 'consult_id' => $real->id]);
    DB::table('consults')->where('id', $real->id)->update(['consent_record_id' => $yes->id]);
    $realRows = fn (): array => [
        DB::table('consent_records')->where('person_id', $real->person_id)->orderBy('id')->get()->toArray(),
        DB::table('bookings')->where('person_id', $real->person_id)->get()->toArray(), DB::table('consults')->where('id', $real->id)->get()->toArray(),
    ];
    $before = $realRows();
    $sampleBookings = fn (): int => DB::table('bookings')->where('person_id', '<>', $real->person_id)->count();
    $seeded = $sampleBookings();

    $pat = wp12a_e_login('PAT');
    $person = wp12a_e_person('PAT');
    PeopleFixtures::web($pat);
    $url = "/app/people/{$person}/bookings";
    $id = (string) DB::table('bookings')->where('person_id', $person)->where('status', 'confirmed')->whereNull('doctor_out_since')->value('id');
    $doctor = (string) DB::table('bookings')->where('id', $id)->value('doctor_id');
    $free = fn (): string => (string) DB::table('slots')->where('doctor_id', $doctor)->where('status', 'open')->where('starts_at', '>', '2027-01-22 00:00:00+00')->orderBy('starts_at')->value('id');

    // Tick the consent, change the form, move, book another one, cancel that one: each through its own page.
    $text = DB::table('consent_documents')->where('key', 'consult_consent')->where('locale', 'bn')->where('status', 'published')->value('version');
    PeopleFixtures::form('post', "{$url}/{$id}/consent", ['consent' => true, 'version' => $text, 'shown_locale' => 'bn'], "{$url}/{$id}")->assertStatus(303);
    $form = IntakeForm::query()->where('booking_id', $id)->sole();
    PeopleFixtures::form('put', "{$url}/{$id}/intake", ['answers' => ['problem' => 'আবার লিখলাম: পরীক্ষা।'], 'version' => ETag::of('intake_forms', $form->id)], "{$url}/{$id}")->assertStatus(303);
    PeopleFixtures::form('post', "{$url}/{$id}/move", ['slot_id' => $free(), 'version' => ETag::of('bookings', $id)], "{$url}/{$id}")->assertStatus(303);
    $this->clock->advance('2 minutes');
    PeopleFixtures::form('post', "/app/people/{$person}/danger-checks", ['version' => DB::table('rule_sets')->where('kind', 'danger_signs')->where('status', 'active')->value('id'), 'signs' => []])->assertStatus(303);
    PeopleFixtures::form('post', $url, [
        'slot_id' => $free(), 'mode' => 'video', 'fee_shown_taka' => DB::table('bookings')->where('id', $id)->value('fee_taka'),
        'danger_check_id' => DB::table('danger_sign_checks')->where('person_id', $person)->orderByDesc('created_at')->value('id'),
    ])->assertStatus(303);
    $new = Booking::query()->where('person_id', $person)->where('created_at', '>', '2027-01-15 06:01:00+00')->sole();
    PeopleFixtures::form('post', "{$url}/{$new->id}/cancel", ['share_bp' => null, 'version' => ETag::of('bookings', $new->id)], "{$url}/{$new->id}")->assertStatus(303);
    expect(PeopleFixtures::errors(PeopleFixtures::visit("{$url}/{$id}")))->toBe([])
        ->and(DB::table('consults')->where('booking_id', $id)->value('consent_record_id'))->not->toBeNull()
        ->and(DB::table('booking_moves')->where('booking_id', $id)->count())->toBe(1)
        ->and($new->refresh()->status)->toBe('cancelled');

    wp12a_e_run(SampleAction::Reset);

    $flag = wp12a_e_flag();
    $left = array_map(fn (string $table): int => DB::table($table)->count(), array_combine(WP12A_E_TABLES, WP12A_E_TABLES));
    expect($left)->toBe(['bookings' => 1, 'booking_status_history' => 0, 'booking_moves' => 0, 'consults' => 1, 'intake_forms' => 0, 'danger_sign_checks' => 0])
        ->and(DB::table('consent_records')->whereNotNull('consult_id')->pluck('id')->all())->toBe([$yes->id])
        ->and($flag)->toBe('')
        ->and($realRows())->toEqual($before);

    wp12a_e_run(SampleAction::Seed);

    expect($sampleBookings())->toBe($seeded)
        ->and(wp12a_e_bookings('PAT'))->toBe(['cancelled', 'completed, form', 'confirmed, doctor out', 'confirmed, form', 'pending_payment'])
        ->and($realRows())->toEqual($before);
});

// Both lie in the storage of the vault. The vault is emptied before the bookings go, because a paper may name a consult.
it('takes away a recording and a paper about a consult that somebody added to the samples, with their bytes', function (): void {
    wp12a_e_run(SampleAction::Seed);
    $pat = wp12a_e_login('PAT');
    $person = wp12a_e_person('PAT');
    $id = (string) DB::table('bookings')->where('person_id', $person)->where('status', 'confirmed')->whereNull('doctor_out_since')->value('id');
    $sound = UploadedFile::fake()->createWithContent('sound.mp4', (string) file_get_contents(base_path('tests/Fixtures/Sound/chrome-aac.mp4')));
    $note = app(SaveVoiceNote::class)->handle($pat, $person, $id, $sound);
    $paper = VaultPapers::paper(Person::query()->findOrFail($person), withBytes: true);
    $paper->forceFill(['consult_id' => DB::table('consults')->where('booking_id', $id)->value('id')])->save();
    $files = StoredFile::query()->whereIn('id', [$note->file_id, $paper->file_id])->get();
    expect($files)->toHaveCount(2)->and($files->every(fn (StoredFile $file): bool => VaultPapers::hasObject($file)))->toBeTrue();

    wp12a_e_run(SampleAction::Reset);

    expect(array_map(fn (string $table): int => DB::table($table)->count(), ['voice_notes', 'vault_items', 'bookings', 'consults']))->toBe([0, 0, 0, 0])
        ->and(StoredFile::query()->whereIn('id', [$note->file_id, $paper->file_id])->count())->toBe(0)
        ->and($files->contains(fn (StoredFile $file): bool => VaultPapers::hasObject($file)))->toBeFalse();
});

it('stops with a plain sentence when a real person has a booking with a sample doctor, and takes nothing away', function (): void {
    wp12a_e_run(SampleAction::Seed);
    $doctor = DB::table('doctors')->where('bmdc_number', 'SAMPLE-0001')->value('id');
    $slot = DB::table('slots')->where('doctor_id', $doctor)->where('status', 'open')->first();
    $real = Booking::factory()->create(['doctor_id' => $doctor, 'slot_id' => $slot->id, 'speciality_id' => $slot->speciality_id, 'scheduled_start' => $slot->starts_at, 'status' => 'cancelled']);
    DB::table('persons')->where('id', $real->person_id)->update(['is_sample' => false]);
    $count = DB::table('bookings')->count();

    expect(fn () => app(SampleRunner::class)->run(SampleAction::Reset))->toThrow(SampleRunFailed::class)
        ->and(DB::table('bookings')->count())->toBe($count)
        ->and(wp12a_e_flag())->toBe('');
    $why = null;
    try {
        app(SampleRunner::class)->run(SampleAction::Reset);
    } catch (SampleRunFailed $e) {
        $why = $e->getPrevious()?->getMessage();
    }
    expect($why)->toContain('1 booking of people who are not sample data')
        ->and(SampleDataRun::query()->where('action', 'reset')->where('status', 'failed')->count())->toBe(2);
});

it('gives a person who has a booking no second set, also on a later day', function (): void {
    wp12a_e_run(SampleAction::Seed);
    $count = fn (): array => array_map(fn (string $table): int => DB::table($table)->count(), WP12A_E_TABLES);
    $before = $count();

    $this->clock->advance('3 days');
    wp12a_e_run(SampleAction::Seed);

    expect($count())->toBe($before);
});
