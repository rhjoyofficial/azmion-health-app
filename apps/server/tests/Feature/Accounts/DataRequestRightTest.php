<?php

declare(strict_types=1);

use App\Core\DataRights\ErasureContext;
use App\Core\DataRights\ErasureReport;
use App\Core\DataRights\ExportBundle;
use App\Core\DataRights\PersonDataRegistry;
use App\Core\DataRights\PersonDataSection;
use App\Core\Files\Models\StoredFile;
use App\Core\Notify\Models\Notification;
use App\Models\User;
use App\Modules\Accounts\Jobs\ExportDataJob;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use App\Modules\Foundation\Models\ExportJob;
use App\Modules\Foundation\Support\PermissionSet;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Support\AccessFixtures;
use Tests\Support\AdminGrants;
use Tests\Support\DeletionFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RightsFixtures;

/*
 * plan-WP-08, lead's decisions after review RW8D1 (R1 to R6): a data request does not outlive the right to ask. The one
 * reader (`DataRequests::askerRight`) says holds, paused or lost at every step of staff, at a retry, at a new ask and in
 * the export job; what ends the right closes the requests in its own transaction. The accept of a deletion and the
 * own-account move ask the same reader in group F.
 */

const DRG_LEFT = 'accounts.data_request_closed';
const DRG_OTHERS = 'accounts.data_request_unfinished';

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    Queue::fake([ExportDataJob::class]);
    $this->ops = AccessFixtures::staff(['OPS'], 'Ops One');
});

afterEach(function (): void {
    RightsFixtures::cleanFiles();
});

/**
 * A child of two managers: Salma holds the family, Karim is its other managing adult. Both read English.
 *
 * @return array{salma: User, karim: User, group: FamilyGroup, child: Person, member: FamilyMember, own: Person}
 */
function drgFamily(): array
{
    [$salma, , $group, $child] = RightsFixtures::family('Salma Khatun');
    [$karim, $own] = PeopleFixtures::patient('Karim Ali');
    $member = PeopleFixtures::adult($group, $own);
    DB::table('users')->whereIn('id', [$salma->id, $karim->id])->update(['locale' => 'en']);

    return ['salma' => $salma->refresh(), 'karim' => $karim->refresh(), 'group' => $group, 'child' => $child, 'member' => $member, 'own' => $own];
}

/** $user asks on the page for $person. */
function drgAsk(User $user, Person $person, string $type): DataRightsRequest
{
    PeopleFixtures::web($user, stepUp: true);
    PeopleFixtures::form('post', "/app/people/{$person->id}/data-requests", ['type' => $type, 'details' => 'The name is wrong'], '/app/account/data-rights')->assertStatus(303)->assertSessionHasNoErrors();

    return DataRightsRequest::query()->where('person_id', $person->id)->where('type', $type)->latest('id')->firstOrFail();
}

/** The right ends in a way no Action closes for: staff and the job have to see it themselves. */
function drgGone(FamilyMember $member): void
{
    DB::table('family_members')->where('id', $member->id)->update(['left_at' => CarbonImmutable::now()->format('Y-m-d H:i:s.uP')]);
}

function drgLeave(User $user, FamilyGroup $group, FamilyMember $member): void
{
    PeopleFixtures::web($user);
    PeopleFixtures::form('delete', "/app/family/{$group->id}/members/{$member->id}", [], '/app/family')->assertStatus(303)->assertSessionHasNoErrors();
}

/** @param array<string, mixed> $data */
function drgStep(DataRightsRequest $request, array $data, ?User $staff = null): TestResponse
{
    RightsFixtures::panel($staff ?? test()->ops, stepUp: true);

    return test()->patchJson("/admin/data-requests/{$request->id}", $data);
}

function drgRun(DataRightsRequest $request): ExportJob
{
    app()->forgetScopedInstances();
    app()->call([new ExportDataJob((string) $request->export_job_id), 'handle']);

    return ExportJob::query()->findOrFail($request->export_job_id);
}

