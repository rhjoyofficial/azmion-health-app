<?php

declare(strict_types=1);

use App\Core\RuleSets\RuleSetKind;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Booking\Models\DangerSignCheck;
use App\Modules\Booking\Models\VoiceNote;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\ApplyFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\DoctorOutFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\HelperFixtures;
use Tests\Support\IntakeFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\PassMoneyStandIn;
use Tests\Support\PeopleFixtures;
use Tests\Support\ReferralFixtures;
use Tests\Support\RuleSetFixtures;

uses(RefreshDatabase::class);

/*
 * plan-WP-12, T1: nobody books, reads, changes or cancels for a person who is not theirs. Every door of the patient's side of WP-12a, on
 * the website and in the app, times everybody who might try it. The answer for the real ids is the answer for ids that do not exist, to the
 * byte but the ids and the number of the request, and nothing is written. A new route with an id in its address turns the first
 * test red until it stands in the table. The office and the console have the same proof in Office/WhoMayLookTest and
 * Console/DoctorBookingsTest: there a role decides, not a family. Beside a health worker the open session decides: Assist/BookBesideTest.
 */

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->doctor = CalendarFixtures::doctor();
    $this->booking = MyBookingFixtures::paid($this->user, $this->person->id, BookingFixtures::slot($this->doctor, '2027-01-17 09:00'));
    PeopleFixtures::web($this->user);
    PeopleFixtures::form('post', IntakeFixtures::url($this->booking, 'voice-note'), ['recording' => wp12a_idor_sound()])->assertStatus(303)->assertSessionHasNoErrors();
    $this->note = VoiceNote::query()->sole();
    // The doctor cannot come, and a dearer one is offered: the doors of WP-19b have something behind them.
    PassMoneyStandIn::bind();
    $offer = DoctorOutFixtures::pass(DoctorOutFixtures::login($this->doctor), $this->booking, DoctorOutFixtures::colleague($this->doctor, 800, '2027-01-17 09:00'), 800, at: '2027-01-17 09:00');
    $this->ids = [
        'offer' => $offer->id,
        'person' => $this->person->id, 'booking' => $this->booking->id, 'doctor' => $this->doctor, 'note' => $this->note->id, 'file' => (string) $this->note->file_id,
        'check' => DangerSignCheck::factory()->create([
            'person_id' => $this->person->id, 'checked_by_user_id' => $this->user->id, 'rule_set_id' => RuleSetFixtures::currentActiveSet(RuleSetKind::DangerSigns),
            'outcome' => 'emergency_shown', 'emergency_shown_at' => now(), 'continued_to' => null,
        ])->id,
        'session' => HelperFixtures::session(HelperFixtures::worker(), $this->person)->id,
        'slot' => BookingFixtures::slot($this->doctor, '2027-01-19 10:00'),
        'referral' => ReferralFixtures::waits(ReferralFixtures::over($this->user, $this->person, CalendarFixtures::doctor()), $this->doctor)->id,
    ];
    $this->apps = [];
});

afterEach(fn () => ApplyFixtures::forgetObjects());

function wp12a_idor_sound(): UploadedFile
{
    return UploadedFile::fake()->createWithContent('note.mp4', (string) file_get_contents(base_path('tests/Fixtures/Sound/chrome-aac.mp4')));
}

/**
 * Every door with an id of the patient's side: what is sent there, right in every other way. `person_id` in what is sent: the three
 * doors of the app that name the person in the body or in the query.
 *
 * @return array<string, array{0: string, 1: Closure(array<string, string>): array<string, mixed>}>
 */
