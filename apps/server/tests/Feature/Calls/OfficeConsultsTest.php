<?php

declare(strict_types=1);

use App\Core\Database\Partitions;
use App\Models\User;
use App\Modules\Booking\Contracts\CallPresence;
use App\Modules\Booking\Contracts\Presence;
use App\Modules\Booking\Models\Booking;
use App\Modules\Calls\Models\CallDrop;
use App\Modules\Calls\Models\CallQualityStat;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Models\Consult;
use App\Modules\Doctors\Models\Slot;
use App\Modules\Foundation\SignIn\Surface;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\CallScene;
use Tests\Support\OfficeFixtures;
use Tests\Support\PagesContract;

uses(RefreshDatabase::class);

/*
 * plan-WP-16, routes of the office: the consults of a day, one of them with the numbers of its line, what waits for an answer (decision
 * 11), and the answer itself ("Every end", row 19). No page names the patient or an illness.
 */

const OFFICE16_REASON = 'We called the patient, there was no sound.';

beforeEach(function (): void {
    $this->scene = CallScene::booked();
    $this->office = OfficeFixtures::office();
});

function office16_contract(): PagesContract
{
    return new PagesContract(['types/consults-office-pages.d.ts', 'types/calls-pages.d.ts']);
}

/** The page without what the whole site shares, and no mismatch with its contract. @return array<string, mixed> */
function office16_props(User $user, string $url): array
{
    OfficeFixtures::signIn($user);
    $page = json_decode((string) json_encode(OfficeFixtures::visit($url)->assertOk()->viewData('page')), true);
    $contract = office16_contract();
    $type = $contract->membersOf('OfficeConsultComponents')[$page['component']][1];
    $props = array_intersect_key($page['props'], $contract->membersOf($type));
    expect($contract->mismatches($type, $props))->toBe([]);

    return $props;
}

/** @param  array<string, mixed>  $body */
function office16_answer(User $user, string $consultId, array $body = [], ?string $key = null): TestResponse
{
    app()->forgetScopedInstances();
    OfficeFixtures::signIn($user);

    return test()->flushHeaders()->postJson("/admin/consults/{$consultId}/enough", ['is_enough' => false, 'reason' => OFFICE16_REASON, ...$body], ['Idempotency-Key' => $key ?? (string) Str::uuid()]);
}

/** The doctor was lost in the call and nobody answered: the office decides. */
function office16_ended(CallScene $scene): void
{
    $scene->talking(60);
    $scene->drop($scene->doctorLogin);
    $scene->run(17 * 60);
}

/** Our own look was blind: of no call can anybody say who was there. */
function office16_nobodyKnows(): void
{
    app()->instance(CallPresence::class, new class implements CallPresence
    {
        public function of(string $bookingId): Presence
        {
            return Presence::Unknown;
        }
    });
}

it('lists the consults of the day with their state and their breaks, and names no patient', function (): void {
    office16_ended($this->scene);
    $props = office16_props($this->office, '/admin/consults');
    $row = $props['consults']['data'][0];

    expect($props['consults']['data'])->toHaveCount(1)
        ->and([$row['number'], $row['doctorName'], $row['status'], $row['breaks'], $row['waitsForOffice'], $row['url']])
        ->toBe([$this->scene->bookingRow()->number, 'Dr. Farhana Haque', 'ended', 1, true, "/admin/consults/{$this->scene->consultId}/call"])
        ->and($props['waitingUrl'])->toBe('/admin/consults/waiting')
        ->and((string) json_encode($props))->not->toContain('Rahima')
        ->and(office16_props($this->office, '/admin/consults?filter[day]=2027-01-20')['consults']['data'])->toBe([]);
});

