<?php

declare(strict_types=1);

use App\Core\Audit\AuditContext;
use App\Core\Auth\Contracts\EmergencyAccessResolver;
use App\Core\Http\ListQuery;
use App\Models\User;
use App\Modules\Accounts\Models\PrivacyRule;
use App\Modules\Accounts\Support\PrivacyFilter;
use App\Modules\DoctorPortal\Actions\Chats\ClaimChat;
use App\Modules\DoctorPortal\Actions\Chats\GiveBackChat;
use App\Modules\DoctorPortal\Actions\Emergency\OpenEmergencyAccess;
use App\Modules\DoctorPortal\Actions\Emergency\ReadInEmergency;
use App\Modules\DoctorPortal\Models\DoctorChat;
use App\Modules\DoctorPortal\Support\EmergencyNotices;
use App\Modules\DoctorPortal\Support\EmergencyPlace;
use App\Modules\DoctorPortal\Support\WorkProblem;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Foundation\Models\EmergencyAccess;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Vault\Actions\Alerts\AcknowledgeAlert;
use App\Modules\Vault\Actions\Alerts\WriteAlertOutcome;
use App\Modules\Vault\Policies\VaultItemPolicy;
use App\Modules\Vault\Support\AlertOutcome;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\AlertFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\FactorsFixtures;
use Tests\Support\MessageFixtures;
use Tests\Support\PayFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\QueueFixtures;
use Tests\Support\RosterFixtures;
use Tests\Support\RxFixtures;
use Tests\Support\VaultFixtures;

/*
 * Emergency access (plan-WP-19 decision 22, FR-FND-14, A16, RL-03): a doctor on duty, a patient of this shift, a written reason, a fresh
 * second step, and nobody opens anything before the admins and the medical lead were told. It ends by itself, and it is only for reading.
 */

const EMERGENCY_WHY = 'The patient fainted, I need the allergies now.';

beforeEach(function (): void {
    $this->clock = AlertFixtures::boot();
    $this->admin = FactorsFixtures::user(['ADM'], kind: 'staff');
    $this->lead = FactorsFixtures::user(['ML'], kind: 'staff');
    [$this->user, $this->person] = PeopleFixtures::patient('Rahima Begum');
    [$this->shift, $this->doctor] = AlertFixtures::duty();
    $this->alert = AlertFixtures::danger($this->user, $this->person);
    $this->paper = VaultFixtures::item($this->person, ['title' => 'Blood report of June']);
    $this->as = function (User $user, bool $fresh = true): void {
        app('auth')->forgetGuards();
        app()->forgetScopedInstances();
        test()->actingAs($user);
        FactorsFixtures::device($user, $fresh ? $this->clock->now() : null);
        app(AuditContext::class)->setActorRole('DUT');
    };
    // What it answered: 'ok', the code of the refusal, or 'not found'.
    $this->try = function (Closure $do): string {
        try {
            $do();

            return 'ok';
        } catch (NotFoundHttpException) {
            return 'not found';
        } catch (WorkProblem|AuthProblem $refused) {
            return $refused->problem;
        }
    };
    $this->open = function (User $user, ?string $why = null, EmergencyPlace $place = EmergencyPlace::CriticalAlert, ?string $id = null, bool $fresh = true): string {
        ($this->as)($user, $fresh);

        return ($this->try)(function () use ($user, $why, $place, $id): void {
            $this->access = app(OpenEmergencyAccess::class)->handle($user, $place, $id ?? $this->alert->id, $why ?? EMERGENCY_WHY);
        });
    };
    $this->read = function (User $user, ?string $access = null): string {
        ($this->as)($user, false);

        return ($this->try)(function () use ($user, $access): void {
            $this->seen = app(ReadInEmergency::class)->handle($user, $access ?? $this->access, ListQuery::from(Request::create('/')));
        });
    };
    $this->rows = fn (): int => EmergencyAccess::query()->count();
    $this->told = fn (): array => DB::table('notifications')->where('template_key', 'staff.emergency_access')->orderBy('user_id')->pluck('user_id')->all();
});

it('opens the record for the minutes of the setting, written down and told before anything is shown', function (): void {
    MessageFixtures::setting('access.emergency_minutes', 20);
    expect(($this->open)($this->doctor))->toBe('ok');

    $row = EmergencyAccess::query()->sole();
    expect($row->only(['id', 'user_id', 'actor_role', 'person_id', 'context_type', 'context_id', 'reason']))->toBe([
        'id' => $this->access, 'user_id' => $this->doctor->id, 'actor_role' => 'duty_doctor', 'person_id' => $this->person->id, 'context_type' => 'critical_alert',
        'context_id' => $this->alert->id, 'reason' => EMERGENCY_WHY])
        ->and((int) $row->opened_at->diffInMinutes($row->expires_at))->toBe(20)
        ->and(($this->told)())->toEqualCanonicalizing([$this->admin->id, $this->lead->id])
        ->and(DB::table('audit_logs')->where('action', 'emergency_access.opened')->where('subject_id', $row->id)->count())->toBe(1)
        ->and(DB::table('access_logs')->whereNotNull('emergency_access_id')->count())->toBe(0);
    // The words of the reason are for the review, not for the audit row or the notice.
    expect((string) DB::table('audit_logs')->where('action', 'emergency_access.opened')->value('after'))->not->toContain('fainted')
        ->and((string) json_encode(DB::table('notifications')->get()))->not->toContain('fainted')->not->toContain('Rahima');
});

