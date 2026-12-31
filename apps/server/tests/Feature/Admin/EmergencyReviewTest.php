<?php

declare(strict_types=1);

use App\Core\Audit\AuditContext;
use App\Models\User;
use App\Modules\Admin\Actions\Emergency\ReviewEmergencyAccess;
use App\Modules\Admin\Models\Incident;
use App\Modules\Admin\Support\IncidentSeverity;
use App\Modules\Admin\Support\ReviewRefused;
use App\Modules\DoctorPortal\Jobs\LateEmergencyReviewsJob;
use App\Modules\DoctorPortal\Jobs\TellOfEmergencyAccessJob;
use App\Modules\Foundation\Models\EmergencyAccess;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\EmergencyOutcome;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\AlertFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\FactorsFixtures;
use Tests\Support\MessageFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures;
use Tests\Support\PeopleFixtures;

/*
 * Somebody looks at every emergency access (plan-WP-19 decision 23, AD-30): never the human who opened it, once, and after it has ended. What
 * is late is told every day, and the patient's side is told when the window has ended.
 */

const REVIEW_NOTE = 'The allergies were not needed for this question.';

beforeEach(function (): void {
    $this->clock = AlertFixtures::boot();
    $this->lead = FactorsFixtures::user(['ML'], kind: 'staff');
    [$this->user, $this->person] = PeopleFixtures::patient('Rahima Begum');
    [$this->shift, $this->doctor] = AlertFixtures::duty();
    // Opened an hour ago for 30 minutes, unless said otherwise.
    $this->access = function (array $values = []): EmergencyAccess {
        $at = $this->clock->now()->subHour();

        return EmergencyAccess::factory()->create(['user_id' => $this->doctor->id, 'person_id' => $this->person->id, 'reason' => 'The patient fainted, I need the allergies.',
            'opened_at' => $at, 'expires_at' => $at->addMinutes(30), 'admin_alerted_at' => $at, ...$values]);
    };
    // What it answered: 'ok', the code of the refusal, 'not found' or 'no key'.
    $this->review = function (User $by, string $id, EmergencyOutcome $outcome = EmergencyOutcome::Justified, ?string $note = null, ?IncidentSeverity $severity = null): string {
        app('auth')->forgetGuards();
        app()->forgetScopedInstances();
        $this->actingAs($by);
        app(AuditContext::class)->setActorRole('ML');
        try {
            app(ReviewEmergencyAccess::class)->handle($by, $id, $outcome, $note, $severity);

            return 'ok';
        } catch (NotFoundHttpException) {
            return 'not found';
        } catch (AuthorizationException) {
            return 'no key';
        } catch (ReviewRefused $refused) {
            return $refused->problem;
        }
    };
    $this->told = fn (string $key): array => DB::table('notifications')->where('template_key', $key)->orderBy('user_id')->pluck('user_id')->all();
    $this->run = fn (string $job) => app()->call([new $job, 'handle']);
});

it('is judged once, with a note that is sealed and stands in no log', function (): void {
    $access = ($this->access)();
    expect(($this->review)($this->lead, $access->id, EmergencyOutcome::NotJustified, '  '.REVIEW_NOTE.' '))->toBe('ok');

    $row = $access->fresh();
    expect($row->only(['reviewed_by', 'review_outcome', 'review_note_enc']))->toBe(['reviewed_by' => $this->lead->id, 'review_outcome' => 'not_justified', 'review_note_enc' => REVIEW_NOTE])
        ->and($row->reviewed_at?->equalTo($this->clock->now()))->toBeTrue()
        ->and((string) DB::table('emergency_accesses')->value('review_note_enc'))->not->toContain('allergies')
        ->and(DB::table('audit_logs')->where('action', 'emergency_access.reviewed')->where('subject_id', $access->id)->count())->toBe(1)
        ->and((string) DB::table('audit_logs')->where('action', 'emergency_access.reviewed')->value('after'))->toContain('not_justified')->not->toContain('allergies')
        ->and(($this->review)(FactorsFixtures::user(['ADM'], kind: 'staff'), $access->id))->toBe('emergency_reviewed')
        ->and($access->fresh()->review_outcome)->toBe('not_justified')->and(Incident::query()->count())->toBe(0);
});