function drgTold(User $user, string $key): int
{
    return AccessFixtures::notices($user, $key);
}

/** The request is closed because the right ended: cancelled, no outcome, one audit row that says why, its export expired. */
function drgClosed(DataRightsRequest $request): void
{
    $request->refresh();
    $rows = array_values(array_filter(AccessFixtures::audits('data_request.cancelled'), fn (object $row): bool => $row->subject_id === $request->id));
    expect($request->status)->toBe('cancelled')
        ->and($request->closed_at)->not->toBeNull()
        ->and($request->outcome_enc)->toBeNull()
        ->and($rows)->toHaveCount(1)
        ->and($rows[0]->reason)->toBe('requester_without_right');
    if ($request->export_job_id !== null) {
        expect(ExportJob::query()->findOrFail($request->export_job_id)->status)->toBe('expired');
    }
}

/* What ends the right closes the requests with it. */

it('closes the requests of an adult who leaves or is taken out of the family, and tells both sides once', function (string $how, string $type): void {
    ['salma' => $salma, 'karim' => $karim, 'group' => $group, 'child' => $child, 'member' => $member, 'own' => $own] = drgFamily();
    $request = drgAsk($karim, $child, $type);
    $ofOwn = drgAsk($karim, $own, 'correction');
    $ofSalma = drgAsk($salma, $child, 'correction');

    if ($how === 'leaves') {
        drgLeave($karim, $group, $member);
    } else {
        drgLeave($salma, $group, $member);
    }

    drgClosed($request);
    $left = Notification::query()->where('template_key', DRG_LEFT)->sole();
    $other = Notification::query()->where('template_key', DRG_OTHERS)->sole();
    expect($ofOwn->refresh()->status)->toBe('received')
        ->and($ofSalma->refresh()->status)->toBe('received')
        ->and($left->user_id)->toBe($karim->id)
        ->and($left->body_enc)->toBe('A data request you made was closed, because you no longer manage that record.')
        ->and($other->user_id)->toBe($salma->id)
        ->and($other->person_id)->toBe($child->id)
        ->and($other->body_enc)->toBe('A data request about Tuni was closed before it was finished. You can ask again in My data.');
    drgStep($request, ['status' => 'in_progress'])->assertStatus(409)->assertJsonPath('code', 'data_request_closed');
})->with([
    ['leaves', 'correction'], ['leaves', 'deletion'], ['leaves', 'export'], ['is taken out', 'correction'], ['is taken out', 'deletion'], ['is taken out', 'export'],
]);

/* A deletion protects the other manager and never the adult who asked for it (review RW8F0, L4); see SwitchedOffFamilyActionsTest. */
it('keeps the other manager in the family while a deletion of a dependant is open, and the request too', function (): void {
    ['salma' => $salma, 'group' => $group, 'child' => $child, 'member' => $member] = drgFamily();
    $request = drgAsk($salma, $child, 'deletion');
    PeopleFixtures::web($salma);

    $answer = PeopleFixtures::form('delete', "/app/family/{$group->id}/members/{$member->id}", [], '/app/family')->assertStatus(303);

    expect(PeopleFixtures::errors($answer))->toHaveKey('form')
        ->and($member->refresh()->left_at)->toBeNull()
        ->and($request->refresh()->status)->toBe('received');
});

it('closes what was asked about a dependant who is removed, and keeps the export for the restore window', function (): void {
    ['salma' => $salma, 'karim' => $karim, 'group' => $group, 'child' => $child] = drgFamily();
    $correction = drgAsk($karim, $child, 'correction');
    $deletion = drgAsk($salma, $child, 'deletion');
    $export = drgAsk($karim, $child, 'export');

    RightsFixtures::remove($salma, $group, $child);

    drgClosed($correction);
    drgClosed($deletion);
    expect($export->refresh()->status)->toBe('received')
        ->and(drgTold($karim, DRG_LEFT))->toBe(1)
        ->and(drgTold($salma, DRG_LEFT))->toBe(1)
        ->and(drgTold($karim, DRG_OTHERS) + drgTold($salma, DRG_OTHERS))->toBe(0);
    drgStep($deletion, ['status' => 'in_progress'])->assertStatus(409)->assertJsonPath('code', 'data_request_closed');
    expect(drgTold($salma, 'accounts.deletion_in_progress'))->toBe(0);

    $job = drgRun($export);

    expect($job->status)->toBe('ready')
        ->and($export->refresh()->status)->toBe('done')
        ->and(drgTold($karim, 'accounts.export_ready'))->toBe(1);
});

