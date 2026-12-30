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
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\CallScene;
use Tests\Support\FlowsFixtures;
use Tests\Support\SupportFixtures;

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

/** @return array<string, mixed>|null what the page of the case says about the recording */
function complaint16_prop(User $staff, Complaint $case): ?array
{
    app()->forgetScopedInstances();
    $isConsole = $staff->account_kind === 'doctor';
    $props = SupportFixtures::page($staff, ($isConsole ? '/console/shift-complaints/' : '/admin/complaints/').$case->id);

    return $props['recording'];
}

it('shows the door to the recording on the page of the case, to the one who handles it alone', function (): void {
    $id = Recording::query()->sole()->id;
    $case = ($this->filed)();
    $admin = AccessFixtures::staff(['ADM']);
    expect(complaint16_prop($this->staff, $case))->toMatchArray(['open' => "/admin/recordings/{$id}/open", 'close' => "/admin/recordings/{$id}/close", 'hasPicture' => false])
        ->and(complaint16_prop($this->staff, $case)['stepUp'])->toHaveKeys(['url', 'method', 'minutes'])
        ->and(complaint16_prop($admin, $case))->toBeNull();

    $case->update(['assigned_to' => $admin->id]);
    expect(complaint16_prop($admin, $case))->toMatchArray(['hasPicture' => true]);
});

it('leads the supervisor of the shift to the address of the console', function (): void {
    $lead = FlowsFixtures::login(['DOC', 'SUP']);
    // The shift that this supervisor ran, and the consult was on it.
    $shift = CalendarFixtures::shift([CalendarFixtures::doctor()], '2027-01-14 10:00', '2027-01-14 14:00');
    DB::table('doctors')->where('id', DB::table('duty_shift_members')->where('duty_shift_id', $shift)->where('role', 'supervisor')->value('doctor_id'))->update(['user_id' => $lead->id]);
    DB::table('consults')->where('id', $this->scene->consultId)->update(['duty_shift_id' => $shift]);
    $case = ($this->filed)(['consult_id' => null, 'booking_id' => $this->scene->bookingId, 'assigned_to' => $lead->id]);
    expect(complaint16_prop($lead, $case))->toMatchArray(['open' => '/console/recordings/'.Recording::query()->sole()->id.'/open', 'hasPicture' => false]);
});

it('shows no door without a recording that can be heard, or for a question about money', function (Closure $change): void {
    $case = ($this->filed)();
    $change($case);
    expect(complaint16_prop($this->staff, $case))->toBeNull();
})->with([
    'still being sealed' => [fn () => Recording::query()->sole()->update(['status' => 'processing'])],
    'about money' => [fn (Complaint $case) => $case->update(['category' => 'payment'])],
    'no visit' => [fn (Complaint $case) => $case->update(['consult_id' => null, 'booking_id' => null])],
]);