function wp12a_idor_doors(): array
{
    $none = fn (): array => [];
    $book = fn (array $ids): array => ['slot_id' => test()->ids['slot'], 'mode' => 'video', 'fee_shown_taka' => BookingFixtures::FEE, 'danger_check_id' => $ids['check']];
    $signs = fn (): array => ['version' => RuleSetFixtures::currentActiveSet(RuleSetKind::DangerSigns), 'signs' => []];
    $sound = fn (): array => ['recording' => wp12a_idor_sound()];
    $consent = fn (): array => ['consent' => true, 'version' => 1, 'shown_locale' => 'bn'];
    $version = 'W/"'.str_repeat('0', 32).'"';
    $move = fn (): array => ['slot_id' => test()->ids['slot'], 'version' => $version];
    $accept = fn (array $ids): array => ['offer_id' => $ids['offer'], 'settle' => 'due', 'consent' => true, 'version' => 1, 'shown_locale' => 'bn'];
    $cancel = fn (): array => ['share_bp' => 10_000, 'refund_to' => 'wallet', 'version' => $version];

    return [
        'app.people.assist.show' => ['get', $none],
        'app.people.assist.end' => ['post', $none],
        'app.people.book' => ['get', $none],
        'app.people.book.doctors' => ['get', $none],
        'app.people.book.times' => ['get', $none],
        'app.people.emergency' => ['get', $none],
        'app.people.danger-checks.store' => ['post', $signs],
        'app.people.danger-checks.left' => ['post', fn (): array => ['to' => 'left']],
        'app.people.bookings.store' => ['post', $book],
        'app.people.bookings.index' => ['get', $none],
        'app.people.bookings.show' => ['get', $none],
        'app.people.bookings.intake' => ['put', fn (): array => ['answers' => ['problem' => 'I have a cough.'], 'version' => null]],
        'app.people.bookings.voice-note.store' => ['post', $sound],
        'app.people.bookings.voice-note.destroy' => ['delete', $none],
        'app.people.bookings.consent' => ['post', $consent],
        'app.people.bookings.pay' => ['post', fn (): array => ['use_wallet' => false, 'total' => 500]],
        'app.people.instant' => ['get', $none],
        'app.people.instant.store' => ['post', fn (array $ids): array => ['mode' => 'video', 'fee_shown_taka' => 300, 'danger_check_id' => $ids['check'], 'urgent' => true]],
        // A booked time is no place in the line, so the owner meets 404 here too; Queue/InstantPagesTest has them with a real one.
        'app.people.bookings.queue' => ['get', $none],
        'app.people.bookings.queue.leave' => ['delete', fn (): array => ['share_bp' => 10_000]],
        'app.people.bookings.move' => ['post', $move],
        'app.people.bookings.cancel' => ['post', $cancel],
        'app.people.bookings.new-doctor' => ['get', $none],
        'app.people.bookings.new-doctor.accept' => ['post', $accept],
        'app.people.bookings.new-doctor.decline' => ['post', fn (array $ids): array => ['offer_id' => $ids['offer']]],
        'app.people.bookings.new-time.ok' => ['post', $none],
        'app.people.referrals.index' => ['get', $none],
        'app.people.referrals.show' => ['get', $none],
        'app.people.referrals.accept' => ['post', $consent],
        'app.people.referrals.decline' => ['post', $none],
        'app.people.referrals.bookings' => ['post', $book],
        'app.bookings.voice-notes.show' => ['get', $none],
        'api.referrals.consent' => ['post', $consent],
        'api.bookings.show' => ['get', $none],
        'api.bookings.reschedule' => ['post', $move],
        'api.bookings.cancel' => ['post', $cancel],
        'api.bookings.pass-offer.show' => ['get', $none],
        'api.bookings.pass-offer.decide' => ['post', fn (array $ids): array => ['decision' => 'accept', ...$accept($ids)]],
        'api.bookings.intake.show' => ['get', $none],
        'api.bookings.intake.update' => ['put', fn (): array => ['answers' => [['question' => 'problem', 'answer' => 'I have a cough.']]]],
        'api.bookings.voice-notes.store' => ['post', $sound],
        'api.bookings.voice-notes.show' => ['get', $none],
        'api.bookings.voice-notes.sound' => ['get', $none],
        'api.bookings.consent' => ['post', $consent],
        'api.bookings.pay' => ['post', fn (): array => ['use_wallet' => false, 'total' => 500]],
        'api.bookings.index' => ['get', fn (array $ids): array => ['filter' => ['person_id' => $ids['person']]]],
        'api.bookings.store' => ['post', fn (array $ids): array => [...$book($ids), 'person_id' => $ids['person']]],
        'api.instant-queue.show' => ['get', $none],
        'api.instant-queue.destroy' => ['delete', fn (): array => ['share_bp' => 10_000]],
        'api.instant-queue.store' => ['post', fn (array $ids): array => ['mode' => 'video', 'fee_shown_taka' => 300, 'danger_check_id' => $ids['check'], 'person_id' => $ids['person']]],
        'api.danger-checks.store' => ['post', fn (array $ids): array => [...$signs(), 'person_id' => $ids['person']]],
    ];
}

