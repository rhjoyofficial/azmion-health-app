<?php

declare(strict_types=1);

use App\Core\RuleSets\RuleSetKind;
use App\Models\User;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Booking\Actions\Assist\EndAssistSession;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\DangerSignCheck;
use App\Modules\Booking\Models\IntakeForm;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Support\AccessFixtures;
use Tests\Support\BesideFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\HelperFixtures;
use Tests\Support\IntakeFixtures;
use Tests\Support\PayFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RuleSetFixtures;
use Tests\Support\SettingsFixtures;

uses(RefreshDatabase::class);

/*
 * Booking for the patient beside a health worker (plan-WP-24 decisions 23 and 24, AD-65): the same steps and the same Actions as on the phone
 * of the patient, by the open session alone. The booking belongs to the login of the patient; the worker is named as the one who helped.
 */

beforeEach(function (): void {
    $this->beside = BesideFixtures::open();
});

it('shows who is helped and nothing else of them', function (): void {
    $props = $this->beside->visit()->assertOk()->json('props');

    expect(array_keys($props['patient']))->toBe(['name', 'age', 'sex'])->and($props['patient']['name'])->toBe($this->beside->person->display_name)
        ->and($props['bookings'])->toBe([])->and($props['bookUrl'])->toBe($this->beside->url('book'));
});

it('leaves nothing of the patient behind the back key once the help has ended', function (string $who): void {
    $start = function (): bool {
        $page = $this->withHeaders(SettingsFixtures::inertia())->get('/hw')->assertOk()->json();
        $this->flushHeaders();

        return $page['clearHistory'] ?? false;
    };
    $this->beside->visit()->assertOk();
    expect($start())->toBeFalse();

    if ($who === 'the worker') {
        $this->beside->send('end')->assertStatus(303);
    } else {
        // Nobody can reach the browser of the worker at that moment: the next page they ask for does it, and that one says "not found".
        app(EndAssistSession::class)->byPatient($this->beside->person->id, $this->beside->session->id);
        expect($this->beside->visit()->assertNotFound()->json('clearHistory'))->toBeTrue();

        return;
    }

    expect($start())->toBeTrue()->and($start())->toBeFalse();
})->with(['the worker', 'the patient']);

it('leads from the danger signs to a time, with addresses of this session alone', function (string $path): void {
    $this->beside->clear()->assertStatus(303)->assertRedirect($this->beside->url('book/doctors'));
    $answer = $this->beside->visit(str_replace('DOCTOR', $this->beside->doctor, $path))->assertOk();

    expect((string) json_encode($answer->json('props'), JSON_UNESCAPED_SLASHES))->toContain($this->beside->url())->not->toContain('/app/')->not->toContain($this->beside->person->id)
        ->and($answer->json('props.barName'))->toBe($this->beside->person->display_name);
})->with(['the questions' => 'book', 'the doctors' => 'book/doctors', 'the times' => 'book/doctors/DOCTOR', 'the emergency page' => 'emergency']);

it('stops at a danger sign, and the check is the word of the patient', function (): void {
    $this->beside->send('danger-checks', ['version' => RuleSetFixtures::currentActiveSet(RuleSetKind::DangerSigns), 'signs' => [RuleSetFixtures::activeEntryId(RuleSetKind::DangerSigns)]])
        ->assertStatus(303)->assertRedirect($this->beside->url('emergency'));

    expect(DangerSignCheck::query()->sole())->checked_by_user_id->toBe($this->beside->patient->id)->outcome->toBe('emergency_shown')
        // The back key asks the server, it does not show "the questions are answered" from before.
        ->and($this->beside->visit('emergency')->json('clearHistory'))->toBeTrue();
    $this->beside->send('bookings', $this->beside->order(['danger_check_id' => null]))->assertSessionHasErrors();
    expect(Booking::query()->count())->toBe(0);
});

