<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Core\Http\StaleWrite;
use App\Models\User;
use App\Modules\Accounts\Actions\FreezeFromLink;
use App\Modules\Doctors\Actions\Review\ChangeDoctorPhone;
use App\Modules\Doctors\Enums\RecoveryStep;
use App\Modules\Doctors\Events\DoctorPhoneChanged;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Foundation\Models\AuthTicket;
use App\Modules\Foundation\Models\DeviceSession;
use App\Modules\Foundation\Models\UserTwoFactor;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\CodeProblem;
use App\Modules\Foundation\Support\PermissionKeys;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Tests\Support\AccessFixtures;
use Tests\Support\FactorsFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\RecoveryFixtures as Recovery;
use Tests\Support\ReviewFixtures;
use Tests\Support\ReviewPages;

/*
 * The number of a doctor after a lost SIM (plan-WP-11 decision 50): the number changes and nothing else. What it has to do
 * with a reset of the PIN is in RecoveryPairTest, two at once in Wp11RecoveryRaceTest.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->admin = AccessFixtures::staff(['ADM'], 'Admin One');
    $this->doctor = Recovery::doctor(['contact_phone' => '+8801755555555']);
});

/** The link of the newest "this was not me" text to this number. */
function wp11r3_link(string $phone): string
{
    $texts = AccessFixtures::texts($phone, 'security.phone_change_not_me');

    return preg_match('#/freeze/([A-Za-z0-9_-]{43})#', (string) end($texts), $match) === 1 ? $match[1] : '';
}

it('changes the number and nothing else', function (): void {
    UserTwoFactor::query()->where('user_id', $this->doctor->user_id)->sole()
        ->forceFill(['method' => 'totp', 'secret_enc' => FactorsFixtures::TOTP_SECRET, 'recovery_codes_enc' => '["one","two"]'])->save();
    $device = DeviceSession::factory()->create(['user_id' => $this->doctor->user_id, 'app' => 'web', 'platform' => 'web']);
    FlowsFixtures::bareToken($this->doctor->user, ['*']);
    $ticket = AuthTicket::factory()->create(['user_id' => $this->doctor->user_id, 'kind' => 'second_step', 'account_kind' => 'doctor', 'surface' => 'console']);
    $factors = Recovery::factors($this->doctor);
    $before = (array) DB::table('doctors')->where('id', $this->doctor->id)->first();

    expect(Recovery::change($this->admin, $this->doctor))->toBeFalse();

    $user = User::query()->findOrFail($this->doctor->user_id);
    expect($user->phone_enc)->toBe(Recovery::NEW)
        ->and($user->phone_hash)->toBe(BlindIndex::of(BlindIndex::PHONE, Recovery::NEW))
        ->and($user->status)->toBe('active')
        ->and(Recovery::factors($this->doctor))->toBe($factors)
        ->and($device->refresh()->revoked_at)->not->toBeNull()
        ->and($device->revoked_by)->toBe($this->admin->id)
        ->and(DeviceSession::query()->where('user_id', $user->id)->whereNull('revoked_at')->count())->toBe(0)
        ->and(DB::table('personal_access_tokens')->where('tokenable_id', $user->id)->count())->toBe(0)
        ->and($ticket->refresh()->consumed_at)->not->toBeNull()
        ->and(FactorsFixtures::events($user, 'phone_changed'))->toBe(['phone_changed']);

    // The row of the doctor has the mark and its own new version, and not another value.
    $after = (array) DB::table('doctors')->where('id', $this->doctor->id)->first();
    expect(array_keys(array_diff_assoc(array_map(strval(...), $after), array_map(strval(...), $before))))
        ->toEqualCanonicalizing(['phone_changed_at', 'phone_changed_by', 'updated_at'])
        ->and($after['phone_changed_by'])->toBe($this->admin->id)
        ->and($after['contact_phone'])->toBe('+8801755555555');
});

it('lets the doctor in with a code on the new number and the PIN they always had', function (): void {
    Recovery::change($this->admin, $this->doctor);
    auth()->logout();
    $this->flushSession();

    FlowsFixtures::webSignIn(User::query()->findOrFail($this->doctor->user_id), 'console', pin: null)->assertRedirect('/console/sign-in/second-step');
    $this->post('/console/sign-in/second-step', ['pin' => FactorsFixtures::OTHER_PIN]);
    $this->get('/console')->assertRedirect();
    $this->post('/console/sign-in/second-step', ['pin' => FactorsFixtures::PIN])->assertRedirect('/console');
});