/** This door as this login, with these ids. @param array<string, string> $ids @param array<string, string> $app the headers of the app */
function wp12a_idor_ask(User $user, string $door, array $ids, array $app): TestResponse
{
    // The limits have their own tests (BookingDoorsTest): here one login knocks sixty times in an hour.
    Cache::flush();
    [$method, $sent] = wp12a_idor_doors()[$door];
    $names = Route::getRoutes()->getByName($door)?->parameterNames() ?? [];
    $path = $door === 'app.bookings.voice-notes.show'
        ? URL::temporarySignedRoute($door, now()->addMinutes(5), ['file' => $ids['file']])
        : route($door, array_intersect_key($ids, array_flip($names)), false);
    if (str_starts_with($door, 'api.')) {
        $data = $sent($ids);

        return PeopleFixtures::api(strtoupper($method), $method === 'get' && $data !== [] ? $path.'?'.http_build_query($data) : $path, $method === 'get' ? [] : $data,
            [...$app, 'Idempotency-Key' => (string) Str::uuid(), 'If-Match' => 'W/"'.str_repeat('0', 32).'"']);
    }
    PeopleFixtures::web($user);

    return $method === 'get' ? PeopleFixtures::visit($path) : PeopleFixtures::form($method, $path, $sent($ids));
}

/** What the caller sees, without the ids that were asked and the number of the request. @param array<string, string> $ids @return list<mixed> */
function wp12a_idor_seen(TestResponse $answer, array $ids): array
{
    $plain = str_replace(array_values($ids), '<id>', (string) $answer->baseResponse->getContent());

    return [$answer->baseResponse->getStatusCode(), $answer->headers->get('ETag'), $answer->headers->get('Location'), preg_replace(['/"request_id":"[^"]*"/', '/signature=[0-9a-f]+/', '/expires=\d+/'], '', $plain)];
}

/** @return list<int> how many rows each table has that no picture of the bookings shows */
function wp12a_idor_rows(): array
{
    return array_map(fn (string $table): int => DB::table($table)->count(), ['danger_sign_checks', 'intake_forms', 'voice_notes', 'files', 'consent_records', 'access_logs', 'referrals']);
}

it('knows every door of the patient with an id in its address', function (): void {
    $found = [];
    foreach (Route::getRoutes() as $route) {
        $name = (string) $route->getName();
        if (str_starts_with($route->getActionName(), 'App\Modules\Booking\\') && preg_match('/^(admin|console|hw)\./', $name) !== 1
            && preg_match('/\{(person|booking|file|note|check|referral)\}/', $route->uri()) === 1) {
            $found[] = $name;
        }
    }
    // By hand in the table: the four doors of the app that name the person elsewhere, and the two of Payments that pay a booking.
    $listed = array_diff(array_keys(wp12a_idor_doors()), ['api.bookings.index', 'api.bookings.store', 'api.instant-queue.store', 'api.danger-checks.store', 'app.people.bookings.pay', 'api.bookings.pay']);

    expect(collect($found)->sort()->values()->all())->toBe(collect($listed)->sort()->values()->all());
});

it('opens every door to the person themself, so that a no below means the caller and not what was sent', function (): void {
    $app = PeopleFixtures::app($this->user);
    $closed = [];
    // What reads comes first; what writes is taken back, so that a cancel does not close the next door.
    foreach (collect(wp12a_idor_doors())->sortBy(fn (array $door): bool => $door[0] !== 'get')->keys() as $door) {
        DB::beginTransaction();
        $status = wp12a_idor_ask($this->user, $door, $this->ids, $app)->baseResponse->getStatusCode();
        DB::rollBack();
        $isNoPlaceInLine = preg_match('/^(app\.people\.bookings\.queue|api\.instant-queue\.(show|destroy))/', $door) === 1 && $status === 404;
        if (! $isNoPlaceInLine && (in_array($status, [401, 403, 404], true) || $status >= 500)) {
            $closed[$door] = $status;
        }
    }

    expect($closed)->toBe([]);
});