it('books for the login of the patient and names the worker', function (): void {
    $booking = $this->beside->booked();
    $consult = DB::table('consults')->where('booking_id', $booking->id)->sole();
    $audit = DB::table('audit_logs')->where('action', 'booking.created')->sole();

    expect([$booking->booked_by_user_id, $booking->assisted_by_user_id, $consult->assisted_by_user_id])->toBe([$this->beside->patient->id, $this->beside->worker->id, $this->beside->worker->id])
        ->and([$audit->actor_user_id, $audit->actor_role, $audit->acting_for_person_id])->toBe([$this->beside->worker->id, 'HW', $this->beside->person->id])
        ->and($booking->consent_record_id ?? null)->toBeNull();
    $this->beside->visit("bookings/{$booking->id}")->assertOk();
    expect(array_column($this->beside->visit()->json('props.bookings'), 'url'))->toBe([$this->beside->url("bookings/{$booking->id}")]);
});

it('books a child for the login of the parent', function (): void {
    $beside = BesideFixtures::open(child: true);

    expect($beside->booked())->booked_by_user_id->toBe($beside->patient->id)->person_id->toBe($beside->person->id)->assisted_by_user_id->toBe($beside->worker->id);
});

it('tells patient and doctor who helped', function (): void {
    $booking = $this->beside->booked();
    PeopleFixtures::web($this->beside->patient);

    expect(PeopleFixtures::page("/app/people/{$this->beside->person->id}/bookings/{$booking->id}")[1]['booking']['helpedBy'])->toBe('Rina Helper');
});

it('opens nothing once the session is over, at the next click', function (string $method, string $path): void {
    $booking = $this->beside->booked();
    $path = str_replace(['BOOKING', 'DOCTOR'], [$booking->id, $this->beside->doctor], $path);
    $this->beside->over();

    ($method === 'get' ? $this->beside->visit($path) : $this->beside->send($path, $this->beside->order(), $method))->assertNotFound();
    expect(Booking::query()->count())->toBe(1);
})->with([
    'home' => ['get', ''], 'questions' => ['get', 'book'], 'doctors' => ['get', 'book/doctors'], 'times' => ['get', 'book/doctors/DOCTOR'], 'emergency' => ['get', 'emergency'],
    'answer' => ['post', 'danger-checks'], 'book' => ['post', 'bookings'], 'booking' => ['get', 'bookings/BOOKING'], 'form' => ['put', 'bookings/BOOKING/intake'],
    'code' => ['post', 'bookings/BOOKING/consent/code'], 'yes' => ['post', 'bookings/BOOKING/consent'], 'pay' => ['post', 'bookings/BOOKING/pay'],
]);

it('is shut to another worker, and after the hour', function (): void {
    $second = HelperFixtures::worker();
    test()->flushSession();
    AccessFixtures::signIn($second, stepUp: false);
    $this->beside->visit()->assertNotFound();

    test()->flushSession();
    AccessFixtures::signIn($this->beside->worker, stepUp: false);
    $this->beside->visit()->assertOk();
    $this->beside->clock->set('2027-01-15 10:00:01');
    test()->flushSession();
    AccessFixtures::signIn($this->beside->worker, stepUp: false);
    $this->beside->visit()->assertNotFound();
});

it('hides a booking that was made without help, in the list and behind its address', function (): void {
    $own = $this->beside->booked();
    DB::table('bookings')->where('id', $own->id)->update(['assisted_by_user_id' => null]);

    expect($this->beside->visit()->json('props.bookings'))->toBe([]);
    $this->beside->visit("bookings/{$own->id}")->assertNotFound();
    $this->beside->send("bookings/{$own->id}/intake", IntakeFixtures::sent(), 'put')->assertNotFound();
    $this->beside->send("bookings/{$own->id}/pay", ['use_wallet' => false, 'total' => BookingFixtures::FEE])->assertNotFound();
});

