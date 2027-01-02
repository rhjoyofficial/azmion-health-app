<?php

declare(strict_types=1);

use App\Core\Time\Clock;
use App\Core\Ui\HomeAsk;
use App\Core\Ui\HomePart;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Models\PrivacyRule;
use App\Modules\Booking\Contracts\CallDoor;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\IntakeForm;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Payments\Models\PatientDue;
use App\Modules\Prescriptions\Models\FollowUpPlan;
use App\Modules\Prescriptions\Models\Prescription;
use Database\Seeders\Accounts\ConsentDocumentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Tests\Support\AccountsFlowsFixtures;
use Tests\Support\AuthPagesContract;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\CallScene;
use Tests\Support\FlowsFixtures;
use Tests\Support\NoticeFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\QueueFixtures;
use Tests\Support\ReferralFixtures;
use Tests\Support\RosterFixtures;
use Tests\Support\RxFixtures;
use Tests\Support\ServiceFixtures;
use Tests\Support\SettingsFixtures;

uses(RefreshDatabase::class);

/*
 * The first page of a patient after the sign-in (PA-15, WP-26): what is on now or next, a doctor now or later, what waits for the person,
 * and the ways on. Each part is asked with the rights of the login for the person who is picked; a part that fails takes nothing with it.
 */

beforeEach(function (): void {
    $this->withoutVite();
});

/** @return array<string, mixed> the props of the home page of this login, with this person picked */
function w26hHome(User $user, ?Person $picked = null, array $headers = []): array
{
    app('auth')->forgetGuards();
    app()->forgetScopedInstances();
    test()->flushHeaders()->actingAs($user)->withSession(FlowsFixtures::webSession($user, Surface::PatientWeb));
    if ($picked !== null) {
        test()->post("/app/people/{$picked->id}/pick")->assertRedirect();
        app()->forgetScopedInstances();
    }

    return test()->get('/app', [...SettingsFixtures::inertia(), ...$headers])->assertOk()->json('props');
}

/** @return list<string> what waits, by its key */
function w26hKeys(array $home): array
{
    return array_column($home['waits']['data'] ?? [], 'key');
}

/** @return array<string, string> what the page sends when it asks again for some of its parts */
function w26hAgain(string $parts): array
{
    return ['X-Inertia-Partial-Component' => 'patient/home', 'X-Inertia-Partial-Data' => $parts];
}

/** A difference in the fee of this consult that is still to be paid. */
function w26hDue(Booking $booking, int $taka = 300): void
{
    PatientDue::factory()->create(['person_id' => $booking->person_id, 'payer_user_id' => $booking->booked_by_user_id, 'booking_id' => $booking->id, 'amount_taka' => $taka]);
}

/** @return array{0: User, 1: Person} */
function w26hWorld(): array
{
    FlowsFixtures::boot();
    BookingFixtures::shop();

    return BookingFixtures::signedUp();
}

// ---------------------------------------------------------------------------------------------- the empty page

it('shows a new patient the way to help, to a doctor and to what the app can do, and nothing that waits but the profile', function (): void {
    [$user, $person] = w26hWorld();
    DB::table('persons')->where('id', $person->id)->update(['upazila_id' => null]);
    $home = w26hHome($user);

    expect($home['emergencyUrl'])->toBe("/app/people/{$person->id}/emergency")
        ->and($home['next'])->toBe(['isRead' => true, 'data' => null])
        ->and($home['doctor'])->toBe(['isRead' => true, 'data' => ['now' => null, 'bookUrl' => "/app/people/{$person->id}/book", 'isNew' => true]])
        ->and(w26hKeys($home))->toBe(['profile'])
        ->and($home['waits']['data'][0]['url'])->toBe('/app/account')
        ->and($home['ways']['isRead'])->toBeTrue()
        ->and($home['ways']['data'])->toMatchArray(['records' => "/app/people/{$person->id}/vault", 'prescriptions' => "/app/people/{$person->id}/prescriptions", 'family' => '/app/family', 'support' => '/app/support']);
});

it('says nothing of a profile that is complete', function (): void {
    [$user] = w26hWorld();

    expect(w26hHome($user)['waits'])->toBe(['isRead' => true, 'data' => []]);
});