it('shows one consult: its rooms, its people by role, the breaks and the minutes of the lines', function (): void {
    $this->scene->talking(120);
    CallQualityStat::factory()->create(['call_participant_id' => $this->scene->place($this->scene->patient)->id, 'minute' => $this->scene->clock->now()->utc()->startOfMinute(), 'quality' => 'poor']);
    CallDrop::factory()->create(['call_session_id' => $this->scene->session()->id, 'party' => 'patient', 'dropped_at' => $this->scene->clock->now(), 'reconnected_at' => $this->scene->clock->now()->addSeconds(9), 'outcome' => 'reconnected', 'hold_until' => null]);
    $props = office16_props($this->office, "/admin/consults/{$this->scene->consultId}/call");

    expect($props['rooms'])->toHaveCount(1)->and(array_column($props['rooms'][0]['people'], 'role'))->toEqualCanonicalizing(['doctor', 'patient'])
        ->and(array_column($props['rooms'][0]['breaks'], 'party'))->toBe(['patient'])
        ->and([$props['minutes'][0]['role'], $props['minutes'][0]['quality']])->toBe(['patient', 'poor'])
        ->and($props['summary'])->toBeNull()->and((string) json_encode($props))->not->toContain('Rahima');
});

it('lists what waits, the oldest first, with what the doctor said too late', function (): void {
    office16_ended($this->scene);
    CallSession::query()->whereKey($this->scene->session()->id)->update(['doctor_statement' => 'not_enough', 'doctor_statement_note' => 'The line broke.', 'doctor_statement_at' => $this->scene->clock->now()]);
    $props = office16_props($this->office, "/admin/consults/waiting?consult={$this->scene->consultId}");
    $one = $props['waiting'][0];

    expect($props['asked'])->toBe($this->scene->consultId)->and($props['waiting'])->toHaveCount(1)
        ->and([$one['why'], $one['isLate'], $one['statement']['isEnough'], $one['statement']['note'], $one['answerUrl']])
        ->toBe(['ended', false, false, 'The line broke.', "/admin/consults/{$this->scene->consultId}/enough"])
        ->and($one['bookingUrl'])->toBe("/admin/bookings/{$this->scene->bookingId}")->and((string) json_encode($props))->not->toContain('Rahima');

    $this->scene->clock->advance('25 hours');
    expect(office16_props($this->office, '/admin/consults/waiting')['waiting'][0]['isLate'])->toBeTrue();
});

it('keeps a consult that was closed before the office answered, and takes the answer for it', function (): void {
    office16_ended($this->scene);
    $now = $this->scene->clock->now();
    DB::table('consults')->where('id', $this->scene->consultId)->update(['status' => 'closed', 'closed_at' => $now, 'checklist_done_at' => $now, 'close_kind' => 'no_prescription', 'closed_by' => $this->scene->doctorLogin->id, 'close_reason_enc' => Crypt::encryptString('Advice was enough')]);
    expect(array_column(office16_props($this->office, '/admin/consults/waiting')['waiting'], 'id'))->toBe([$this->scene->consultId])
        ->and(office16_props($this->office, '/admin/consults')['consults']['data'][0]['waitsForOffice'])->toBeTrue();
    office16_answer($this->office, $this->scene->consultId)->assertOk();

    expect(office16_props($this->office, '/admin/consults/waiting')['waiting'])->toBe([])->and($this->scene->consultRow()->status)->toBe('closed');
});

it('lists a consult of which nobody can say who was there, and has no answer for it here', function (): void {
    office16_nobodyKnows();
    // 13:00 in Dhaka, 30 minutes of grace, 15 more for a doctor who is still in the call before: the moment the office is told.
    $this->scene->clock->set('2027-01-15 07:44:00');
    expect(office16_props($this->office, '/admin/consults/waiting')['waiting'])->toBe([]);
    $this->scene->clock->set('2027-01-15 07:46:00');
    $one = office16_props($this->office, '/admin/consults/waiting')['waiting'][0];

    expect([$one['id'], $one['why'], $one['answerUrl']])->toBe([$this->scene->consultId, 'unjudged', null]);
});

it('keeps a consult nobody could judge on the list until somebody has answered, however old it is', function (): void {
    office16_nobodyKnows();
    $this->scene->clock->set('2027-02-24 07:46:00');
    app(Partitions::class)->ensureAll();
    $one = office16_props($this->office, '/admin/consults/waiting')['waiting'];

    expect(array_column($one, 'id'))->toBe([$this->scene->consultId])->and($one[0]['isLate'])->toBeTrue();
    DB::table('bookings')->where('id', $this->scene->bookingId)->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancel_reason' => 'office']);
    expect(office16_props($this->office, '/admin/consults/waiting')['waiting'])->toBe([]);
});