it('opens nothing of another patient, also of one the same worker has helped, behind any door with an id', function (): void {
    $this->beside->booked();
    [$other, $person] = BookingFixtures::signedUp();
    HelperFixtures::session($this->beside->worker, $person);
    $theirs = PayFixtures::booked($other, $person->id, BookingFixtures::slot($this->beside->doctor, '2027-01-18 09:00'));
    $payment = PayFixtures::start($other, $theirs->id)->paymentId;
    DB::table('bookings')->where('id', $theirs->id)->update(['assisted_by_user_id' => $this->beside->worker->id]);
    $check = DangerSignCheck::factory()->create(['person_id' => $person->id, 'checked_by_user_id' => $other->id, 'rule_set_id' => RuleSetFixtures::currentActiveSet(RuleSetKind::DangerSigns),
        'outcome' => 'emergency_shown', 'emergency_shown_at' => now(), 'continued_to' => null])->id;
    // What a good caller sends, so that a no is about the thing and not about the words.
    $sent = ['bookings.pay' => ['use_wallet' => false, 'total' => BookingFixtures::FEE], 'bookings.intake' => IntakeFixtures::sent(), 'bookings.consent' => ['code' => '123456'],
        'bookings.consent.code' => ['version' => 1, 'shown_locale' => 'en', 'locale' => 'en'], 'danger-checks.left' => ['to' => 'left']];
    $asked = [];
    $open = [];

    foreach (Route::getRoutes() as $route) {
        $name = str_replace('hw.sessions.', '', (string) $route->getName());
        // The doors of a call have the same walk in CallIdorTest; a doctor is nobody's secret.
        if (! str_starts_with((string) $route->getName(), 'hw.sessions.') || str_starts_with($name, 'call.') || preg_match('/\{(booking|payment|check)\}/', $route->uri()) !== 1) {
            continue;
        }
        $path = str_replace(['hw/sessions/{session}/', '{booking}', '{payment}', '{check}'], ['', $theirs->id, $payment, $check], $route->uri());
        $method = strtolower($route->methods()[0]);
        $status = ($method === 'get' ? $this->beside->visit($path) : $this->beside->send($path, $sent[$name], $method))->baseResponse->getStatusCode();
        $asked[] = $name;
        if ($status !== 404) {
            $open[$name] = $status;
        }
    }

    expect($open)->toBe([])->and(count($asked))->toBeGreaterThanOrEqual(8)
        ->and(DB::table('intake_forms')->where('booking_id', $theirs->id)->count())->toBe(0)->and(DB::table('payments')->count())->toBe(1);
});

it('refuses the worker as the doctor of the consult, whichever login they use', function (): void {
    PayFixtures::samePhone(User::query()->findOrFail(DB::table('doctors')->where('id', $this->beside->doctor)->value('user_id')), $this->beside->worker);

    $this->beside->send('bookings', $this->beside->order())->assertSessionHasErrors();
    expect(Booking::query()->count())->toBe(0);
});

it('writes the form for the patient and never reads it back', function (): void {
    $booking = $this->beside->booked();
    expect($this->beside->visit("bookings/{$booking->id}")->json('props.form'))->not->toBeNull();
    $this->beside->send("bookings/{$booking->id}/intake", IntakeFixtures::sent(), 'put')->assertStatus(303)->assertSessionHasNoErrors();

    $page = $this->beside->visit("bookings/{$booking->id}")->assertOk();
    expect(IntakeForm::query()->sole()->submitted_by)->toBe($this->beside->patient->id)
        ->and($page->json('props.form'))->toBeNull()->and($page->json('props.isFormWritten'))->toBeTrue()
        ->and((string) json_encode($page->json('props'), JSON_UNESCAPED_UNICODE))->not->toContain(IntakeFixtures::PROBLEM);
    $this->beside->send("bookings/{$booking->id}/intake", IntakeFixtures::sent(['problem' => 'something else']), 'put')->assertSessionHasErrors();
    expect(IntakeFixtures::stored($booking))->toMatchArray(['problem' => IntakeFixtures::PROBLEM]);
});

it('still opens only bookings, payments and the name', function (): void {
    $this->beside->booked();
    $open = array_values(array_filter(Scope::cases(), fn (Scope $scope): bool => HelperFixtures::basis($this->beside->worker, $this->beside->person, $scope) !== null));

    expect(array_map(fn (Scope $scope): string => $scope->value, $open))->toEqualCanonicalizing(['profile', 'bookings', 'payments']);
});