it('is refused, and leaves nothing behind', function (string $answer, Closure $arrange): void {
    expect($arrange->call($this))->toBe($answer)->and(($this->rows)())->toBe(0)->and(($this->told)())->toBe([]);
})->with([
    'without a second step' => ['step_up_required', fn (): string => ($this->open)($this->doctor, fresh: false)],
    'with a reason of 19 letters' => ['emergency_reason_short', fn (): string => ($this->open)($this->doctor, '  '.str_repeat('a', 19).'   ')],
    'after the shift' => ['not found', function (): string {
        AlertFixtures::endShift($this->shift);

        return ($this->open)($this->doctor);
    }],
    'by a doctor without a shift' => ['not found', fn (): string => ($this->open)(QueueFixtures::login(RosterFixtures::doctor(['DUT'], 'Off Duty')))],
    'by a doctor of the shift whose right was taken away' => ['not found', function (): string {
        DB::table('user_roles')->where('user_id', $this->doctor->id)->whereNull('revoked_at')->whereIn('role_id', DB::table('roles')->where('code', 'DUT')->select('id'))->update(['revoked_at' => now()]);

        return ($this->open)($this->doctor->refresh());
    }],
    'by the patient' => ['not found', fn (): string => ($this->open)($this->user)],
    'by an admin' => ['not found', fn (): string => ($this->open)($this->admin)],
    'for an alert that is finished' => ['not found', function (): string {
        ($this->as)($this->doctor);
        app(AcknowledgeAlert::class)->handle($this->doctor, $this->alert->id);
        app(WriteAlertOutcome::class)->handle($this->doctor, $this->alert->id, AlertOutcome::ContactedPatient, null);

        return ($this->open)($this->doctor);
    }],
    'for an alert nobody knows' => ['not found', fn (): string => ($this->open)($this->doctor, id: (string) Str::uuid7())],
    'with the id of the patient' => ['not found', fn (): string => ($this->open)($this->doctor, id: $this->person->id)],
    'with an alert as if it were a consult' => ['not found', fn (): string => ($this->open)($this->doctor, place: EmergencyPlace::Consult)],
    'for a patient who is switched off' => ['not found', function (): string {
        DeletionFixtures::off($this->person);

        return ($this->open)($this->doctor);
    }],
]);

it('is not for the own family, with any login of the same phone', function (): void {
    $carer = BookingFixtures::caregiver($this->person, ['bookings']);
    $this->doctor->forceFill(['phone_hash' => $carer->phone_hash, 'phone_enc' => $carer->phone_enc])->save();

    expect(($this->open)($this->doctor))->toBe('emergency_own_side')->and(($this->rows)())->toBe(0)->and(($this->told)())->toBe([]);
});

it('is for a doctor to whom the patient once showed a paper: that makes them no family', function (): void {
    $doctorId = Doctor::query()->where('user_id', $this->doctor->id)->sole()->id;
    VaultFixtures::shareWithDoctor($this->paper, $doctorId);

    expect(($this->open)($this->doctor))->toBe('ok')->and(($this->rows)())->toBe(1);
});

it('stays closed to a doctor of the own side who was shown a paper as well', function (): void {
    VaultFixtures::shareWithDoctor($this->paper, Doctor::query()->where('user_id', $this->doctor->id)->sole()->id);
    $carer = BookingFixtures::caregiver($this->person, ['bookings']);
    $this->doctor->forceFill(['phone_hash' => $carer->phone_hash, 'phone_enc' => $carer->phone_enc])->save();

    expect(($this->open)($this->doctor))->toBe('emergency_own_side')->and(($this->rows)())->toBe(0);
});

it('opens nothing when nobody else can be told', function (): void {
    // The one admin left is the doctor themselves, with the login of the office.
    DB::table('users')->where('id', $this->lead->id)->update(['status' => 'locked']);
    [$atHome] = PeopleFixtures::patient('At Home');
    PayFixtures::samePhone($this->admin, $atHome);
    PayFixtures::samePhone($this->doctor, $atHome);
    $this->doctor->refresh();

    expect(($this->open)($this->doctor))->toBe('emergency_nobody_to_tell')->and(($this->rows)())->toBe(0)->and(($this->told)())->toBe([]);
});