it('writes down who, why and the last three digits, and tells WP-13 without asking for a hold', function (): void {
    Event::fake([DoctorPhoneChanged::class]);
    $log = Log::spy();
    Recovery::change($this->admin, $this->doctor);

    $rows = AccessFixtures::audits('doctor.phone_changed');
    expect($rows)->toHaveCount(1)
        ->and([$rows[0]->subject_type, $rows[0]->subject_id, $rows[0]->actor_user_id, $rows[0]->reason])
        ->toBe(['doctors', $this->doctor->id, $this->admin->id, 'Lost SIM, called back'])
        ->and(json_decode((string) $rows[0]->after, true))->toBe(['new_phone_masked' => '*******222', 'old_phone_masked' => '*******111']);
    foreach (DB::table('audit_logs')->selectRaw('row_to_json(audit_logs)::text AS line')->pluck('line') as $line) {
        expect($line)->not->toContain('1711111111')->not->toContain('1922222222');
    }
    foreach (['error', 'warning', 'info', 'debug', 'log', 'notice', 'critical'] as $level) {
        $log->shouldNotHaveReceived($level);
    }
    Event::assertDispatchedTimes(DoctorPhoneChanged::class, 1);
    Event::assertDispatched(DoctorPhoneChanged::class, fn (DoctorPhoneChanged $event): bool => $event->doctorId === $this->doctor->id
        && ! $event->withSecondStepReset && $event->changedAt->equalTo($this->clock->now()));
});

it('texts the new number, and the old one the link that locks the account once', function (): void {
    Recovery::change($this->admin, $this->doctor);

    expect(AccessFixtures::texts(Recovery::NEW))->toHaveCount(1)
        ->and(AccessFixtures::texts(Recovery::NEW)[0])->not->toContain('/freeze/')
        ->and(AccessFixtures::notices($this->doctor->user, 'security.phone_changed'))->toBe(1)
        ->and(AccessFixtures::texts(Recovery::OLD))->toHaveCount(1)
        ->and(AccessFixtures::notices($this->admin, 'security.doctor_recovery_paired'))->toBe(0);

    $link = wp11r3_link(Recovery::OLD);
    app(FreezeFromLink::class)->handle($link);
    expect($this->doctor->user->refresh()->status)->toBe('locked')
        ->and(fn () => app(FreezeFromLink::class)->handle($link))->toThrow(CodeProblem::class, 'ticket_used');
});

it('writes the text to the old number in the language of the doctor', function (string $locale, string $word): void {
    $this->doctor->user->forceFill(['locale' => $locale])->save();
    Recovery::change($this->admin, $this->doctor);

    expect(AccessFixtures::texts(Recovery::OLD)[0])->toContain($word);
})->with([['en', 'this was not you'], ['bn', 'দরদী']]);

it('keeps the link of an earlier change working after a later one', function (): void {
    Recovery::change($this->admin, $this->doctor);
    $first = wp11r3_link(Recovery::OLD);
    $this->clock->advance('+1 hour');
    Recovery::change($this->admin, $this->doctor, '01833-333333');

    expect($this->doctor->user->refresh()->phone_enc)->toBe('+8801833333333')
        ->and(wp11r3_link(Recovery::NEW))->not->toBe('')->not->toBe($first);
    app(FreezeFromLink::class)->handle($first);
    expect($this->doctor->user->refresh()->status)->toBe('locked');
});

it('leaves a locked, a closed and a left doctor as they are, with the new number', function (string $login, string $status): void {
    if ($status === 'left') {
        DB::table('doctors')->where('id', $this->doctor->id)->update(['status' => 'left', 'is_bookable' => false]);
    }
    DB::table('users')->where('id', $this->doctor->user_id)->update(['status' => $login, 'closed_at' => $login === 'closed' ? '2027-01-14 06:00:00+00' : null]);

    Recovery::change($this->admin, $this->doctor);
    expect([$this->doctor->user->refresh()->phone_enc, $this->doctor->user->status, $this->doctor->refresh()->status])->toBe([Recovery::NEW, $login, $status]);
})->with([['locked', 'approved'], ['closed', 'approved'], ['active', 'left']]);