it('is refused, and changes nothing', function (string $answer, Closure $try): void {
    $access = ($this->access)();

    expect($try->call($this, $access))->toBe($answer)->and($access->fresh()->reviewed_at)->toBeNull()->and(Incident::query()->count())->toBe(0);
})->with([
    'by who opened it' => ['emergency_own', function (EmergencyAccess $access): string {
        $opener = FactorsFixtures::user(['ADM'], kind: 'staff');
        $own = ($this->access)(['user_id' => $opener->id]);

        return ($this->review)($opener, $own->id);
    }],
    'by the office login of the same phone' => ['emergency_own', function (EmergencyAccess $access): string {
        [$atHome] = PeopleFixtures::patient('At Home');
        PayFixtures::samePhone($this->lead, $atHome);
        PayFixtures::samePhone($this->doctor, $atHome);

        return ($this->review)($this->lead->refresh(), $access->id);
    }],
    'by an office worker' => ['no key', fn (EmergencyAccess $access): string => ($this->review)(FactorsFixtures::user(['OPS'], kind: 'staff'), $access->id)],
    'by the patient' => ['no key', fn (EmergencyAccess $access): string => ($this->review)($this->user, $access->id)],
    'one nobody knows' => ['not found', fn (): string => ($this->review)($this->lead, (string) Str::uuid7())],
    'that is no id' => ['not found', fn (): string => ($this->review)($this->lead, 'abc')],
    'not right, without a word why' => ['emergency_note', fn (EmergencyAccess $access): string => ($this->review)($this->lead, $access->id, EmergencyOutcome::NotJustified)],
    'to look into, with a word too few' => ['emergency_note', fn (EmergencyAccess $access): string => ($this->review)($this->lead, $access->id, EmergencyOutcome::NeedsFollowup, 'too short', IncidentSeverity::Low)],
    'to look into, without how bad' => ['emergency_severity', fn (EmergencyAccess $access): string => ($this->review)($this->lead, $access->id, EmergencyOutcome::NeedsFollowup, REVIEW_NOTE)],
]);

it('waits until the window has ended, because the doctor may still read', function (): void {
    $access = ($this->access)(['opened_at' => $this->clock->now(), 'expires_at' => $this->clock->now()->addMinutes(30)]);
    expect(($this->review)($this->lead, $access->id))->toBe('emergency_still_open');
    $this->clock->advance('PT30M');

    expect(($this->review)($this->lead, $access->id))->toBe('ok');
});

it('makes an incident of what must be looked into, on this patient, and all of it or nothing', function (): void {
    $access = ($this->access)();
    expect(($this->review)($this->lead, $access->id, EmergencyOutcome::NeedsFollowup, REVIEW_NOTE, IncidentSeverity::Moderate))->toBe('ok');

    $incident = Incident::query()->sole();
    expect($incident->only(['category', 'severity', 'person_id', 'reported_by', 'status', 'description_enc']))->toBe(['category' => 'emergency_access', 'severity' => 'moderate',
        'person_id' => $this->person->id, 'reported_by' => $this->lead->id, 'status' => 'reported', 'description_enc' => REVIEW_NOTE])
        ->and((string) DB::table('audit_logs')->where('action', 'emergency_access.reviewed')->value('after'))->toContain($incident->number);

    $second = ($this->access)();
    DeletionFixtures::off($this->person);
    DB::table('persons')->where('id', $this->person->id)->update(['erased_at' => now()]);
    expect(($this->review)($this->lead, $second->id, EmergencyOutcome::NeedsFollowup, REVIEW_NOTE, IncidentSeverity::Low))->toBe('incident_erased')
        ->and($second->fresh()->reviewed_at)->toBeNull();
});

