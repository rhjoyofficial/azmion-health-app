<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Calls\Contracts\RecordingBasis;
use App\Modules\Calls\Enums\CaseKind;
use App\Modules\Calls\Enums\CopyKind;
use App\Modules\Calls\Models\Recording;
use App\Modules\Calls\Support\MayWatch;
use App\Modules\Calls\Support\WatchPass;
use App\Modules\Support\Models\Complaint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\AccessFixtures;
use Tests\Support\CallScene;

uses(RefreshDatabase::class);

/*
 * plan-WP-16 decision 33 with plan-WP-15 decision 28: an open complaint about a consult opens its recording to the one person who handles
 * it, and to nobody else of the same role; and it keeps the recording. A question about money does neither.
 */

function complaint16_pass(User $staff, Complaint $case, string $why = 'the patient complained'): ?WatchPass
{
    app()->forgetScopedInstances();

    return app(MayWatch::class)->asStaff($staff, Recording::query()->sole(), CaseKind::Complaint, $case->id, $why);
}

function complaint16_keeps(CallScene $scene): bool
{
    app()->forgetScopedInstances();

    return app(RecordingBasis::class)->keeps($scene->consultId, Recording::query()->sole()->id);
}

beforeEach(function (): void {
    $this->scene = CallScene::booked();
    $this->scene->talking(60);
    Recording::factory()->create(['consult_id' => $this->scene->consultId, 'status' => 'ready']);
    $this->staff = AccessFixtures::staff(['OPS']);
    $this->filed = fn (array $with = []): Complaint => Complaint::factory()->create(['consult_id' => $this->scene->consultId, 'category' => 'doctor_conduct', 'assigned_to' => $this->staff->id, ...$with]);
});

it('opens for the one who handles the case, and for nobody else of the office', function (): void {
    $case = ($this->filed)();
    $admin = AccessFixtures::staff(['ADM']);
    expect(complaint16_pass($this->staff, $case)?->kind)->toBe(CopyKind::Sound)
        ->and(complaint16_pass($admin, $case))->toBeNull();

    $case->update(['assigned_to' => $admin->id]);
    expect(complaint16_pass($this->staff, $case))->toBeNull()
        ->and(complaint16_pass($admin, $case)?->kind)->toBe(CopyKind::Full);
});

it('counts a case that names only the visit', function (): void {
    $visit = ($this->filed)(['consult_id' => null, 'booking_id' => $this->scene->bookingId]);
    expect(complaint16_pass($this->staff, $visit))->not->toBeNull()->and(complaint16_keeps($this->scene))->toBeTrue();
});

it('gives nothing and keeps nothing for a question about money or about the app', function (string $category): void {
    $case = ($this->filed)(['category' => $category]);
    expect(complaint16_pass($this->staff, $case))->toBeNull()->and(complaint16_keeps($this->scene))->toBeFalse();
})->with(['payment', 'technical']);

it('says nothing about the case of another consult', function (): void {
    $case = ($this->filed)(['consult_id' => null, 'booking_id' => null]);
    expect(complaint16_pass($this->staff, $case))->toBeNull()->and(complaint16_keeps($this->scene))->toBeFalse();
});

it('keeps the recording until the case is closed, also after our answer, but opens it no more once we have answered', function (): void {
    $case = ($this->filed)();
    $case->update(['status' => 'resolved', 'resolution_enc' => 'We have spoken with everybody.', 'resolved_at' => now()]);
    expect(complaint16_keeps($this->scene))->toBeTrue()->and(complaint16_pass($this->staff, $case))->toBeNull();
    $case->update(['status' => 'closed', 'closed_at' => now()]);
    expect(complaint16_keeps($this->scene))->toBeFalse();
});

it('still asks for a reason', function (): void {
    expect(complaint16_pass($this->staff, ($this->filed)(), 'short'))->toBeNull();
});

it('opens by each of two cases of the same person, and the log names the one that was used', function (): void {
    $cases = [($this->filed)(), ($this->filed)(['category' => 'privacy'])];
    foreach ($cases as $case) {
        expect(complaint16_pass($this->staff, $case)?->caseId)->toBe($case->id);
    }
});
