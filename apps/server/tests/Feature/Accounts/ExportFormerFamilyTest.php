<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Jobs\ExportDataJob;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use App\Modules\Foundation\Models\ExportJob;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AccessFixtures;
use Tests\Support\AccountsPagesContract;
use Tests\Support\PeopleFixtures;
use Tests\Support\RightsFixtures;

/*
 * plan-WP-08, lead's decisions after review RW8D1 (H1): an export that operations opened for a dependant removed past the
 * restore window reaches the family. The managers with an active login of the group the person was removed from see that one
 * request, hear when it is ready and take it under the same guards as any other export; nobody else does, and a staff
 * account never gets that notice.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

afterEach(function (): void {
    RightsFixtures::cleanFiles();
});

/**
 * A child with two managers, removed 31 days ago.
 *
 * @return array{0: User, 1: User, 2: FamilyGroup, 3: Person, 4: Person} the two managers, the group, the child, the person of the second manager
 */
function xffRemoved(): array
{
    [$father, , $group, $child] = RightsFixtures::family();
    [$aunt, $own] = PeopleFixtures::patient('Salma Khatun');
    PeopleFixtures::adult($group, $own);
    RightsFixtures::remove($father, $group, $child);
    test()->clock->advance('31 days');

    return [$father, $aunt, $group, $child, $own];
}

/** Operations open a request of $type for the removed child. */
function xffOpen(User $ops, Person $child, string $type = 'export'): DataRightsRequest
{
    RightsFixtures::panel($ops, stepUp: true);
    PeopleFixtures::form('post', '/admin/data-requests', ['person_id' => $child->id, 'type' => $type, 'reason' => 'The father wrote to us on paper'], '/admin/data-requests')->assertSessionHasNoErrors();

    return DataRightsRequest::query()->where('person_id', $child->id)->where('type', $type)->latest('id')->firstOrFail();
}

function xffDownload(User $user, DataRightsRequest $request): int
{
    PeopleFixtures::web($user, stepUp: true);

    return PeopleFixtures::visit("/app/data-requests/{$request->id}/download")->getStatusCode();
}

/** @return list<array<string, mixed>> the rows of My data as $user sees them */
function xffRows(User $user): array
{
    PeopleFixtures::web($user);
    [$component, $props] = PeopleFixtures::page('/app/account/data-rights');
    expect(AccountsPagesContract::mismatches($component, $props))->toBe([]);

    return $props['requests']['data'];
}

it('shows the managers of the former group the one export operations opened, tells each of them once and gives them the file', function (): void {
    [$father, $aunt, , $child] = xffRemoved();
    $ops = AccessFixtures::staff(['OPS'], 'Ops One');

    $request = xffOpen($ops, $child);

    $job = ExportJob::query()->findOrFail($request->export_job_id);
    $rows = xffRows($father);
    expect($job->status)->toBe('ready')
        ->and(AccessFixtures::notices($father, 'accounts.export_ready'))->toBe(1)
        ->and(AccessFixtures::notices($aunt, 'accounts.export_ready'))->toBe(1)
        ->and(AccessFixtures::notices($ops, 'accounts.export_ready'))->toBe(0)
        ->and(array_column($rows, 'requestId'))->toBe([$request->id])
        ->and($rows[0]['person'])->toBe(['personId' => $child->id, 'name' => 'Tuni'])
        ->and($rows[0]['origin'])->toBe('operations')
        ->and($rows[0]['outcome'])->toBeNull()
        ->and($rows[0]['cancelUrl'])->toBeNull()
        ->and($rows[0]['downloadUrl'])->toBe("/app/data-requests/{$request->id}/download");

    PeopleFixtures::web($aunt, stepUp: true);
    $zip = RightsFixtures::unzip(PeopleFixtures::visit("/app/data-requests/{$request->id}/download")->assertOk()->streamedContent());

    $log = DB::table('access_logs')->where('person_id', $child->id)->where('user_id', $aunt->id)->where('subject_id', $request->id)->get();
    $audit = AccessFixtures::audits('export.downloaded');
    expect($zip['data.json'])->toContain('Tuni')
        ->and((int) $job->refresh()->download_count)->toBe(1)
        ->and($log)->toHaveCount(1)
        ->and($log[0]->basis)->toBe('acting_for')
        ->and($audit)->toHaveCount(1)
        ->and($audit[0]->actor_role)->toBe('FAD')
        ->and($audit[0]->acting_for_person_id)->toBe($child->id);
});

it('gives it to the app too: in the list of that person and as a file', function (): void {
    [$father, , , $child] = xffRemoved();
    $request = xffOpen(AccessFixtures::staff(['OPS'], 'Ops One'), $child);
    $headers = PeopleFixtures::app($father, stepUp: true);

    $list = PeopleFixtures::api('get', "/api/v1/profiles/{$child->id}/data-requests", [], $headers)->assertOk();
    PeopleFixtures::api('get', "/api/v1/me/data-requests/{$request->id}/download", [], $headers)->assertOk();

    expect(array_column($list->json('data'), 'id'))->toBe([$request->id])
        ->and($list->json('data.0.origin'))->toBe('operations')
        ->and((int) ExportJob::query()->findOrFail($request->export_job_id)->download_count)->toBe(1);
});