it('stands for a login without a person of its own: the way to help, and no part that needs a person', function (): void {
    FlowsFixtures::boot();
    $home = w26hHome(FlowsFixtures::login(['PAT']));

    expect($home['picker'])->toBeNull()
        ->and($home['emergencyUrl'])->toBe('/bn/emergency')
        ->and($home['next']['data'])->toBeNull()->and($home['doctor']['data'])->toBeNull()
        ->and($home['ways']['data'])->not->toHaveKey('records');
});

// ---------------------------------------------------------------------------------------------- what is on now or next

it('shows the next consults soonest first, three at most, each with the doctor, the time and its page', function (): void {
    [$user, $person] = w26hWorld();
    $doctor = CalendarFixtures::doctor();
    $times = ['2027-01-19 10:00', '2027-01-17 10:00', '2027-01-18 10:00', '2027-01-20 10:00'];
    $all = array_map(fn (string $at) => OfficeFixtures::confirmed($user, $person->id, $doctor, $at), $times);
    $next = w26hHome($user)['next']['data'];

    expect(array_column($next['coming'], 'url'))->toBe(array_map(fn (int $i): string => "/app/people/{$person->id}/bookings/{$all[$i]->id}", [1, 2, 0]))
        ->and($next)->toMatchArray(['running' => null, 'hasMore' => true, 'listUrl' => "/app/people/{$person->id}/bookings", 'watch' => null])
        ->and($next['coming'][0])->toMatchArray(['state' => 'coming', 'startsAt' => '2027-01-17T04:00:00Z', 'endsAt' => '2027-01-17T04:30:00Z', 'mode' => 'video', 'until' => null, 'needsForm' => true, 'callUrl' => null])
        ->and($next['coming'][0]['doctor'])->toContain(DB::table('doctors')->where('id', $doctor)->value('full_name'))
        ->and(w26hHome($user)['doctor']['data']['isNew'])->toBeFalse();
});

it('says what a consult still needs: the payment until when, and the form until it is filled', function (): void {
    [$user, $person] = w26hWorld();
    $doctor = CalendarFixtures::doctor();
    $paid = OfficeFixtures::confirmed($user, $person->id, $doctor, '2027-01-17 10:00');
    app()->forgetScopedInstances();
    $held = BookingFixtures::held($user, $person->id, BookingFixtures::slot($doctor, '2027-01-18 10:00'));
    [$first, $second] = w26hHome($user)['next']['data']['coming'];
    IntakeForm::factory()->create(['booking_id' => $paid->id, 'submitted_by' => $user->id]);

    expect([$first['state'], $first['needsForm']])->toBe(['coming', true])
        ->and([$second['state'], $second['until']])->toBe(['unpaid', $held->pay_by->toIso8601ZuluString()])
        ->and(w26hHome($user)['next']['data']['coming'][0]['needsForm'])->toBeFalse();
});