it('works for an applicant without a role and finds no erased one', function (): void {
    $applicant = ReviewFixtures::application('draft');
    Recovery::change($this->admin, $applicant);
    expect($applicant->user->refresh()->phone_enc)->toBe(Recovery::NEW);

    $erased = ReviewFixtures::application('rejected');
    DB::table('doctors')->where('id', $erased->id)->update(['erased_at' => '2027-01-14 06:00:00+00']);
    expect(fn () => Recovery::change($this->admin, $erased, '01833-333333', 'W/"x"'))->toThrow(ModelNotFoundException::class);
});

it('refuses a number that a doctor login has, whatever its status, and not the one of a patient', function (string $status): void {
    $holder = ReviewFixtures::doctor();
    Recovery::number($holder->user, Recovery::NEW);
    DB::table('users')->where('id', $holder->user_id)->update(['status' => $status, 'closed_at' => $status === 'closed' ? '2027-01-14 06:00:00+00' : null]);

    expect(ReviewFixtures::refusal(fn () => Recovery::change($this->admin, $this->doctor)))->toBe(['phone_in_use', 409])
        ->and($this->doctor->user->refresh()->phone_enc)->toBe(Recovery::OLD)
        ->and(Recovery::marks($this->doctor))->toBe([null, null, null, null])
        ->and(AccessFixtures::texts(Recovery::OLD))->toBe([]);

    Recovery::number(FlowsFixtures::patient(), '+8801833333333');
    Recovery::change($this->admin, $this->doctor, '01833-333333');
    expect($this->doctor->user->refresh()->phone_enc)->toBe('+8801833333333');
})->with(['active', 'locked', 'closed']);

it('refuses what is no mobile number, the number it has already, and an empty reason', function (): void {
    expect(ReviewFixtures::refusal(fn () => Recovery::change($this->admin, $this->doctor, '0123')))->toBe(['phone_wrong', 422])
        ->and(ReviewFixtures::refusal(fn () => Recovery::change($this->admin, $this->doctor, '01711 111111')))->toBe(['phone_same', 422])
        ->and(ReviewFixtures::refusal(fn () => Recovery::change($this->admin, $this->doctor, reason: '  ')))->toBe(['reason_missing', 422])
        ->and(Recovery::marks($this->doctor))->toBe([null, null, null, null]);
});

it('is never for oneself, also not as the same person with another login, and gives nobody their own number', function (): void {
    ReviewPages::samePerson($this->admin, $this->doctor);
    expect(ReviewFixtures::refusal(fn () => Recovery::change($this->admin, $this->doctor)))->toBe(['own_record', 403]);

    Recovery::number($this->admin, '+8801833333333');
    expect(ReviewFixtures::refusal(fn () => Recovery::change($this->admin, $this->doctor, '01833-333333')))->toBe(['phone_own', 422])
        ->and($this->doctor->user->refresh()->phone_enc)->toBe(Recovery::OLD);
});

it('asks for the key, a fresh second step, and the key once more behind the lock', function (): void {
    $version = Recovery::version($this->doctor, RecoveryStep::Phone);
    foreach (['OPS', 'ML', 'FIN'] as $role) {
        expect(fn () => Recovery::change(AccessFixtures::staff([$role], $role), $this->doctor))->toThrow(AuthorizationException::class);
    }
    AccessFixtures::signIn($this->admin, stepUp: false);
    expect(fn () => app(ChangeDoctorPhone::class)->handle($this->admin, $this->doctor->id, Recovery::NEW, 'x', $version))->toThrow(AuthProblem::class);

    // The Gate still says yes from its memory; the tables say that the role is gone.
    FactorsFixtures::permissions(PermissionKeys::all());
    DB::table('user_roles')->where('user_id', $this->admin->id)->update(['revoked_at' => '2027-01-15 05:00:00+00']);
    expect(fn () => Recovery::change($this->admin, $this->doctor))->toThrow(AuthorizationException::class)
        ->and($this->doctor->user->refresh()->phone_enc)->toBe(Recovery::OLD);
});

it('refuses the second click and a page that shows an older change', function (): void {
    $version = Recovery::version($this->doctor, RecoveryStep::Phone);
    Recovery::change($this->admin, $this->doctor, version: $version);

    expect(fn () => Recovery::change($this->admin, $this->doctor, version: $version))->toThrow(StaleWrite::class)
        ->and(fn () => Recovery::change($this->admin, $this->doctor, '01833-333333', $version))->toThrow(StaleWrite::class)
        ->and(fn () => Recovery::change($this->admin, $this->doctor, '01833-333333', ''))->toThrow(StaleWrite::class)
        ->and(AccessFixtures::audits('doctor.phone_changed'))->toHaveCount(1)
        ->and(AccessFixtures::texts(Recovery::OLD))->toHaveCount(1);
});