it('wakes nothing up when the adult comes back', function (): void {
    ['karim' => $karim, 'group' => $group, 'child' => $child, 'member' => $member, 'own' => $own] = drgFamily();
    $deletion = drgAsk($karim, $child, 'deletion');
    drgLeave($karim, $group, $member);
    PeopleFixtures::adult($group, $own);

    drgStep($deletion, ['status' => 'in_progress'])->assertStatus(409)->assertJsonPath('code', 'data_request_closed');

    expect(drgTold($karim, 'accounts.deletion_in_progress'))->toBe(0);
    drgClosed($deletion);
});

/* What nothing closed: the step of staff meets it. */

it('refuses a step for somebody who may ask no more, changes nothing of the record and closes the request', function (string $from, string $to): void {
    ['salma' => $salma, 'karim' => $karim, 'child' => $child, 'member' => $member] = drgFamily();
    $request = drgAsk($karim, $child, 'correction');
    foreach (['received' => [], 'in_progress' => ['in_progress'], 'waiting_patient' => ['in_progress', 'waiting_patient']][$from] as $status) {
        $request->forceFill(['status' => $status])->save();
    }
    drgGone($member);
    $this->clock->advance('40 days');
    $fields = $to === 'done' ? [
        'outcome' => 'We corrected it', 'name' => 'Other Name', 'birth_date' => '2020-05-01', 'sex' => $child->sex,
        'preferred_language' => $child->preferred_language, 'blood_group' => $child->blood_group, 'version' => PeopleFixtures::version($child),
    ] : [];

    drgStep($request, ['status' => $to, ...$fields])->assertStatus(409)->assertJsonPath('code', 'requester_without_right');

    drgClosed($request);
    expect($child->refresh()->display_name)->toBe('Tuni')
        ->and(AccessFixtures::audits('person.updated'))->toBe([])
        ->and(PeopleFixtures::page('/admin/data-requests?filter[overdue]=1')[1]['requests']['data'])->toBe([])
        ->and(drgTold($karim, DRG_LEFT))->toBe(1)
        ->and(drgTold($salma, DRG_OTHERS))->toBe(1)
        ->and(drgTold($karim, 'accounts.data_request_updated'))->toBe(0)
        ->and(__('accounts_errors.requester_without_right', [], 'en'))->toBe('This request was closed: the person who asked no longer manages this record.');
})->with([['received', 'in_progress'], ['in_progress', 'done'], ['waiting_patient', 'in_progress']]);

it('asks for the whole right: the management of dependants and the permission', function (string $loses): void {
    ['karim' => $karim, 'child' => $child, 'member' => $member] = drgFamily();
    $request = drgAsk($karim, $child, 'deletion');
    if ($loses === 'can_manage_dependants') {
        DB::table('family_members')->where('id', $member->id)->update(['can_manage_dependants' => false]);
    } else {
        AdminGrants::unguarded(fn () => DB::delete("DELETE FROM role_permissions USING permissions p WHERE p.id = permission_id AND p.key = 'accounts.acting_for.use'"));
        app(PermissionSet::class)->flush();
    }

    drgStep($request, ['status' => 'in_progress'])->assertStatus(409)->assertJsonPath('code', 'requester_without_right');

    drgClosed($request);
    expect(drgTold($karim, 'accounts.deletion_in_progress'))->toBe(0);
})->with(['can_manage_dependants', 'the permission']);