it('shows what waits, the oldest first, with who, for whom, why and what was opened, and the own one without its words', function (): void {
    $first = ($this->access)(['opened_at' => $this->clock->now()->subHours(30), 'expires_at' => $this->clock->now()->subHours(29)]);
    $second = ($this->access)();
    ($this->access)(['reviewed_by' => $this->lead->id, 'reviewed_at' => now(), 'review_outcome' => 'justified']);
    $own = ($this->access)(['user_id' => $this->lead->id, 'opened_at' => $this->clock->now()->subMinutes(10), 'expires_at' => $this->clock->now()->addMinutes(20)]);
    foreach (['emergency_accesses', 'prescriptions', 'prescriptions', 'vault_items'] as $what) {
        DB::table('access_logs')->insert(['occurred_at' => $second->opened_at->addMinute(), 'user_id' => $this->doctor->id, 'role' => 'DUT', 'person_id' => $this->person->id,
            'subject_type' => $what, 'subject_id' => (string) Str::uuid7(), 'basis' => 'emergency', 'emergency_access_id' => $second->id]);
    }
    OfficeFixtures::signIn($this->lead, Surface::Admin);
    $page = OfficeFixtures::visit('/admin/emergency-access')->assertOk()->viewData('page');
    $rows = $page['props']['accesses']['data'];

    expect($page['component'])->toBe('admin/emergency-access')->and(array_column($rows, 'accessId'))->toBe([$first->id, $second->id, $own->id])
        ->and(array_column($rows, 'isLate'))->toBe([true, false, false])
        ->and($rows[1])->toMatchArray(['patient' => 'Rahima Begum', 'reason' => 'The patient fainted, I need the allergies.', 'role' => 'duty_doctor', 'place' => 'consult',
            'seen' => ['record' => 1, 'prescriptions' => 2, 'papers' => 1], 'isOwn' => false, 'reviewUrl' => url("/admin/emergency-access/{$second->id}/review")])
        ->and($rows[1]['doctor'])->not->toBe('')
        ->and($rows[2])->toMatchArray(['isOwn' => true, 'patient' => '', 'reason' => '', 'reviewUrl' => null])
        // Who read the name of the patient here stands in the access log; the own row showed none.
        ->and(DB::table('access_logs')->where('user_id', $this->lead->id)->where('basis', 'staff_permission')->pluck('subject_id')->sort()->values()->all())->toBe(collect([$first->id, $second->id])->sort()->values()->all());
});

it('tells what is late every day once, never the human who opened it, and shows the number at home', function (): void {
    $admin = FactorsFixtures::user(['ADM'], kind: 'staff');
    ($this->access)(['opened_at' => $this->clock->now()->subHours(24)->addSecond()]);
    ($this->run)(LateEmergencyReviewsJob::class);
    expect(($this->told)('staff.emergency_access_late'))->toBe([]);

    $this->clock->advance('PT1S');
    ($this->run)(LateEmergencyReviewsJob::class);
    ($this->run)(LateEmergencyReviewsJob::class);
    expect(($this->told)('staff.emergency_access_late'))->toEqualCanonicalizing([$admin->id, $this->lead->id]);
    $home = function (User $who): mixed {
        app()->forgetScopedInstances();
        OfficeFixtures::signIn($who, Surface::Admin);

        return OfficeFixtures::visit('/admin')->assertOk()->viewData('page')['props']['lateEmergencies'];
    };
    expect($home($admin))->toBe(['count' => 1, 'url' => '/admin/emergency-access'])->and($home(FactorsFixtures::user(['OPS'], kind: 'staff')))->toBeNull();

    $this->clock->advance('P1D');
    ($this->run)(LateEmergencyReviewsJob::class);
    expect(($this->told)('staff.emergency_access_late'))->toHaveCount(4);

    [$atHome] = PeopleFixtures::patient('At Home');
    PayFixtures::samePhone($admin, $atHome);
    PayFixtures::samePhone($this->doctor, $atHome);
    $this->clock->advance('P1D');
    ($this->run)(LateEmergencyReviewsJob::class);
    expect(($this->told)('staff.emergency_access_late'))->toHaveCount(5);
});

it('tells the own side of the patient once, when the window has ended, and no caregiver', function (): void {
    $carer = BookingFixtures::caregiver($this->person, ['bookings', 'vault_all']);
    $access = ($this->access)(['opened_at' => $this->clock->now(), 'expires_at' => $this->clock->now()->addMinutes(30)]);
    ($this->run)(TellOfEmergencyAccessJob::class);
    expect(($this->told)('record.emergency_opened'))->toBe([]);

    $this->clock->advance('PT30M');
    ($this->run)(TellOfEmergencyAccessJob::class);
    ($this->run)(TellOfEmergencyAccessJob::class);
    expect(($this->told)('record.emergency_opened'))->toBe([$this->user->id])->not->toContain($carer->id)
        ->and($access->fresh()->patient_notified_at)->not->toBeNull()
        ->and((string) json_encode(DB::table('notifications')->get()))->not->toContain('fainted');
});

it('tells nobody while the setting says no', function (): void {
    MessageFixtures::setting('access.emergency_notify_patient', false);
    $access = ($this->access)();
    ($this->run)(TellOfEmergencyAccessJob::class);

    expect(($this->told)('record.emergency_opened'))->toBe([])->and($access->fresh()->patient_notified_at)->toBeNull();
});
