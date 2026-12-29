<?php

declare(strict_types=1);

use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Doctors\Jobs\DeleteApplicationFilesJob;
use App\Modules\Foundation\Support\AuthProblem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ApplicationErasureFixtures as Erasing;
use Tests\Support\ApplyFixtures;
use Tests\Support\FactorsFixtures;

/*
 * A person takes the own application back before it was ever sent (plan-WP-11 decisions 4 and 11): the PIN, the erasure of
 * decision 58, and the browser is signed out.
 */

const WP11_WITHDRAW = '/console/application/withdraw';

beforeEach(function (): void {
    ApplyFixtures::boot();
    ApplyFixtures::templates(Erasing::KEPT, Erasing::FILES_LEFT);
});

afterEach(function (): void {
    ApplyFixtures::forgetObjects();
});

it('erases the draft and its login after the right PIN, and signs out', function (): void {
    $made = Erasing::everywhere('draft');
    $doctor = $made['doctor'];
    ApplyFixtures::signIn($doctor);
    Queue::fake([DeleteApplicationFilesJob::class]);

    ApplyFixtures::send('POST', WP11_WITHDRAW, ['pin' => FactorsFixtures::PIN])->assertStatus(303)->assertRedirect('/console/sign-in');

    expect(Erasing::isErased($doctor))->toBeTrue()
        ->and(DB::table('users')->where('id', $doctor->user_id)->value('status'))->toBe('erased')
        ->and(DB::table('doctor_credentials')->where('doctor_id', $doctor->id)->count())->toBe(0)
        ->and(auth('web')->check())->toBeFalse();
    $log = DB::table('deletion_logs')->where('data_type', 'doctors')->where('record_id', $doctor->id)->sole();
    expect([$log->trigger, $log->rule_key])->toBe(['data_rights', 'doctors.application.withdrawn']);
    Queue::assertPushed(DeleteApplicationFilesJob::class, 1);

    // The browser holds nothing that still opens a page.
    ApplyFixtures::page('/console/application')->assertRedirect();
});

it('erases nothing with a wrong PIN, counts it, and answers in one form', function (): void {
    $doctor = Erasing::application('draft');
    ApplyFixtures::signIn($doctor);

    ApplyFixtures::send('POST', WP11_WITHDRAW, ['pin' => FactorsFixtures::OTHER_PIN])->assertStatus(303)->assertRedirect('/console/application');

    expect(Erasing::isErased($doctor))->toBeFalse()
        ->and(session(AuthProblem::FLASH)['code'] ?? null)->toBe('pin_invalid')
        ->and(FactorsFixtures::events($doctor->user, 'pin_failed'))->toHaveCount(1)
        ->and(auth('web')->check())->toBeTrue();
    // The typed PIN is nowhere in the session.
    expect(json_encode(session()->all(), JSON_THROW_ON_ERROR))->not->toContain(FactorsFixtures::OTHER_PIN);
});

it('needs a PIN', function (): void {
    $doctor = Erasing::application('draft');
    ApplyFixtures::signIn($doctor);

    ApplyFixtures::send('POST', WP11_WITHDRAW)->assertStatus(303);

    expect(ApplyFixtures::errors())->toHaveKey('pin')->and(Erasing::isErased($doctor))->toBeFalse();
});

it('is closed once the application was sent, whatever became of it', function (string $status, int $answer): void {
    $doctor = Erasing::application($status);
    ApplyFixtures::signIn($doctor);

    ApplyFixtures::send('POST', WP11_WITHDRAW, ['pin' => FactorsFixtures::PIN])->assertStatus($answer);

    expect(Erasing::isErased($doctor))->toBeFalse();
})->with([
    // Back to the page that says where it stands; one that is open again (sent back, or rejected long ago) never had this button, so there it is not found.
    'applied' => ['applied', 303], 'under_review' => ['under_review', 303], 'changes_requested' => ['changes_requested', 404], 'rejected' => ['rejected', 404],
    'approved' => ['approved', 303], 'suspended' => ['suspended', 303], 'left' => ['left', 303],
]);

it('says only that it cannot be erased yet when a patient with this number is on hold', function (): void {
    $doctor = Erasing::application('draft');
    $patient = Erasing::patientWithTheNumberOf($doctor->user);
    LegalHold::factory()->create(['person_id' => DB::table('persons')->where('user_id', $patient->id)->value('id')]);
    ApplyFixtures::signIn($doctor);

    ApplyFixtures::send('POST', WP11_WITHDRAW, ['pin' => FactorsFixtures::PIN])->assertStatus(303)->assertRedirect('/console/application');

    expect(ApplyFixtures::errors())->toBe(['form' => ApplyFixtures::words('not_erased_yet')])
        ->and(__('doctors.problem.not_erased_yet', [], 'en'))->toBe('Your application cannot be erased yet. Nothing was deleted. Please contact us.')
        ->and(__('doctors.problem.not_erased_yet', [], 'bn'))->not->toContain('রোগী')->not->toContain('আটক')
        ->and(Erasing::isErased($doctor))->toBeFalse()
        ->and(auth('web')->check())->toBeTrue();
});

it('leaves a patient login of the same number as it was', function (): void {
    $doctor = Erasing::application('draft');
    $patient = Erasing::patientWithTheNumberOf($doctor->user);
    FactorsFixtures::device($patient, current: false);
    $before = Erasing::rowText('users', $patient->id);
    ApplyFixtures::signIn($doctor);

    ApplyFixtures::send('POST', WP11_WITHDRAW, ['pin' => FactorsFixtures::PIN])->assertStatus(303);

    expect(Erasing::isErased($doctor))->toBeTrue()
        ->and(Erasing::rowText('users', $patient->id))->toBe($before)
        ->and(DB::table('device_sessions')->where('user_id', $patient->id)->whereNull('revoked_at')->count())->toBe(1);
});

it('is offered on the page of a draft only', function (): void {
    ApplyFixtures::signIn(Erasing::application('draft'));
    expect(ApplyFixtures::props('/console/application', 'console/application/form')['actions']['withdraw'])->toEndWith(WP11_WITHDRAW);

    ApplyFixtures::signIn(Erasing::application('changes_requested'));
    expect(ApplyFixtures::props('/console/application', 'console/application/form')['actions']['withdraw'])->toBeNull();
});