it('does not start a deletion asked before the dependant was removed', function (): void {
    ['karim' => $karim, 'child' => $child] = drgFamily();
    $request = drgAsk($karim, $child, 'deletion');
    $now = $this->clock->now()->format('Y-m-d H:i:s.uP');
    DB::table('family_members')->where('person_id', $child->id)->update(['left_at' => $now]);
    DB::table('persons')->where('id', $child->id)->update(['deleted_at' => $now]);

    drgStep($request, ['status' => 'in_progress'])->assertStatus(409)->assertJsonPath('code', 'requester_without_right');

    drgClosed($request);
});

// Changed after review RW8F1 (M2, lead's decision): a login that is `closed` is one that may come back, so its request waits.
it('waits for a login that is locked', function (): void {
    [$user, $person] = PeopleFixtures::patient('Rahima Begum');
    $request = drgAsk($user, $person, 'correction');
    $user->forceFill(['status' => 'locked'])->save();

    drgStep($request, ['status' => 'in_progress'])->assertStatus(409)->assertJsonPath('code', 'requester_locked');
    $whileLocked = $request->refresh()->status;
    $user->forceFill(['status' => 'active'])->save();
    drgStep($request, ['status' => 'in_progress'])->assertStatus(303);

    expect($whileLocked)->toBe('received')->and($request->refresh()->status)->toBe('in_progress');
});

it('waits for a manager who asked and is switched off, and goes on when they are back', function (string $type): void {
    ['salma' => $salma, 'karim' => $karim, 'child' => $child, 'own' => $own] = drgFamily();
    $request = drgAsk($karim, $child, $type);
    $wait = DeletionFixtures::off($own, $karim);
    if ($type === 'export') {
        expect(drgRun($request)->status)->toBe('expired');
    }

    $step = $type === 'export' ? ['retry_export' => true] : ['status' => 'in_progress'];
    drgStep($request, $step)->assertStatus(409)->assertJsonPath('code', 'requester_switched_off');
    expect($request->refresh()->status)->toBe('received')
        ->and(AccessFixtures::audits('data_request.cancelled'))->toBe([])
        ->and(drgTold($salma, DRG_OTHERS) + drgTold($karim, DRG_LEFT))->toBe(0);

    $wait->forceFill(['status' => 'cancelled'])->save();
    $karim->refresh()->forceFill(['status' => 'active', 'closed_at' => null])->save();
    drgStep($request, $step)->assertStatus(303);
    expect($type === 'export' ? drgRun($request)->status : $request->refresh()->status)->toBe($type === 'export' ? 'ready' : 'in_progress');
})->with(['correction', 'deletion', 'export']);

it('closes the request of a manager who is switched off once they are out of the family, and tells the family alone', function (): void {
    ['salma' => $salma, 'karim' => $karim, 'child' => $child, 'member' => $member, 'own' => $own] = drgFamily();
    $request = drgAsk($karim, $child, 'correction');
    DeletionFixtures::off($own, $karim);
    drgGone($member);

    drgStep($request, ['status' => 'in_progress'])->assertStatus(409)->assertJsonPath('code', 'requester_without_right');

    drgClosed($request);
    expect(drgTold($karim, DRG_LEFT) + drgTold($karim, DRG_OTHERS))->toBe(0)
        ->and(drgTold($salma, DRG_OTHERS))->toBe(1)
        ->and(drgTold($salma, DRG_LEFT))->toBe(0);
});

/* A new ask and the export job. */

it('makes a new export for the manager who asks now, when the open one is of somebody who may ask no more', function (): void {
    ['salma' => $salma, 'karim' => $karim, 'child' => $child, 'member' => $member] = drgFamily();
    $old = drgAsk($karim, $child, 'export');
    drgGone($member);

    $new = drgAsk($salma, $child, 'export');
    drgRun($old);
    $job = drgRun($new);

    drgClosed($old);
    expect($new->id)->not->toBe($old->id)
        ->and($new->requested_by)->toBe($salma->id)
        ->and($job->status)->toBe('ready')
        ->and($new->refresh()->status)->toBe('done')
        ->and(drgTold($karim, DRG_LEFT))->toBe(1)
        ->and(drgTold($karim, 'accounts.export_ready'))->toBe(0)
        ->and(StoredFile::query()->count())->toBe(1);
});

