<?php

declare(strict_types=1);

use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Calls\Jobs\ForgetInvitedNumbersJob;
use App\Modules\Calls\Models\CallInvite;
use App\Modules\Calls\Models\Consult;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\Support\CallScene;
use Tests\Support\MessageFixtures;
use Tests\Support\PeopleFixtures;

uses(RefreshDatabase::class);

/*
 * plan-WP-16, beside the call 18: the number of somebody who was invited into a call is needed for that call. Some days after the
 * consult is over it goes, whether they came or not: every night, one line in the log of deletions for each.
 */

beforeEach(function (): void {
    $this->scene = CallScene::booked();
    $number = fn (): array => ['consult_id' => $this->scene->consultId, 'invited_by' => $this->scene->patient->id, 'phone_hash' => random_bytes(32), 'phone_last3' => '123'];
    $this->guest = PeopleFixtures::patient('Uncle Kamal')[0];
    $this->came = CallInvite::factory()->create([...$number(), 'invited_user_id' => $this->guest->id, 'accepted_at' => $this->scene->clock->now(), 'terms_version' => 1]);
    $this->never = CallInvite::factory()->create([...$number(), 'invited_user_id' => null]);
});

/** The call was held and the consult is closed now. */
function forget16_close(CallScene $scene): void
{
    $scene->talking(15);
    $now = $scene->clock->now();
    DB::table('consults')->where('id', $scene->consultId)->update(['status' => 'ended', 'ended_at' => $now, 'service_outcome' => 'enough']);
    DB::table('consults')->where('id', $scene->consultId)->update(['status' => 'closed', 'closed_at' => $now, 'checklist_done_at' => $now, 'close_kind' => 'no_prescription', 'closed_by' => $scene->doctorLogin->id, 'close_reason_enc' => Crypt::encryptString('Advice was enough')]);
}

/** @return list<string|null> the last digits that are left, of the one who came and of the one who never did (absent: the row is gone) */
function forget16_night(CallScene $scene, string $later = '0 seconds'): array
{
    $scene->clock->advance($later);
    app()->forgetScopedInstances();
    app()->call([new ForgetInvitedNumbersJob, 'handle']);

    return CallInvite::query()->orderByRaw('invited_user_id IS NULL')->pluck('phone_last3')->all();
}

/** @return list<array{string, string, string, string|null}> */
function forget16_log(): array
{
    return DB::table('deletion_logs')->where('trigger', 'retention')->orderBy('method')->get()
        ->map(fn (object $row): array => [$row->data_type, $row->method, "{$row->rule_key} {$row->rule_value}", $row->person_id])->all();
}

it('empties the number of whoever came and takes the invitation nobody took, seven days after the consult was closed', function (): void {
    expect(forget16_night($this->scene, '1 minute'))->toBe(['123', '123']);
    forget16_close($this->scene);
    expect(forget16_night($this->scene, '6 days 23 hours'))->toBe(['123', '123'])->and(forget16_log())->toBe([]);

    expect(forget16_night($this->scene, '1 hour'))->toBe([null])
        ->and($this->came->refresh()->only(['phone_hash', 'phone_last3', 'invited_user_id']))->toBe(['phone_hash' => null, 'phone_last3' => null, 'invited_user_id' => $this->guest->id])
        ->and(forget16_log())->toBe([
            ['call_invites', 'anonymised', 'calls.invite_number_days 7', $this->scene->person->id], ['call_invites', 'deleted', 'calls.invite_number_days 7', $this->scene->person->id],
        ])
        ->and(DB::table('deletion_logs')->pluck('record_id')->sort()->values()->all())->toBe(collect([$this->came->id, $this->never->id])->sort()->values()->all())
        // The next night finds nothing.
        ->and(forget16_night($this->scene, '1 day'))->toBe([null])->and(forget16_log())->toHaveCount(2);
});

it('goes by the setting', function (): void {
    MessageFixtures::setting('calls.invite_number_days', 2);
    forget16_close($this->scene);

    expect(forget16_night($this->scene, '47 hours'))->toBe(['123', '123'])->and(forget16_night($this->scene, '1 hour'))->toBe([null]);
});

it('does the same for a consult that was called off, which nobody ever closes', function (): void {
    Consult::query()->whereKey($this->scene->consultId)->update(['status' => 'cancelled', 'updated_at' => $this->scene->clock->now()]);

    expect(forget16_night($this->scene, '6 days'))->toBe(['123', '123'])->and(forget16_night($this->scene, '1 day'))->toBe([null]);
});

it('leaves the numbers of a consult that is over and not closed, and of a patient under a legal hold', function (): void {
    $this->scene->talking(15);
    DB::table('consults')->where('id', $this->scene->consultId)->update(['status' => 'ended', 'ended_at' => $this->scene->clock->now(), 'service_outcome' => 'enough']);
    expect(forget16_night($this->scene, '20 days'))->toBe(['123', '123']);
    $now = $this->scene->clock->now();
    DB::table('consults')->where('id', $this->scene->consultId)->update(['status' => 'closed', 'closed_at' => $now, 'checklist_done_at' => $now, 'close_kind' => 'no_prescription', 'closed_by' => $this->scene->doctorLogin->id, 'close_reason_enc' => Crypt::encryptString('Advice was enough')]);
    $hold = LegalHold::factory()->create(['person_id' => $this->scene->person->id]);
    expect(forget16_night($this->scene, '8 days'))->toBe(['123', '123']);
    $hold->forceFill(['released_at' => now(), 'released_by' => $hold->placed_by, 'release_reason' => 'The case is closed'])->save();

    expect(forget16_night($this->scene))->toBe([null]);
});

it('runs once a night at 03:55 Dhaka, one run at a time', function (): void {
    $events = array_values(array_filter(app(Schedule::class)->events(), fn (Event $event): bool => $event->description === ForgetInvitedNumbersJob::class));

    expect($events)->toHaveCount(1)->and($events[0]->expression)->toBe('55 3 * * *')->and((string) $events[0]->timezone)->toBe('Asia/Dhaka')
        ->and($events[0]->withoutOverlapping)->toBeTrue();
});