it('lets nobody pay a time that ran out: it is gone from the page before the clean-up', function (): void {
    [$user, $person] = w26hWorld();
    $held = BookingFixtures::held($user, $person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-18 10:00'));
    app(Clock::class)->set($held->pay_by->addSecond());

    expect(w26hHome($user)['next'])->toBe(['isRead' => true, 'data' => null]);
});

it('shows the way into the call from the minute it opens, and asks again on that day', function (): void {
    $scene = CallScene::booked();
    app(Clock::class)->set(CalendarFixtures::at('2027-01-15 12:30'));
    $coming = w26hHome($scene->patient)['next']['data'];
    app(Clock::class)->set(CalendarFixtures::at('2027-01-15 12:50'));
    $open = w26hHome($scene->patient)['next']['data'];

    expect([$coming['watch'], $coming['coming'][0]['callUrl'], $coming['coming'][0]['state'], $coming['coming'][0]['day']])->toBe(['day', null, 'coming', 'today'])
        ->and([$open['watch'], $open['coming'][0]['state']])->toBe(['now', 'open'])
        ->and($open['coming'][0]['callUrl'])->toBe("/app/people/{$scene->person->id}/consults/{$scene->consultId}/call");
});

it('says that the doctor cannot come, and has no way into that call', function (): void {
    [$user, $person] = w26hWorld();
    $booking = OfficeFixtures::confirmed($user, $person->id, CalendarFixtures::doctor(), '2027-01-17 10:00');
    OfficeFixtures::leave($booking);

    expect(w26hHome($user)['next']['data']['coming'][0])->toMatchArray(['state' => 'doctor_out', 'callUrl' => null, 'needsForm' => false]);
});

it('shows the place in the line of "a doctor now", the doctor who said yes, and no second way to buy one', function (): void {
    QueueFixtures::boot();
    $doctor = RosterFixtures::doctor();
    $shift = QueueFixtures::shift($doctor);
    QueueFixtures::price();
    [$user, $person] = BookingFixtures::signedUp();
    $booking = QueueFixtures::unpaid($user, $person);
    $unpaid = w26hHome($user);
    app()->forgetScopedInstances();
    QueueFixtures::paid($booking);
    $waiting = w26hHome($user);
    QueueFixtures::tick();
    QueueFixtures::taken($booking, $doctor);
    $taken = w26hHome($user)['next']['data'];
    $page = "/app/people/{$person->id}/bookings/{$booking->id}";

    expect($shift->id)->toBeString()
        ->and($unpaid['next']['data']['running'])->toMatchArray(['state' => 'unpaid', 'url' => $page, 'until' => $booking->pay_by->toIso8601ZuluString(), 'callUrl' => null])
        ->and($waiting['next']['data']['running'])->toMatchArray(['bookingId' => $booking->id, 'state' => 'waiting', 'url' => "{$page}/queue", 'ahead' => 0])
        ->and($waiting['next']['data']['running']['waitMinutes'])->toBeInt()
        ->and($waiting['next']['data']['watch'])->toBe('now')
        ->and($waiting['doctor']['data']['now'])->toBeNull()
        ->and($taken['running'])->toMatchArray(['state' => 'assigned', 'url' => "{$page}/queue"]);
});

// ---------------------------------------------------------------------------------------------- a doctor now

it('tells the truth about "a doctor now": here, nobody free, or when the next duty begins', function (): void {
    QueueFixtures::boot();
    BookingFixtures::shop();
    $doctor = RosterFixtures::doctor();
    $shift = QueueFixtures::shift($doctor);
    [$user, $person] = BookingFixtures::signedUp();
    $notSold = w26hHome($user)['doctor']['data']['now'];
    QueueFixtures::price();
    $here = w26hHome($user)['doctor']['data']['now'];
    QueueFixtures::seats($shift, 'away');
    $away = w26hHome($user)['doctor']['data']['now'];
    app(Clock::class)->set(CalendarFixtures::at('2027-01-15 18:00'));
    RosterFixtures::live(RosterFixtures::doctor(['SUP'], 'Second Leader'), [$doctor], '2027-01-16 09:00', '2027-01-16 12:00');
    $closed = w26hHome($user)['doctor']['data']['now'];

    expect($notSold)->toBeNull()
        ->and($here)->toMatchArray(['state' => 'open', 'opensAt' => null, 'url' => "/app/people/{$person->id}/instant"])->and($here['waitMinutes'])->toBeInt()
        ->and([$away['state'], $away['waitMinutes']])->toBe(['no_doctor', null])
        ->and([$closed['state'], $closed['opensAt']])->toBe(['closed', '2027-01-16T03:00:00Z']);
});

// ---------------------------------------------------------------------------------------------- what waits

it('puts what waits in one list: money, a doctor who asks for another doctor, and the newest unread notices by their title', function (): void {
    [$user, $person] = w26hWorld();
    DB::table('persons')->where('id', $person->id)->update(['upazila_id' => null]);
    $doctor = CalendarFixtures::doctor();
    $consult = ReferralFixtures::over($user, $person, $doctor);
    ReferralFixtures::waits($consult, CalendarFixtures::doctor());
    $over = Booking::query()->where('person_id', $person->id)->firstOrFail();
    w26hDue($over);
    w26hDue($over, 250);
    foreach (range(1, 5) as $n) {
        NoticeFixtures::row($user, 'security.pin_changed', ['title' => "News {$n}", 'body' => 'Secret words of the notice']);
    }
    NoticeFixtures::row($user, 'security.pin_changed', ['title' => 'Read already', 'read' => '2027-01-15 05:00:00+00']);
    $home = w26hHome($user);
    $lines = collect($home['waits']['data']);

    expect(w26hKeys($home))->toBe(['dues', 'referrals', 'notice', 'notice', 'notice', 'profile'])
        ->and($lines->firstWhere('key', 'dues'))->toMatchArray(['count' => 2, 'taka' => 550, 'url' => "/app/people/{$person->id}/dues"])
        ->and($lines->firstWhere('key', 'referrals'))->toMatchArray(['count' => 1, 'url' => "/app/people/{$person->id}/referrals"])
        ->and($lines->where('key', 'notice')->pluck('title')->all())->toBe(['News 5', 'News 4', 'News 3'])
        ->and($lines->where('key', 'notice')->pluck('url')->unique()->all())->toBe(['/app/notices'])
        ->and(json_encode($home))->not->toContain('Secret words of the notice');
});

it('reminds of the next visit a doctor asked for, from a week before it, until it is booked', function (): void {
    RxFixtures::bootWithRoles();
    (new ConsentDocumentSeeder)->run();
    [$user, $person] = BookingFixtures::signedUp();
    $paper = RxFixtures::signedFor($person->id, 'paracetamol');
    // The fixture gives the consult of the paper a time that is still to come; it is not the next visit.
    Booking::query()->where('person_id', $person->id)->update(['status' => 'expired']);
    $plan = fn (string $day) => FollowUpPlan::query()->updateOrCreate(['version_id' => $paper->current_version_id], ['due_on' => $day, 'mode' => 'video', 'status' => 'planned']);
    $today = now()->setTimezone('Asia/Dhaka');
    $plan($today->addDays(8)->toDateString());
    $early = w26hKeys(w26hHome($user));
    $plan($today->addDays(7)->toDateString());
    $line = collect(w26hHome($user)['waits']['data'])->firstWhere('key', 'follow_up');
    Prescription::query()->whereKey($paper->id)->update(['status' => 'cancelled']);
    $cancelled = w26hKeys(w26hHome($user));
    Prescription::query()->whereKey($paper->id)->update(['status' => 'signed']);
    OfficeFixtures::row($person->id, $user->id, $paper->doctor_id, 'confirmed', $today->addDays(6)->format('Y-m-d').' 10:00');

    expect($early)->not->toContain('follow_up')
        ->and($line)->toMatchArray(['at' => $today->addDays(7)->toDateString(), 'url' => "/app/people/{$person->id}/book?doctor={$paper->doctor_id}", 'title' => null])
        ->and($cancelled)->not->toContain('follow_up')
        ->and(w26hKeys(w26hHome($user)))->not->toContain('follow_up');
});

// ---------------------------------------------------------------------------------------------- who sees what

it('shows a manager of the family the child that is picked, and nothing of their own on that page', function (): void {
    [$user, $person] = w26hWorld();
    $child = BookingFixtures::child($person);
    PeopleFixtures::sync($person);
    $doctor = CalendarFixtures::doctor();
    w26hDue(OfficeFixtures::confirmed($user, $person->id, $doctor, '2027-01-16 10:00'));
    $his = OfficeFixtures::confirmed($user, $child->id, $doctor, '2027-01-17 10:00');
    $before = DB::table('access_logs')->count();
    $home = w26hHome($user, $child);

    expect($home['picker']['currentId'])->toBe($child->id)
        ->and($home['emergencyUrl'])->toBe("/app/people/{$child->id}/emergency")
        ->and(array_column($home['next']['data']['coming'], 'url'))->toBe(["/app/people/{$child->id}/bookings/{$his->id}"])
        ->and($home['doctor']['data']['bookUrl'])->toBe("/app/people/{$child->id}/book")
        ->and(w26hKeys($home))->not->toContain('dues')
        ->and($home['ways']['data']['records'])->toBe("/app/people/{$child->id}/vault")
        // Whoever reads the consults of somebody else leaves a line for each; a page that only asks again leaves none.
        ->and(DB::table('access_logs')->count())->toBe($before + 1);
    w26hHome($user, headers: w26hAgain('next,doctor'));
    expect(DB::table('access_logs')->count())->toBe($before + 1);
});

it('shows a caregiver only what the link gave them', function (array $scopes, array $sees): void {
    [$user, $person] = w26hWorld();
    w26hDue(OfficeFixtures::confirmed($user, $person->id, CalendarFixtures::doctor(), '2027-01-17 10:00'));
    $carer = BookingFixtures::caregiver($person, $scopes);
    $home = w26hHome($carer, $person);

    expect([
        'emergency' => $home['emergencyUrl'],
        'next' => count($home['next']['data']['coming'] ?? []),
        'book' => $home['doctor']['data'] !== null,
        'waits' => array_values(array_diff(w26hKeys($home), ['notice'])),
        'ways' => array_values(array_intersect(['records', 'prescriptions', 'helper', 'orders'], array_keys($home['ways']['data']))),
    ])->toBe([...$sees, 'emergency' => $sees['next'] === 0 ? '/bn/emergency' : "/app/people/{$person->id}/emergency"]);
})->with([
    'the profile alone' => [['profile'], ['emergency' => '', 'next' => 0, 'book' => false, 'waits' => [], 'ways' => []]],
    'bookings' => [['profile', 'bookings'], ['emergency' => '', 'next' => 1, 'book' => true, 'waits' => [], 'ways' => ['orders']]],
    'money' => [['profile', 'payments'], ['emergency' => '', 'next' => 0, 'book' => false, 'waits' => ['dues'], 'ways' => []]],
    'papers' => [['profile', 'prescriptions'], ['emergency' => '', 'next' => 0, 'book' => false, 'waits' => [], 'ways' => ['prescriptions']]],
    'the whole vault' => [['profile', 'vault_all'], ['emergency' => '', 'next' => 0, 'book' => false, 'waits' => [], 'ways' => ['records']]],
]);

it('shows nothing of a person whose link was taken back: the page is the own one again', function (): void {
    [$user, $person] = w26hWorld();
    OfficeFixtures::confirmed($user, $person->id, CalendarFixtures::doctor(), '2027-01-17 10:00');
    $carer = BookingFixtures::caregiver($person, ['profile', 'bookings']);
    w26hHome($carer, $person);
    DB::table('access_grants')->where('grantee_id', $carer->id)->update(['revoked_at' => now()]);
    DB::table('caregiver_links')->where('caregiver_user_id', $carer->id)->update(['status' => 'revoked', 'revoked_at' => now()]);
    app()->forgetScopedInstances();
    $home = $this->get('/app', SettingsFixtures::inertia())->assertOk()->json('props');

    expect($home['picker']['currentId'])->not->toBe($person->id)->and($home['next']['data'])->toBeNull();
});

it('hides a consult that the person hid from this caregiver', function (): void {
    $scene = CallScene::booked();
    $carer = BookingFixtures::caregiver($scene->person, ['profile', 'bookings']);
    $seen = w26hHome($carer, $scene->person)['next']['data'];
    PrivacyRule::factory()->create(['person_id' => $scene->person->id, 'item_type' => 'consult', 'item_id' => $scene->consultId, 'hidden_from_user_id' => $carer->id]);

    expect($seen['coming'])->toHaveCount(1)->and(w26hHome($carer, $scene->person)['next'])->toBe(['isRead' => true, 'data' => null]);
});

it('has a way into the call for a caregiver only with the right to join calls, and never says that they can', function (): void {
    $scene = CallScene::booked();
    // The scene ends when the door opens; the right of a caregiver counts from the moment it is given.
    app(Clock::class)->set(CalendarFixtures::at('2027-01-15 12:30'));
    $joins = BookingFixtures::caregiver($scene->person, ['profile', 'bookings', 'consults']);
    $books = BookingFixtures::caregiver($scene->person, ['profile', 'bookings']);
    $row = fn (User $carer): array => w26hHome($carer, $scene->person)['next']['data']['coming'][0];
    $before = [$row($joins)['opensAt'], $row($books)['opensAt']];
    app(Clock::class)->set(CalendarFixtures::at('2027-01-15 12:50'));

    expect($before)->toBe(['2027-01-15T06:50:00Z', null])
        ->and($row($joins))->toMatchArray(['state' => 'open', 'callUrl' => "/app/people/{$scene->person->id}/consults/{$scene->consultId}/call", 'callClosed' => null])
        ->and($row($books))->toMatchArray(['state' => 'coming', 'callUrl' => null, 'callClosed' => __('booking_errors.call_not_yours')]);
});

it('has the same way into the call of "a doctor now"', function (): void {
    $scene = CallScene::fromTheLine();
    $books = BookingFixtures::caregiver($scene->person, ['profile', 'bookings']);

    expect(w26hHome($scene->patient)['next']['data']['running'])->toMatchArray(['state' => 'assigned', 'callUrl' => "/app/people/{$scene->person->id}/consults/{$scene->consultId}/call", 'callClosed' => null])
        ->and(w26hHome($books, $scene->person)['next']['data']['running'])->toMatchArray(['state' => 'assigned', 'callUrl' => null, 'callClosed' => __('booking_errors.call_not_yours')]);
});

it('writes the access log for a question that says it only asks again: what a browser sends decides nothing', function (): void {
    [$user, $person] = w26hWorld();
    $child = BookingFixtures::child($person);
    PeopleFixtures::sync($person);
    $doctor = CalendarFixtures::doctor();
    $first = OfficeFixtures::confirmed($user, $child->id, $doctor, '2027-01-17 10:00');
    $reads = fn (): array => DB::table('access_logs')->where('person_id', $child->id)->orderBy('id')->pluck('subject_id')->all();
    $ask = fn () => w26hHome($user, $child, w26hAgain('next'));
    DB::table('access_logs')->delete();

    $ask();
    expect($reads())->toBe([$first->id]);
    $ask();
    w26hHome($user, $child);
    expect($reads())->toBe([$first->id]);

    // A consult that is new on the page gets its own line, and the one that stood there gets none.
    $second = OfficeFixtures::confirmed($user, $child->id, $doctor, '2027-01-18 10:00');
    $ask();
    expect($reads())->toBe([$first->id, $second->id]);

    // A page that stands open for hours is read again.
    app(Clock::class)->set(app(Clock::class)->now()->addMinutes(61));
    $ask();
    expect($reads())->toHaveCount(4);

    // Another login is another reader, and so is the same one after signing in again.
    $this->flushSession();
    $ask();
    expect($reads())->toHaveCount(6);
});

it('writes the access log for the paper of a next visit by the same rule', function (): void {
    RxFixtures::bootWithRoles();
    (new ConsentDocumentSeeder)->run();
    [$user, $person] = BookingFixtures::signedUp();
    $child = BookingFixtures::child($person);
    PeopleFixtures::sync($person);
    $paper = RxFixtures::signedFor($child->id, 'paracetamol');
    Booking::query()->where('person_id', $child->id)->update(['status' => 'expired']);
    FollowUpPlan::query()->updateOrCreate(['version_id' => $paper->current_version_id], ['due_on' => now()->setTimezone('Asia/Dhaka')->addDays(3)->toDateString(), 'mode' => 'video', 'status' => 'planned']);
    $reads = fn (): int => DB::table('access_logs')->where('person_id', $child->id)->where('subject_id', $paper->id)->count();
    $before = $reads();

    expect(w26hKeys(w26hHome($user, $child, w26hAgain('waits'))))->toContain('follow_up')->and($reads())->toBe($before + 1);
    w26hHome($user, $child, w26hAgain('waits'));
    expect($reads())->toBe($before + 1);
});

it('still marks a child whose consent is due in the list of people', function (): void {
    [$user, $person] = w26hWorld();
    $child = BookingFixtures::child($person);
    PeopleFixtures::sync($person);
    AccountsFlowsFixtures::publishNewVersion();
    $user->forceFill(['consent_check_due' => false])->save();
    $row = collect(w26hHome($user, $child)['picker']['people'])->firstWhere('personId', $child->id);

    expect($row)->toMatchArray(['consentNeeded' => true, 'consentUrl' => "/app/people/{$child->id}/consents/renew"]);
});

// ---------------------------------------------------------------------------------------------- what is switched off

it('has no way to what is switched off', function (): void {
    [$user] = w26hWorld();
    ServiceFixtures::setting('videos.enabled', true);
    $on = w26hHome($user)['ways']['data'];
    ServiceFixtures::setting('videos.enabled', false);
    ServiceFixtures::setting('services.enabled_kinds', []);
    $off = w26hHome($user)['ways']['data'];

    expect($on)->toHaveKeys(['videos', 'orders'])->and(array_intersect(['videos', 'orders'], array_keys($off)))->toBe([]);
});

// ---------------------------------------------------------------------------------------------- what fails, and what it costs

it('keeps the page when one part fails: that part says so and the others stand', function (): void {
    $scene = CallScene::booked();
    [$user, $person] = [$scene->patient, $scene->person];
    DB::table('notifications')->delete();
    NoticeFixtures::row($user);
    Exceptions::fake();
    $this->app->bind(CallDoor::class, fn (): CallDoor => new class implements CallDoor
    {
        public function forPatient(User $viewer, string $bookingId, string $personId): ?string
        {
            throw new RuntimeException('no call today');
        }

        public function isOpen(string $bookingId): bool
        {
            return false;
        }

        public function forDoctor(User $doctor, string $bookingId): ?string
        {
            return null;
        }

        public function recordingForPatient(User $viewer, string $bookingId, string $personId): ?string
        {
            return null;
        }

        public function recordingForDoctor(User $doctor, string $bookingId): ?string
        {
            return null;
        }
    });
    $this->app->bind('w26h.broken', fn (): HomePart => new class implements HomePart
    {
        public function for(HomeAsk $ask): array
        {
            return [HomePart::WAITS => fn (): array => DB::select('select 1/0'), HomePart::WAYS => fn (): array => throw new RuntimeException('no ways')];
        }
    });
    $this->app->tag('w26h.broken', HomePart::TAG);
    $home = w26hHome($user);

    expect($home['next'])->toBe(['isRead' => false, 'data' => null])
        ->and($home['doctor']['isRead'])->toBeTrue()
        ->and($home['waits']['isRead'])->toBeFalse()->and(w26hKeys($home))->toBe(['notice'])
        ->and($home['ways']['isRead'])->toBeFalse()->and($home['ways']['data'])->toHaveKey('family')
        ->and($home['emergencyUrl'])->toBe("/app/people/{$person->id}/emergency");
    Exceptions::assertReportedCount(3);
});

it('asks the database no more for a full page than for an empty one with the same parts', function (): void {
    [$user, $person] = w26hWorld();
    $doctor = CalendarFixtures::doctor();
    OfficeFixtures::confirmed($user, $person->id, $doctor, '2027-01-17 10:00');
    // Settings come from the cache; only inside the transaction of a test they are read from the table.
    $asked = function (array $headers = []) use ($user): int {
        w26hHome($user);
        app()->forgetScopedInstances();
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->get('/app', [...SettingsFixtures::inertia(), ...$headers])->assertOk();
        $log = array_values(array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $sql): bool => ! str_starts_with($sql, 'SET LOCAL') && ! str_contains($sql, 'from "setting_definitions"')));
        DB::disableQueryLog();

        return count($log);
    };
    $one = $asked();
    foreach (range(18, 27) as $day) {
        w26hDue(OfficeFixtures::confirmed($user, $person->id, $doctor, "2027-01-{$day} 10:00"));
    }
    NoticeFixtures::many($user, 50);

    expect($asked())->toBe($one)
        ->and($one)->toBeLessThanOrEqual(34)
        ->and($asked(w26hAgain('next,doctor')))->toBeLessThanOrEqual(20);
});

it('matches what the page reads', function (): void {
    [$user, $person] = w26hWorld();
    w26hDue(OfficeFixtures::confirmed($user, $person->id, CalendarFixtures::doctor(), '2027-01-17 10:00'));
    $props = array_intersect_key(w26hHome($user), array_flip(['emergencyUrl', 'next', 'doctor', 'waits', 'ways', 'picker']));

    expect(AuthPagesContract::mismatches('PatientHomePageProps', $props))->toBe([]);
});