it('reads nothing for an export whose asker may ask no more', function (): void {
    ['karim' => $karim, 'child' => $child, 'member' => $member] = drgFamily();
    $request = drgAsk($karim, $child, 'export');
    drgGone($member);
    $read = drgSection(static fn () => null);

    drgRun($request);

    drgClosed($request);
    expect($read->times)->toBe(0)
        ->and(StoredFile::query()->count())->toBe(0)
        ->and(Notification::query()->where('template_key', 'accounts.export_ready')->count())->toBe(0);
});

it('deletes the file again when the asker loses the right while it is being made', function (): void {
    ['karim' => $karim, 'child' => $child, 'member' => $member] = drgFamily();
    $request = drgAsk($karim, $child, 'export');
    drgSection(static fn () => drgGone($member));

    $job = drgRun($request);

    drgClosed($request);
    expect($job->file_id)->toBeNull()
        ->and(StoredFile::query()->count())->toBe(1)
        ->and(StoredFile::query()->sole()->isDeleted())->toBeTrue()
        ->and(Notification::query()->where('template_key', 'accounts.export_ready')->count())->toBe(0);
});

/** A section of the export that does $work when it is read, and counts how often that was. */
function drgSection(Closure $work): PersonDataSection
{
    $section = new class($work) implements PersonDataSection
    {
        public int $times = 0;

        public function __construct(private readonly Closure $work) {}

        public function key(): string
        {
            return 'drg.section';
        }

        public function tables(): array
        {
            return ['person_allergies'];
        }

        public function export(string $personId, ExportBundle $bundle): void
        {
            $this->times++;
            ($this->work)();
        }

        public function erase(string $personId, ErasureContext $ctx): ErasureReport
        {
            return new ErasureReport;
        }
    };
    app()->instance('drg.section', $section);
    app()->tag(['drg.section'], PersonDataRegistry::SECTIONS);

    return $section;
}

it('makes no export of a locked login, and staff start it again after the unlock', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $request = drgAsk($user, $person, 'export');
    $user->forceFill(['status' => 'locked'])->save();

    $job = drgRun($request);

    expect($job->status)->toBe('expired')
        ->and($job->file_id)->toBeNull()
        ->and($request->refresh()->status)->toBe('received')
        ->and(StoredFile::query()->count())->toBe(0);
    drgStep($request, ['retry_export' => true])->assertStatus(409)->assertJsonPath('code', 'requester_locked');
    $user->forceFill(['status' => 'active'])->save();
    RightsFixtures::panel($this->ops);
    $button = PeopleFixtures::page("/admin/data-requests/{$request->id}")[1]['actions']['retryExport'];
    drgStep($request, ['retry_export' => true])->assertStatus(303);

    expect($button)->not->toBeNull()
        ->and(drgRun($request)->status)->toBe('ready')
        ->and($request->refresh()->status)->toBe('done')
        ->and(drgTold($user, 'accounts.export_ready'))->toBe(1);
});

it('does not make a failed export again for somebody who may ask no more', function (): void {
    ['karim' => $karim, 'child' => $child, 'member' => $member] = drgFamily();
    $request = drgAsk($karim, $child, 'export');
    (new ExportDataJob((string) $request->export_job_id))->failed(new RuntimeException('no store'));
    drgGone($member);
    RightsFixtures::panel($this->ops);
    $button = PeopleFixtures::page("/admin/data-requests/{$request->id}")[1]['actions']['retryExport'];

    drgStep($request, ['retry_export' => true])->assertStatus(409)->assertJsonPath('code', 'requester_without_right');

    drgClosed($request);
    expect($button)->toBeNull()
        ->and(AccessFixtures::audits('export.retried'))->toBe([]);
    Queue::assertPushed(ExportDataJob::class, 1);
});

/* What operations opened. */

