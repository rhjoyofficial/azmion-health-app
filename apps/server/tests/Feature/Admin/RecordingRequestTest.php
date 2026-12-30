<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Admin\Actions\Recordings\RecordingRequests;
use App\Modules\Admin\Models\RecordingRequest;
use App\Modules\Admin\Support\CasesOfRecordings;
use App\Modules\Admin\Support\ReviewRefused;
use App\Modules\Calls\Models\Recording;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;

uses(RefreshDatabase::class);

/* plan-WP-16 decision 36: a recording after its time is asked for, decided by one person of the office and delivered by another. */

function request16_code(Closure $do): ?string
{
    try {
        $do();
    } catch (ReviewRefused $refused) {
        return $refused->problem;
    }

    return null;
}

it('goes from the question to a new window of three days, and closes by itself', function (): void {
    $user = User::factory()->create();
    $recording = Recording::factory()->create();
    $requests = app(RecordingRequests::class);
    $request = $requests->ask($user, $recording->id, 'I forgot what the doctor said about the tablets.');
    expect(DB::table('recording_requests')->value('reason_enc'))->not->toContain('tablets')
        ->and(request16_code(fn () => $requests->ask($user, $recording->id, 'Once more, please.')))->toBe('request_open');

    $lead = AccessFixtures::staff(['ML']);
    expect(request16_code(fn () => $requests->deliver($lead, $request->id)))->toBe('already_decided');
    $requests->decide($lead, $request->id, true, 'Own consult, no reason against it');
    expect(request16_code(fn () => $requests->decide($lead, $request->id, false, 'Changed my mind')))->toBe('already_decided')
        ->and(app(CasesOfRecordings::class)->deliveredTo($recording->id))->toBeNull();

    $requests->deliver(AccessFixtures::staff(['OPS']), $request->id);
    $window = app(CasesOfRecordings::class)->deliveredTo($recording->id);
    expect($window?->requestId)->toBe($request->id)->and((int) round(now()->diffInHours($window?->until)))->toBe(72)
        ->and(DB::table('notifications')->where('user_id', $user->id)->where('template_key', 'recording.request_ready')->count())->toBe(1);

    $this->travel(73)->hours();
    expect(app(CasesOfRecordings::class)->deliveredTo($recording->id))->toBeNull()->and($requests->closeOld())->toBe(1)
        ->and($request->refresh()->status)->toBe('closed')->and(request16_code(fn () => $requests->ask($user, $recording->id, 'I need it once more.')))->toBeNull();
});

it('tells whoever asked when it is refused, and nobody decides about their own', function (): void {
    $staff = AccessFixtures::staff(['ML']);
    $requests = app(RecordingRequests::class);
    $own = RecordingRequest::factory()->create(['requested_by' => $staff->id]);
    expect(request16_code(fn () => $requests->decide($staff, $own->id, true, 'It is mine')))->toBe('own_request');

    $other = RecordingRequest::factory()->create();
    $requests->decide($staff, $other->id, false, 'The recording is part of a court case');
    expect($other->refresh()->status)->toBe('rejected')->and(DB::table('notifications')->where('user_id', $other->requested_by)->where('template_key', 'recording.request_refused')->count())->toBe(1);
});