it('asks the former managers for the same step-up, cool-off, count and hours', function (string $case, int $status, string $code): void {
    [$father, , , $child] = xffRemoved();
    $request = xffOpen(AccessFixtures::staff(['OPS'], 'Ops One'), $child);
    if ($case === 'cool-off') {
        $father->forceFill(['pin_reset_at' => CarbonImmutable::now()->subHour()])->save();
    }
    if ($case === 'used up') {
        DB::table('export_jobs')->where('id', $request->export_job_id)->update(['download_count' => 3]);
    }
    if ($case === 'past its hour') {
        $this->clock->advance('24 hours');
    }

    PeopleFixtures::api('get', "/api/v1/me/data-requests/{$request->id}/download", [], PeopleFixtures::app($father, stepUp: $case !== 'no step-up'))
        ->assertStatus($status)->assertJsonPath('code', $code);
})->with([
    ['no step-up', 403, 'step_up_required'], ['cool-off', 403, 'cooloff_active'], ['used up', 410, 'export_gone'], ['past its hour', 410, 'export_gone'],
]);

it('shows, tells and gives nothing to anybody else', function (string $who): void {
    [$father, $aunt, $group, $child, $own] = xffRemoved();
    $ops = AccessFixtures::staff(['OPS'], 'Ops One');
    $other = match ($who) {
        'a manager who left the group' => $aunt,
        'an adult who may not manage' => (function () use ($group): User {
            [$user, $person] = PeopleFixtures::patient('Rafiq Mia');
            PeopleFixtures::adult($group, $person, manages: false);

            return $user;
        })(),
        'a manager of another family' => RightsFixtures::family('Jamal Uddin', 'Mitu')[0],
        'a stranger' => PeopleFixtures::patient('Stranger One')[0],
    };
    if ($who === 'a manager who left the group') {
        PeopleFixtures::web($aunt);
        $member = FamilyMember::query()->where('person_id', $own->id)->whereNull('left_at')->sole();
        PeopleFixtures::form('delete', "/app/family/{$group->id}/members/{$member->id}", [], '/app/family')->assertStatus(303)->assertSessionHasNoErrors();
    }

    $request = xffOpen($ops, $child);

    expect(AccessFixtures::notices($other, 'accounts.export_ready'))->toBe(0)
        ->and(xffRows($other))->toBe([])
        ->and(xffDownload($other, $request))->toBe(404)
        ->and(AccessFixtures::notices($father, 'accounts.export_ready'))->toBe(1);
    PeopleFixtures::api('get', "/api/v1/profiles/{$child->id}/data-requests", [], PeopleFixtures::app($other))->assertNotFound();
})->with(['a manager who left the group', 'an adult who may not manage', 'a manager of another family', 'a stranger']);

it('does not tell a manager whose login is locked', function (): void {
    [$father, $aunt, , $child] = xffRemoved();
    $aunt->forceFill(['status' => 'locked'])->save();

    xffOpen(AccessFixtures::staff(['OPS'], 'Ops One'), $child);

    expect(AccessFixtures::notices($father, 'accounts.export_ready'))->toBe(1)
        ->and(AccessFixtures::notices($aunt, 'accounts.export_ready'))->toBe(0);
});

it('opens the door for that one export only: not for what operations correct or delete, nor for an export the family once asked', function (): void {
    [$father, , $group, $child] = RightsFixtures::family();
    [$old] = RightsFixtures::export($father, $child);
    RightsFixtures::remove($father, $group, $child);
    $this->clock->advance('31 days');
    $ops = AccessFixtures::staff(['OPS'], 'Ops One');
    $correction = xffOpen($ops, $child, 'correction');
    $deletion = xffOpen($ops, $child, 'deletion');

    expect(xffRows($father))->toBe([]);
    PeopleFixtures::api('get', "/api/v1/profiles/{$child->id}/data-requests", [], PeopleFixtures::app($father))->assertNotFound();

    $export = xffOpen($ops, $child);
    $list = PeopleFixtures::api('get', "/api/v1/profiles/{$child->id}/data-requests", [], PeopleFixtures::app($father))->assertOk();

    expect(array_column(xffRows($father), 'requestId'))->toBe([$export->id])
        ->and(array_column($list->json('data'), 'id'))->toBe([$export->id])
        ->and(xffDownload($father, $old))->toBe(404);
    foreach ([$correction, $deletion, $export] as $request) {
        PeopleFixtures::form('post', "/app/data-requests/{$request->id}/cancel", [], '/app/account/data-rights')->assertNotFound();
    }
    // The page offers no new ask for that person, and an ask of the app is refused.
    PeopleFixtures::web($father, stepUp: true);
    expect(array_column(PeopleFixtures::page('/app/account/data-rights')[1]['people'], 'personId'))->not->toContain($child->id);
    PeopleFixtures::form('post', "/app/people/{$child->id}/data-requests", ['type' => 'export'], '/app/account/data-rights')->assertNotFound();
});