it('works on what operations opened while the person is a removed dependant, whoever opened it, and stops once they are back', function (string $type, bool $restored): void {
    ['salma' => $salma, 'group' => $group, 'child' => $child] = drgFamily();
    RightsFixtures::remove($salma, $group, $child);
    $this->clock->advance('31 days');
    $opener = AccessFixtures::staff(['OPS'], 'Ops Two');
    RightsFixtures::panel($opener, stepUp: true);
    PeopleFixtures::form('post', '/admin/data-requests', ['person_id' => $child->id, 'type' => $type, 'reason' => 'The father wrote to us on paper'], '/admin/data-requests')->assertSessionHasNoErrors();
    $request = DataRightsRequest::query()->where('person_id', $child->id)->sole();
    $opener->forceFill(['status' => 'closed', 'closed_at' => CarbonImmutable::now()])->save();
    if ($restored) {
        DB::table('persons')->where('id', $child->id)->update(['deleted_at' => null]);
        DB::table('family_members')->where('person_id', $child->id)->update(['left_at' => null]);
    }

    if ($type === 'export') {
        $status = drgRun($request)->status;
        expect($status)->toBe($restored ? 'expired' : 'ready');
    } elseif ($restored) {
        drgStep($request, ['status' => 'in_progress'])->assertStatus(409)->assertJsonPath('code', 'requester_without_right');
    } else {
        drgStep($request, ['status' => 'in_progress'])->assertStatus(303);
        if ($type === 'correction') {
            drgStep($request, ['status' => 'done', 'outcome' => 'We corrected it'])->assertStatus(303);
        }
    }

    if ($restored) {
        drgClosed($request);
        expect(drgTold($opener, DRG_LEFT))->toBe(0)->and(drgTold($salma, DRG_OTHERS))->toBe(1);
    } else {
        expect($request->refresh()->status)->toBe($type === 'deletion' ? 'in_progress' : 'done')
            ->and(Notification::query()->whereIn('template_key', [DRG_LEFT, DRG_OTHERS])->count())->toBe(0);
    }
})->with(['correction', 'deletion', 'export'])->with(['still removed' => [false], 'back in the family' => [true]]);

/* The right form of the cool-off case in ExportFormerFamilyTest, which asked for 403: every export answers 409. */
it('gives the former managers no export while their PIN reset cools off', function (): void {
    [$father, , $group, $child] = RightsFixtures::family();
    RightsFixtures::remove($father, $group, $child);
    $this->clock->advance('31 days');
    RightsFixtures::panel(AccessFixtures::staff(['OPS'], 'Ops Three'), stepUp: true);
    PeopleFixtures::form('post', '/admin/data-requests', ['person_id' => $child->id, 'type' => 'export', 'reason' => 'The father wrote to us on paper'], '/admin/data-requests')->assertSessionHasNoErrors();
    $request = DataRightsRequest::query()->where('person_id', $child->id)->sole();
    $father->forceFill(['pin_reset_at' => CarbonImmutable::now()->subHour()])->save();

    PeopleFixtures::api('get', "/api/v1/me/data-requests/{$request->id}/download", [], PeopleFixtures::app($father, stepUp: true))
        ->assertStatus(409)->assertJsonPath('code', 'cooloff_active');
});

/* The contract of AD-23: the button is there only while the export can be made again. */
it('offers to make a failed export again only while it can be made', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $request = drgAsk($user, $person, 'export');
    (new ExportDataJob((string) $request->export_job_id))->failed(new RuntimeException('no store'));
    $button = function (string $status) use ($user, $request): ?string {
        $user->forceFill(['status' => $status, 'closed_at' => $status === 'closed' ? now() : null])->save();
        RightsFixtures::panel($this->ops);

        return PeopleFixtures::page("/admin/data-requests/{$request->id}")[1]['actions']['retryExport'];
    };

    expect($button('active'))->not->toBeNull()
        ->and($button('locked'))->toBeNull()
        ->and($button('active'))->not->toBeNull()
        ->and($button('closed'))->toBeNull();
});