it('answers who has no right as if nothing were there, and writes nothing', function (Closure $who, array $open): void {
    /** @var User $caller */
    $caller = $who($this->person);
    $app = PeopleFixtures::app($caller);
    $unknown = array_map(fn (): string => (string) Str::uuid7(), $this->ids);
    $own = Person::query()->where('user_id', $caller->id)->value('id');
    $before = [MyBookingFixtures::picture(), wp12a_idor_rows()];
    $wrong = [];
    foreach (array_diff(array_keys(wp12a_idor_doors()), $open) as $door) {
        $real = wp12a_idor_seen(wp12a_idor_ask($caller, $door, $this->ids, $app), $this->ids);
        $none = wp12a_idor_seen(wp12a_idor_ask($caller, $door, $unknown, $app), $unknown);
        if ($real[0] !== 404 || $real !== $none) {
            $wrong[$door] = [$real[0], $none[0]];
        }
        // The booking of somebody else under the own person: both ids are asked together (decision 2).
        if (is_string($own) && str_starts_with($door, 'app.people.') && preg_match('/\{(booking|check|referral)\}/', (string) Route::getRoutes()->getByName($door)?->uri()) === 1) {
            $mixed = [...$this->ids, 'person' => $own];
            $empty = [...$unknown, 'person' => $own];
            $real = wp12a_idor_seen(wp12a_idor_ask($caller, $door, $mixed, $app), $mixed);
            if ($real[0] !== 404 || $real !== wp12a_idor_seen(wp12a_idor_ask($caller, $door, $empty, $app), $empty)) {
                $wrong["{$door} under the own person"] = $real[0];
            }
        }
    }

    expect($wrong)->toBe([])
        ->and([MyBookingFixtures::picture(), wp12a_idor_rows()])->toEqual($before);
})->with([
    'a stranger' => [fn (): User => BookingFixtures::signedUp()[0], []],
    'a caregiver whose access has ended' => [function (Person $person): User {
        $caregiver = BookingFixtures::caregiver($person, ['bookings', 'payments', 'consult_on_behalf']);
        DB::table('caregiver_links')->where('caregiver_user_id', $caregiver->id)->update(['status' => 'revoked', 'revoked_at' => now()]);
        DB::table('access_grants')->where('grantee_id', $caregiver->id)->update(['revoked_at' => now()]);
        app()->forgetScopedInstances();

        return $caregiver;
    }, []],
    'a caregiver without the bookings' => [fn (Person $person): User => BookingFixtures::caregiver($person, ['payments']), []],
    'a relative who was only shown the bookings' => [fn (Person $person): User => MyBookingFixtures::reader($person), [
        'app.people.bookings.index', 'app.people.bookings.show', 'api.bookings.index', 'api.bookings.show',
    ]],
]);

it('gives another doctor nothing of the booking in the app', function (): void {
    $other = User::query()->findOrFail(DB::table('doctors')->where('id', CalendarFixtures::doctor())->value('user_id'));
    $app = MyBookingFixtures::doctorApp($other);
    $unknown = array_map(fn (): string => (string) Str::uuid7(), $this->ids);
    $before = [MyBookingFixtures::picture(), wp12a_idor_rows()];
    foreach (array_filter(array_keys(wp12a_idor_doors()), fn (string $door): bool => str_starts_with($door, 'api.bookings.')) as $door) {
        $real = wp12a_idor_seen(wp12a_idor_ask($other, $door, $this->ids, $app), $this->ids);
        // The four doors a doctor may knock at say 404; the doors of the patient refuse the app of a doctor before any id is read.
        expect($real[0])->toBe(in_array($door, ['api.bookings.show', 'api.bookings.intake.show', 'api.bookings.voice-notes.show', 'api.bookings.voice-notes.sound'], true) ? 404 : 403, $door)
            ->and($real)->toBe(wp12a_idor_seen(wp12a_idor_ask($other, $door, $unknown, $app), $unknown), $door);
    }

    expect([MyBookingFixtures::picture(), wp12a_idor_rows()])->toEqual($before);
});