it('never names the opener among those who are told, also when the login has no phone number', function (): void {
    DB::table('users')->where('id', $this->admin->id)->update(['email' => 'office@example.test', 'phone_enc' => null, 'phone_hash' => null]);

    expect(array_column(EmergencyNotices::readers($this->admin->refresh()), 'id'))->toBe([$this->lead->id]);
});

it('opens nothing when the notice cannot be written', function (): void {
    DB::statement("ALTER TABLE notifications ADD CONSTRAINT none_of_these CHECK (template_key <> 'staff.emergency_access')");
    expect(fn () => ($this->open)($this->doctor))->toThrow(QueryException::class, 'none_of_these');

    expect(($this->rows)())->toBe(0)->and(app(EmergencyAccessResolver::class)->hasOpenWindow($this->doctor, $this->person->id))->toBeFalse();
});

it('is open for a patient in a consult, in the line and in a chat of this shift, and closed when that is over', function (EmergencyPlace $place, Closure $make, Closure $over): void {
    $id = $make->call($this);
    expect(($this->open)($this->doctor, place: $place, id: $id))->toBe('ok')->and(EmergencyAccess::query()->sole()->context_type)->toBe($place->value);

    $over->call($this, $id);
    $second = AlertFixtures::also($this->shift);
    expect(($this->open)($second, place: $place, id: $id))->toBe('not found');
})->with([
    'a consult' => [EmergencyPlace::Consult, function (): string {
        $booking = QueueFixtures::taken(QueueFixtures::inLine(), Doctor::query()->findOrFail(AlertFixtures::doctorId($this->doctor)));

        return (string) DB::table('consults')->where('booking_id', $booking->id)->value('id');
    }, fn (string $id) => DB::table('consults')->where('id', $id)->update(['duty_shift_id' => null])],
    'the line' => [EmergencyPlace::QueueEntry, fn (): string => QueueFixtures::entry(QueueFixtures::inLine())->id,
        fn (string $id) => DB::table('queue_entries')->where('id', $id)->update(['status' => 'left', 'ended_at' => now()])],
    'a chat' => [EmergencyPlace::DoctorChat, function (): string {
        $chat = DoctorChat::factory()->create(['person_id' => $this->person->id])->id;
        ($this->as)($this->doctor);
        app(ClaimChat::class)->handle($this->doctor, $chat);

        return $chat;
    }, function (string $id): void {
        ($this->as)($this->doctor);
        app(GiveBackChat::class)->byDoctor($this->doctor, $id, null);
    }],
]);

it('shows the record, and writes every look with the id of the emergency', function (): void {
    ($this->open)($this->doctor);
    expect(($this->read)($this->doctor))->toBe('ok')->and($this->seen['profile']['name'])->toBe('Rahima Begum')
        ->and(array_column($this->seen['papers']['data'], 'title'))->toBe(['Blood report of June']);
    $paper = app(ReadInEmergency::class)->paper($this->doctor, $this->access, $this->paper->id);

    expect($paper['title'])->toBe('Blood report of June')
        ->and(DB::table('access_logs')->where('emergency_access_id', $this->access)->orderBy('id')->get(['subject_type', 'subject_id', 'basis', 'user_id', 'person_id'])->all())->toEqual([
            (object) ['subject_type' => 'emergency_accesses', 'subject_id' => $this->access, 'basis' => 'emergency', 'user_id' => $this->doctor->id, 'person_id' => $this->person->id],
            (object) ['subject_type' => 'vault_items', 'subject_id' => $this->paper->id, 'basis' => 'emergency', 'user_id' => $this->doctor->id, 'person_id' => $this->person->id],
        ]);
});

it('never shows what the patient hides, and says nothing of it', function (): void {
    $hidden = VaultFixtures::item($this->person, ['title' => 'Letter of the clinic']);
    PrivacyRule::factory()->create(['person_id' => $this->person->id, 'item_type' => 'vault_item', 'item_id' => $hidden->id, 'hidden_from_user_id' => null]);
    ($this->open)($this->doctor);
    ($this->read)($this->doctor);

    expect((string) json_encode($this->seen))->not->toContain('Letter')->not->toContain($hidden->id)
        ->and(($this->try)(fn () => app(ReadInEmergency::class)->paper($this->doctor, $this->access, $hidden->id)))->toBe('not found')
        ->and(app(VaultItemPolicy::class)->viewAsDoctor($this->doctor, $hidden)->allowed())->toBeFalse();
});