it('sends nothing and keeps nothing when the save rolls back', function (): void {
    Event::fake([DoctorPhoneChanged::class]);
    try {
        DB::transaction(function (): void {
            Recovery::change($this->admin, $this->doctor);
            throw new RuntimeException('roll back');
        });
    } catch (RuntimeException) {
    }

    expect($this->doctor->user->refresh()->phone_enc)->toBe(Recovery::OLD)
        ->and(AccessFixtures::texts(Recovery::OLD))->toBe([])
        ->and(AccessFixtures::texts(Recovery::NEW))->toBe([]);
    Event::assertNotDispatched(DoctorPhoneChanged::class);
});

describe('the page', function (): void {
    beforeEach(function (): void {
        $this->url = "/admin/doctors/{$this->doctor->id}";
        AccessFixtures::signIn($this->admin);
    });

    /** @return array<string, mixed>|null the card as this reader gets it */
    function wp11r3_card(Doctor $doctor, string $query = ''): ?array
    {
        return ReviewPages::open(test(), "/admin/doctors/{$doctor->id}{$query}", 'admin/doctors/show')['account'];
    }

    it('shows the masked number, the contact phone for the call-back and both marks', function (): void {
        expect(wp11r3_card($this->doctor))->toBe([
            'signInPhoneMasked' => '*******111',
            'contactPhone' => '+8801755555555',
            'recovery' => ['phoneChangedAt' => null, 'phoneChangedBy' => null, 'secondStepResetAt' => null, 'secondStepResetBy' => null],
            'lock' => null,
            'phoneVersion' => Recovery::version($this->doctor, RecoveryStep::Phone),
            'secondStepVersion' => Recovery::version($this->doctor, RecoveryStep::SecondStep),
            'changePhone' => ['url' => url("{$this->url}/phone"), 'stepUp' => true],
            'resetSecondStep' => ['url' => url("{$this->url}/second-step/reset"), 'stepUp' => true],
        ]);

        Recovery::change($this->admin, $this->doctor);
        $this->clock->advance('+1 hour');
        $other = AccessFixtures::staff(['ADM'], 'Admin Two');
        Recovery::reset($other, $this->doctor);
        $card = wp11r3_card($this->doctor);
        expect($card['signInPhoneMasked'])->toBe('*******222')
            ->and($card['recovery'])->toBe(['phoneChangedAt' => '2027-01-15T06:00:00Z', 'phoneChangedBy' => 'Admin One', 'secondStepResetAt' => '2027-01-15T07:00:00Z', 'secondStepResetBy' => 'Admin Two']);
    });

    it('gives each key alone its own half, and nobody else the card', function (): void {
        $reader = AccessFixtures::actor(['FIN']);
        FactorsFixtures::permissions([PermissionKeys::ROLES_MANAGE]);
        $card = wp11r3_card($this->doctor);
        expect([$card['contactPhone'], $card['changePhone'] !== null, $card['resetSecondStep']])->toBe(['+8801755555555', true, null]);

        FactorsFixtures::permissions([PermissionKeys::SECOND_STEP_RESET, PermissionKeys::DOCTORS_SUSPEND]);
        $card = wp11r3_card($this->doctor);
        expect([$card['contactPhone'], $card['changePhone'], $card['resetSecondStep'] !== null])->toBe([null, null, true]);

        FactorsFixtures::permissions(array_values(array_diff(PermissionKeys::all(), [PermissionKeys::ROLES_MANAGE, PermissionKeys::SECOND_STEP_RESET])));
        expect(wp11r3_card($this->doctor))->toBeNull();

        FactorsFixtures::permissions(PermissionKeys::all());
        ReviewPages::samePerson($reader, $this->doctor);
        expect(wp11r3_card($this->doctor))->toBeNull();
    });

    it('shows it for an applicant too, on the page an admin can open', function (): void {
        expect(wp11r3_card(ReviewFixtures::application('draft'))['resetSecondStep'])->not->toBeNull();
    });

    it('never holds the sign-in number, before and after a change and in its history', function (): void {
        Recovery::change($this->admin, $this->doctor);
        foreach (['', '?tab=history', '?tab=profile', '?tab=credentials'] as $query) {
            $text = (string) ReviewPages::visit($this, $this->url.$query)->assertOk()->getContent();
            expect($text)->not->toContain('1711111111')->not->toContain('1922222222');
        }
    });

    it('is saved from the card, with one line that says so and no number in the session', function (): void {
        $card = wp11r3_card($this->doctor);
        ReviewPages::send($this, 'POST', $card['changePhone']['url'], ['phone' => Recovery::NEW, 'phone_confirmation' => '০১৯২২-২২২২২২', 'reason' => 'Lost SIM', 'version' => $card['phoneVersion']])
            ->assertStatus(303)->assertSessionHasNoErrors()->assertRedirect($this->url);

        expect($this->doctor->user->refresh()->phone_enc)->toBe(Recovery::NEW)
            ->and(json_encode(session()->all(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE))->not->toContain('1922222222')->not->toContain('1711111111')->not->toContain('doctors_admin.');
        // Sent once more by a double click: answered as stale, and nothing is written.
        ReviewPages::send($this, 'POST', $card['changePhone']['url'], ['phone' => Recovery::NEW, 'phone_confirmation' => Recovery::NEW, 'reason' => 'Lost SIM', 'version' => $card['phoneVersion']])->assertStatus(409);
        expect(AccessFixtures::audits('doctor.phone_changed'))->toHaveCount(1);
    });

    it('goes back with the words on the field and keeps nothing that was typed', function (array $typed, string $field): void {
        $input = ['phone' => Recovery::NEW, 'phone_confirmation' => Recovery::NEW, 'reason' => 'Lost SIM', 'version' => Recovery::version($this->doctor, RecoveryStep::Phone)];
        ReviewPages::send($this, 'POST', "{$this->url}/phone", [...$input, ...$typed])->assertStatus(303)->assertSessionHasErrors([$field]);

        expect(session('errors')->first($field))->not->toMatch('/^[a-z_.]+$/')
            ->and(session()->hasOldInput())->toBeFalse()
            ->and(json_encode(session()->all(), JSON_THROW_ON_ERROR))->not->toContain('922222222')
            ->and($this->doctor->user->refresh()->phone_enc)->toBe(Recovery::OLD);
    })->with([
        'two numbers' => [['phone_confirmation' => '01922222223'], 'phone_confirmation'],
        'one number' => [['phone_confirmation' => null], 'phone_confirmation'],
        'no number' => [['phone' => null], 'phone'],
        'no mobile number' => [['phone' => '0123922222222', 'phone_confirmation' => '0123922222222'], 'phone'],
        'no reason' => [['reason' => ' '], 'reason'],
        'a long reason' => [['reason' => str_repeat('a', 501)], 'reason'],
    ]);

    it('has two routes with their key, the step-up and a reason, both closed to everybody else', function (string $path, string $key, array $body): void {
        $url = "{$this->url}/{$path}";
        foreach (['OPS', 'ML', 'FIN'] as $role) {
            AccessFixtures::actor([$role]);
            $this->postJson($url, $body)->assertForbidden();
        }
        // Every key but this one is not enough.
        AccessFixtures::signIn($this->admin);
        FactorsFixtures::permissions(array_values(array_diff(PermissionKeys::all(), [$key])));
        $this->postJson($url, $body)->assertForbidden();
        FactorsFixtures::permissions(PermissionKeys::all());

        AccessFixtures::signIn($this->admin, stepUp: false);
        $this->postJson($url, $body)->assertForbidden()->assertJsonPath('code', 'step_up_required');
        AccessFixtures::signIn($this->admin);
        $this->postJson($url, [...$body, 'reason' => null])->assertUnprocessable();
        $this->postJson($url, $body)->assertStatus(409)->assertJsonPath('code', 'stale_write');
        $this->postJson('/admin/doctors/'.fake()->uuid()."/{$path}", $body)->assertNotFound();
        $this->postJson("/admin/doctors/not-an-id/{$path}", $body)->assertNotFound();
        expect(Recovery::marks($this->doctor))->toBe([null, null, null, null]);

        AccessFixtures::signIn($this->doctor->user);
        $this->postJson($url, $body)->assertForbidden()->assertJsonPath('code', 'wrong_surface');
        auth()->logout();
        $this->flushSession();
        $this->postJson($url, $body)->assertUnauthorized();
    })->with([
        'the number' => ['phone', PermissionKeys::ROLES_MANAGE, ['phone' => '+8801922222222', 'phone_confirmation' => '+8801922222222', 'reason' => 'Lost SIM']],
        'the second step' => ['second-step/reset', PermissionKeys::SECOND_STEP_RESET, ['reason' => 'Forgot the PIN']],
    ]);
});