it('says that there are more when one half alone has more than the page shows', function (): void {
    office16_nobodyKnows();
    $older = function (int $number): void {
        $slot = Slot::factory()->at(CarbonImmutable::parse('2027-01-10 04:00:00')->addMinutes(20 * $number))->create(['doctor_id' => $this->scene->doctor->id]);
        Consult::factory()->waiting()->create(['booking_id' => Booking::factory()->create(['slot_id' => $slot->id, 'status' => 'confirmed'])->id]);
    };
    foreach (range(1, 49) as $number) {
        $older($number);
    }
    $this->scene->clock->set('2027-01-15 07:46:00');
    $all = office16_props($this->office, '/admin/consults/waiting');
    expect($all['waiting'])->toHaveCount(50)->and($all['hasMore'])->toBeFalse();
    $older(50);
    $some = office16_props($this->office, '/admin/consults/waiting');

    // The oldest first: the newest of them, the one of today, waits for the next look.
    expect($some['waiting'])->toHaveCount(50)->and($some['hasMore'])->toBeTrue()
        ->and(array_column($some['waiting'], 'id'))->not->toContain($this->scene->consultId);
});

it('takes the answer of the office with its reason, once', function (): void {
    office16_ended($this->scene);
    $key = (string) Str::uuid();
    office16_answer($this->office, $this->scene->consultId, key: $key)->assertOk()->assertExactJson(['isAnswered' => true]);
    office16_answer($this->office, $this->scene->consultId, key: $key)->assertOk()->assertHeader('Idempotent-Replayed', 'true');
    office16_answer($this->office, $this->scene->consultId, ['is_enough' => true])->assertConflict()->assertJsonPath('code', 'already_decided');

    expect($this->scene->consultRow()->service_outcome)->toBe('not_enough')
        ->and(DB::table('audit_logs')->where('action', 'call.decided')->where('actor_user_id', $this->office->id)->sole()->reason)->toBe(OFFICE16_REASON)
        ->and(office16_props($this->office, '/admin/consults/waiting')['waiting'])->toBe([]);
});

it('refuses an answer without a reason, without a word, and for a consult that waits for nobody', function (): void {
    office16_answer($this->office, $this->scene->consultId)->assertConflict()->assertJsonPath('code', 'nothing_to_answer');
    office16_answer($this->office, (string) Str::uuid())->assertNotFound();
    office16_ended($this->scene);
    office16_answer($this->office, $this->scene->consultId, ['reason' => 'short'])->assertUnprocessable()->assertJsonValidationErrors('reason');
    office16_answer($this->office, $this->scene->consultId, ['is_enough' => null])->assertUnprocessable();

    expect($this->scene->consultRow()->service_outcome)->toBeNull();
});

it('lets in who holds the key and nobody else', function (): void {
    office16_ended($this->scene);
    $finance = OfficeFixtures::office(['FIN'], 'Farid Money');
    $editor = OfficeFixtures::office(['CE'], 'Clara Words');
    $status = function (User $user, string $url): int {
        OfficeFixtures::signIn($user);

        return OfficeFixtures::visit($url)->getStatusCode();
    };

    expect(array_map(fn (string $url): array => [$status($finance, $url), $status($editor, $url)], ['/admin/consults', "/admin/consults/{$this->scene->consultId}/call", '/admin/consults/waiting']))
        ->toBe([[403, 403], [403, 403], [200, 403]]);
    office16_answer($editor, $this->scene->consultId)->assertForbidden();
    expect(office16_props($finance, '/admin/consults/waiting')['waiting'][0]['callUrl'])->toBeNull();
});

it('lets no doctor in, also not a supervisor who holds the key', function (): void {
    OfficeFixtures::signIn($this->scene->doctorLogin, Surface::Console);
    expect(OfficeFixtures::visit('/admin/consults')->isOk())->toBeFalse()->and(OfficeFixtures::visit("/admin/consults/{$this->scene->consultId}/call")->isOk())->toBeFalse();
});

it('has its keys and its limiter on every address', function (string $name, string $key): void {
    expect(Route::getRoutes()->getByName("admin.consults.{$name}")?->gatherMiddleware())->toContain("can:{$key}")->toContain('throttle:api')->toContain('surface:admin');
})->with([['index', 'calls.quality.read'], ['show', 'calls.quality.read'], ['waiting', 'booking.no_shows.override'], ['enough', 'booking.no_shows.override']]);