it('is for this doctor and this patient alone', function (): void {
    $second = AlertFixtures::also($this->shift);
    [, $other] = PeopleFixtures::patient('Karim Uddin');
    $theirs = VaultFixtures::item($other);
    ($this->open)($this->doctor);

    expect(($this->read)($second))->toBe('not found')->and(($this->read)($this->user))->toBe('not found')->and(($this->read)($this->doctor, (string) Str::uuid7()))->toBe('not found')
        ->and(app(EmergencyAccessResolver::class)->hasOpenWindow($second, $this->person->id))->toBeFalse()
        ->and(app(EmergencyAccessResolver::class)->hasOpenWindow($this->doctor, $other->id))->toBeFalse();
    ($this->as)($this->doctor);
    expect(($this->try)(fn () => app(ReadInEmergency::class)->paper($this->doctor, $this->access, $theirs->id)))->toBe('not found');
});

it('ends by itself, the page and every link to a paper with it', function (): void {
    ($this->open)($this->doctor);
    $this->clock->advance('PT29M59S');
    expect(($this->read)($this->doctor))->toBe('ok')->and(app(VaultItemPolicy::class)->viewAsDoctor($this->doctor, $this->paper)->allowed())->toBeTrue();
    $this->clock->advance('PT1S');

    expect(($this->read)($this->doctor))->toBe('not found')->and(app(VaultItemPolicy::class)->viewAsDoctor($this->doctor, $this->paper)->allowed())->toBeFalse()
        ->and(app(EmergencyAccessResolver::class)->hasOpenWindow($this->doctor, $this->person->id))->toBeFalse();
});

it('closes at once when the doctor may not work any more, on every door to the record', function (Closure $stop): void {
    RxFixtures::rules(['paracetamol']);
    // The database refuses a signature that is older than five minutes on its own clock, so this one is written at that time.
    $here = $this->clock->now();
    $this->clock->set(RxFixtures::databaseNow());
    $old = RxFixtures::signed(RxFixtures::writing(person: $this->person)[0]);
    $this->clock->set($here);
    ($this->open)($this->doctor);
    $doors = function () use ($old): array {
        ($this->as)($this->doctor, false);
        $read = app(ReadInEmergency::class);
        $list = ListQuery::from(Request::create('/'));

        return [
            'all' => ($this->try)(fn () => $read->handle($this->doctor, $this->access, $list)),
            'more' => ($this->try)(fn () => $read->more($this->doctor, $this->access, 'papers', $list)),
            'prescription' => ($this->try)(fn () => $read->prescription($this->doctor, $this->access, $old->id)),
            'paper' => ($this->try)(fn () => $read->paper($this->doctor, $this->access, $this->paper->id)),
            'filter' => app(PrivacyFilter::class)->hides($this->doctor, $this->person->id, 'vault_item', $this->paper->id) ? 'not found' : 'ok',
            'window' => app(EmergencyAccessResolver::class)->hasOpenWindow($this->doctor, $this->person->id) ? 'ok' : 'not found',
        ];
    };
    expect(array_unique(array_values($doors())))->toBe(['ok']);

    $stop->call($this);
    $this->doctor->refresh();
    $lines = DB::table('access_logs')->count();

    expect(array_filter($doors(), static fn (string $one): bool => $one !== 'not found'))->toBe([])->and(DB::table('access_logs')->count())->toBe($lines);
})->with([
    'suspended' => [fn () => DB::table('doctors')->where('user_id', $this->doctor->id)->update(['status' => 'suspended', 'is_bookable' => false])],
    'without the duty role' => [fn () => DB::table('user_roles')->where('user_id', $this->doctor->id)->whereNull('revoked_at')->update(['revoked_at' => now()])],
    'with a blocked login' => [fn () => DB::table('users')->where('id', $this->doctor->id)->update(['status' => 'locked'])],
]);

it('stays open to its last minute when the shift ends, and no new one opens', function (): void {
    ($this->open)($this->doctor);
    AlertFixtures::endShift($this->shift);
    expect(($this->read)($this->doctor))->toBe('ok');

    $this->clock->advance('PT30M');
    expect(($this->read)($this->doctor))->toBe('not found')->and(($this->open)($this->doctor))->toBe('not found');
});

it('does not grow: a second press finds the same window, and after its end a new one needs its own reason', function (): void {
    ($this->open)($this->doctor);
    $first = $this->access;
    $end = EmergencyAccess::query()->sole()->expires_at;
    $this->clock->advance('PT10M');
    expect(($this->open)($this->doctor, 'Another reason that is long enough.'))->toBe('ok')->and($this->access)->toBe($first)
        ->and(EmergencyAccess::query()->sole()->expires_at->equalTo($end))->toBeTrue()->and(($this->told)())->toHaveCount(2);

    $this->clock->advance('PT20M');
    expect(($this->open)($this->doctor, 'too short'))->toBe('emergency_reason_short')->and(($this->open)($this->doctor))->toBe('ok')
        ->and($this->access)->not->toBe($first)->and(($this->told)())->toHaveCount(4);
});
