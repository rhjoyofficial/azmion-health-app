<?php

declare(strict_types=1);

use App\Core\Audit\AuditContext;
use App\Models\User;
use App\Modules\Admin\Actions\Emergency\ReviewEmergencyAccess;
use App\Modules\Admin\Support\IncidentSeverity;
use App\Modules\DoctorPortal\Actions\Emergency\OpenEmergencyAccess;
use App\Modules\DoctorPortal\Support\EmergencyPlace;
use App\Modules\Foundation\Models\EmergencyAccess;
use App\Modules\Foundation\Support\EmergencyOutcome;
use App\Modules\Foundation\Support\EmergencyReviews;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AlertFixtures;
use Tests\Support\FactorsFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RacePair;

/*
 * The races of the emergency access (plan-WP-19 decisions 22 and 23): two connections that commit, at both levels. Two presses open one
 * window and tell once; two readers judge it once and make one incident; two runs of the job tell the patient's side once.
 */

beforeEach(function (): void {
    Queue::fake();
    $this->pair = new RacePair;
    [$this->alert, $this->doctor, $this->person, $this->lead, $this->admin] = $this->pair->committed(function (): array {
        AlertFixtures::boot();
        $admin = FactorsFixtures::user(['ADM'], kind: 'staff');
        $lead = FactorsFixtures::user(['ML'], kind: 'staff');
        [$user, $person] = PeopleFixtures::patient('Rahima Begum');
        [, $doctor] = AlertFixtures::duty();

        return [AlertFixtures::danger($user, $person), $doctor, $person, $lead, $admin];
    });
    $this->open = function (): string {
        app('auth')->forgetGuards();
        app()->forgetScopedInstances();
        $this->actingAs($this->doctor);
        FactorsFixtures::device($this->doctor, now()->toImmutable());
        app(AuditContext::class)->setActorRole('DUT');

        return app(OpenEmergencyAccess::class)->handle($this->doctor, EmergencyPlace::CriticalAlert, $this->alert->id, 'The patient fainted, I need the allergies now.');
    };
    $this->ended = fn (): string => $this->pair->committed(fn (): string => EmergencyAccess::factory()->create(['user_id' => $this->doctor->id, 'person_id' => $this->person->id,
        'opened_at' => now()->subHour(), 'expires_at' => now()->subMinutes(30), 'admin_alerted_at' => now()->subHour()])->id);
    $this->review = fn (User $by, string $id): Closure => function () use ($by, $id): string {
        app('auth')->forgetGuards();
        app()->forgetScopedInstances();
        $this->actingAs($by);
        app(AuditContext::class)->setActorRole('ML');
        app(ReviewEmergencyAccess::class)->handle($by, $id, EmergencyOutcome::NeedsFollowup, 'Nobody had asked for this record, look into it.', IncidentSeverity::cases()[0]);

        return 'ok';
    };
    $this->count = fn (string $table, array $where): int => $this->pair->on(fn (): int => DB::table($table)->where($where)->count());
});

afterEach(fn () => $this->pair->down());

it('opens one window by two presses, and tells everybody once', function (string $level): void {
    $answer = $this->pair->raceThenAgain($level, $this->open, $this->open);

    expect($answer['error'])->toBeNull()->and($answer['waited'])->toBeTrue()
        ->and(($this->count)('emergency_accesses', ['person_id' => $this->person->id]))->toBe(1)
        ->and(($this->count)('notifications', ['template_key' => 'staff.emergency_access', 'user_id' => $this->admin->id]))->toBe(1);
})->with(RacePair::LEVELS);

it('is judged by one of two readers, with one incident', function (string $level): void {
    $id = ($this->ended)();
    $answer = $this->pair->raceThenAgain($level, ($this->review)($this->lead, $id), ($this->review)($this->admin, $id));

    expect($answer['error'])->toBe('emergency_reviewed')->and($answer['waited'])->toBeTrue()
        ->and($this->pair->on(fn (): ?string => EmergencyAccess::query()->findOrFail($id)->reviewed_by))->toBe($this->lead->id)
        ->and(($this->count)('incidents', ['person_id' => $this->person->id]))->toBe(1);
})->with(RacePair::LEVELS);

it('marks a window as told in one of two runs', function (string $level): void {
    $id = ($this->ended)();
    $tell = function () use ($id): string {
        app()->forgetScopedInstances();

        return DB::transaction(fn (): string => app(EmergencyReviews::class)->told($id) === null ? 'nothing' : 'told');
    };
    $answer = $this->pair->raceThenAgain($level, $tell, $tell);

    expect($answer['error'])->toBeNull()->and($answer['value'])->toBe('nothing');
})->with(RacePair::LEVELS);