it('closes the door again once the record is erased', function (): void {
    [$father, , , $child] = xffRemoved();
    Queue::fake([ExportDataJob::class]);
    $request = xffOpen(AccessFixtures::staff(['OPS'], 'Ops One'), $child);
    app()->call([new ExportDataJob((string) $request->export_job_id), 'handle']);
    DB::table('persons')->where('id', $child->id)->update(['erased_at' => $this->clock->now()->format('Y-m-d H:i:s.uP')]);

    expect(xffRows($father))->toBe([])->and(xffDownload($father, $request))->toBe(404);
});

/*
 * Who managed at the removal (plan-WP-08 decision 49, security check of 23 Dec): the managers of today who already managed
 * the group when the child was removed. The invitations are real ones, so a return makes the row the product makes.
 */

/** $holder invites $invitee, who joins the group with the code. */
function xffJoin(User $holder, FamilyGroup $group, User $invitee): void
{
    PeopleFixtures::web($holder, stepUp: true);
    PeopleFixtures::form('post', "/app/family/{$group->id}/invitations", ['phone' => (string) $invitee->refresh()->phone_enc, 'confirmed' => true, 'relationship' => 'spouse'], '/app/family/invite')
        ->assertStatus(303)->assertSessionHasNoErrors();
    $code = (string) PeopleFixtures::page('/app/family/invite')[1]['issuedCode'];
    $invitation = AccountInvitation::query()->where('family_group_id', $group->id)->where('status', 'pending')->sole();
    PeopleFixtures::web($invitee);
    PeopleFixtures::form('post', "/app/invitations/{$invitation->id}/accept", ['code' => $code, 'ticks' => ['family_membership' => true], 'versions' => ['family_membership' => 1]], '/app/invitations')
        ->assertStatus(303)->assertSessionHasNoErrors();
}

function xffLeave(User $user, FamilyGroup $group, Person $own): void
{
    $member = FamilyMember::query()->where('family_group_id', $group->id)->where('person_id', $own->id)->whereNull('left_at')->sole();
    PeopleFixtures::web($user);
    PeopleFixtures::form('delete', "/app/family/{$group->id}/members/{$member->id}", [], '/app/family')->assertStatus(303)->assertSessionHasNoErrors();
}

it('gives nothing to a manager who did not manage the family when the child was removed', function (string $who): void {
    [$father, , $group, $child] = RightsFixtures::family();
    [$aunt, $own] = PeopleFixtures::patient('Salma Khatun');
    if ($who !== 'joined afterwards') {
        PeopleFixtures::adult($group, $own, manages: $who !== 'was in it without managing');
    }
    $this->clock->advance('1 hour');
    if ($who === 'left before and came back after') {
        xffLeave($aunt, $group, $own);
        $this->clock->advance('1 hour');
    }
    RightsFixtures::remove($father, $group, $child);
    $this->clock->advance('31 days');
    if ($who === 'was in it without managing') {
        xffLeave($aunt, $group, $own);
        $this->clock->advance('1 hour');
    }
    xffJoin($father, $group, $aunt);

    $request = xffOpen(AccessFixtures::staff(['OPS'], 'Ops One'), $child);

    expect(FamilyMember::query()->where('person_id', $own->id)->whereNull('left_at')->sole()->can_manage_dependants)->toBeTrue()
        ->and(xffRows($aunt))->toBe([])
        ->and(AccessFixtures::notices($aunt, 'accounts.export_ready'))->toBe(0)
        ->and(xffDownload($aunt, $request))->toBe(404)
        ->and(AccessFixtures::notices($father, 'accounts.export_ready'))->toBe(1)
        ->and(xffDownload($father, $request))->toBe(200);
    PeopleFixtures::api('get', "/api/v1/profiles/{$child->id}/data-requests", [], PeopleFixtures::app($aunt))->assertNotFound();
})->with(['joined afterwards', 'left before and came back after', 'was in it without managing']);

it('keeps it for a manager who managed then, also after leaving and coming back', function (bool $cameBack): void {
    [$father, $aunt, $group, $child, $own] = xffRemoved();
    if ($cameBack) {
        xffLeave($aunt, $group, $own);
        $this->clock->advance('1 hour');
        xffJoin($father, $group, $aunt);
    }

    $request = xffOpen(AccessFixtures::staff(['OPS'], 'Ops One'), $child);

    expect(FamilyMember::query()->where('person_id', $own->id)->count())->toBe($cameBack ? 2 : 1)
        ->and(array_column(xffRows($aunt), 'requestId'))->toBe([$request->id])
        ->and(AccessFixtures::notices($aunt, 'accounts.export_ready'))->toBe(1)
        ->and(xffDownload($aunt, $request))->toBe(200);
})->with(['left and came back' => [true], 'managed all the time' => [false]]);
