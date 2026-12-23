<?php

declare(strict_types=1);

use App\Core\Audit\AuditContext;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Accounts\Actions\DataRights\MakeDataRequest;
use App\Modules\Accounts\Actions\DataRights\TransitionDataRequest;
use App\Modules\Accounts\Jobs\ExportDataJob;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Policies\DataRightsRequestPolicy;
use App\Modules\Foundation\Models\ExportJob;
use App\Modules\Foundation\Support\PermissionSet;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Support\AccessFixtures;
use Tests\Support\AdminGrants;
use Tests\Support\AdminPagesContract;
use Tests\Support\DeletionFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RightsFixtures;

/*
 * plan-WP-08 decisions 29, 35 and 49 (group D1): AD-23, the data rights queue of the admin panel. Operations and admins
 * reach every request, a medical lead only what is assigned to them, any other role nothing whatever key it holds. The
 * steps of each type, the assignment, the retry of a failed export, a request opened for a dependant removed past the
 * restore window, and the notices. Corrections of the profile are CorrectionTest.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    Queue::fake([ExportDataJob::class]);
    $this->ops = AccessFixtures::staff(['OPS'], 'Ops One');
});

afterEach(function (): void {
    RightsFixtures::cleanFiles();
});

/** An open request about $person made by $user. @param array<string, mixed> $more */
function draRequest(User $user, Person $person, string $type = 'correction', array $more = []): DataRightsRequest
{
    return DataRightsRequest::factory()->create([
        'person_id' => $person->id, 'requested_by' => $user->id, 'type' => $type, 'due_at' => CarbonImmutable::now()->addDays(30), ...$more,
    ]);
}

/** @param array<string, mixed> $data */
function draPatch(DataRightsRequest $request, array $data): TestResponse
{
    return PeopleFixtures::form('patch', "/admin/data-requests/{$request->id}", $data, "/admin/data-requests/{$request->id}");
}

function draStatus(DataRightsRequest $request, string $status): void
{
    foreach (['in_progress' => ['in_progress'], 'waiting_patient' => ['in_progress', 'waiting_patient']][$status] ?? [] as $step) {
        $request->forceFill(['status' => $step])->save();
    }
}

/* The queue. */

it('lists every request by due day to operations, overdue ones marked, as the page contract says', function (): void {
    [$user, $person] = PeopleFixtures::patient('Rahima Begum');
    $late = draRequest($user, $person, 'correction', ['due_at' => CarbonImmutable::now()->subDay(), 'assigned_to' => $this->ops->id]);
    $soon = draRequest($user, $person, 'deletion', ['due_at' => CarbonImmutable::now()->addDays(2)]);
    $far = draRequest($user, $person, 'export', ['due_at' => CarbonImmutable::now()->addDays(20)]);
    RightsFixtures::panel($this->ops);

    [$component, $props] = PeopleFixtures::page('/admin/data-requests');

    expect($component)->toBe('admin/data-rights/index')
        ->and(AdminPagesContract::mismatches($component, $props))->toBe([])
        ->and(array_column($props['requests']['data'], 'requestId'))->toBe([$late->id, $soon->id, $far->id])
        ->and(array_column($props['requests']['data'], 'overdue'))->toBe([true, false, false])
        ->and($props['requests']['data'][0]['personName'])->toBe('Rahima Begum')
        ->and($props['requests']['data'][0]['assignedToName'])->toBe('Ops One')
        ->and($props['requests']['data'][1]['assignedToName'])->toBeNull()
        ->and($props['actions']['openForRemoved'])->toEndWith('/admin/data-requests');
});

it('filters by status, type, overdue and assigned to me', function (string $query, array $expected): void {
    [$user, $person] = PeopleFixtures::patient();
    $made = [
        'late' => draRequest($user, $person, 'correction', ['due_at' => CarbonImmutable::now()->subDays(2)]),
        'mine' => draRequest($user, $person, 'correction', ['due_at' => CarbonImmutable::now()->addDay(), 'assigned_to' => $this->ops->id]),
        'deletion' => draRequest($user, $person, 'deletion', ['due_at' => CarbonImmutable::now()->addDays(3)]),
        // Closed after its due day: late no more.
        'closed' => draRequest($user, $person, 'correction', ['due_at' => CarbonImmutable::now()->subDay(), 'status' => 'cancelled']),
    ];
    RightsFixtures::panel($this->ops);

    [, $props] = PeopleFixtures::page('/admin/data-requests?'.$query);

    $ids = array_map(fn (DataRightsRequest $request): string => $request->id, $made);
    expect(array_map(fn (string $id): string => (string) array_search($id, $ids, true), array_column($props['requests']['data'], 'requestId')))->toBe($expected);
})->with([
    'status' => ['filter[status]=cancelled', ['closed']],
    'type' => ['filter[type]=deletion', ['deletion']],
    'overdue' => ['filter[overdue]=1', ['late']],
    'mine' => ['filter[mine]=1', ['mine']],
]);

/* Decision 35 (CR-28): an accepted deletion waits for its own date, not for an answer. */
it('shows an accepted deletion with the last day to come back in place of the answer day, never overdue', function (): void {
    [$user, $person] = PeopleFixtures::patient('Rahima Begum');
    $off = DeletionFixtures::off($person, $user, ['due_at' => CarbonImmutable::now()->subDay()]);
    [$other, $otherPerson] = PeopleFixtures::patient();
    draRequest($other, $otherPerson, 'deletion');
    RightsFixtures::panel($this->ops);

    [$component, $props] = PeopleFixtures::page('/admin/data-requests?filter[status]=switched_off');

    expect($component)->toBe('admin/data-rights/index')
        ->and(array_column($props['requests']['data'], 'requestId'))->toBe([$off->id])
        ->and($props['requests']['data'][0]['dueAt'])->toBe('2027-03-16T17:59:59Z')
        ->and($props['requests']['data'][0]['overdue'])->toBeFalse();
    [, $late] = PeopleFixtures::page('/admin/data-requests?filter[overdue]=1');
    expect($late['requests']['data'])->toBe([]);
});

it('changes nothing of a switched-off person: every step answers 409', function (array $step): void {
    [$holder, , , $child] = RightsFixtures::family();
    $correction = draRequest($holder, $child, 'correction', ['status' => 'in_progress']);
    $deletion = DeletionFixtures::off($child, $holder);
    RightsFixtures::panel($this->ops);
    $before = [$correction->refresh()->getRawOriginal(), $deletion->refresh()->getRawOriginal()];

    foreach ([$correction, $deletion] as $request) {
        test()->patchJson("/admin/data-requests/{$request->id}", $step)->assertStatus(409)->assertJsonPath('code', 'request_switched_off');
        [, $props] = PeopleFixtures::page("/admin/data-requests/{$request->id}");
        expect($props['nextStatuses'])->toBe([])
            ->and($props['correction'])->toBeNull()
            ->and($props['actions']['update'])->toBeNull()
            ->and($props['actions']['assignToMe'])->toBeNull()
            ->and($props['actions']['retryExport'])->toBeNull();
    }

    // Above all, a correction that waits is not closed because its asker cannot sign in now.
    expect([$correction->refresh()->getRawOriginal(), $deletion->refresh()->getRawOriginal()])->toBe($before);
})->with([
    'a step' => [['status' => 'done', 'outcome' => 'We corrected it']],
    'assign' => [['assign' => 'me']],
]);

/* Who. */

it('shows a medical lead only what is assigned to them, and answers 404 for the rest', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $lead = AccessFixtures::staff(['ML'], 'Lead One');
    $theirs = draRequest($user, $person, 'correction', ['assigned_to' => $lead->id]);
    $other = draRequest($user, $person);
    RightsFixtures::panel($lead);

    [, $props] = PeopleFixtures::page('/admin/data-requests');

    expect(array_column($props['requests']['data'], 'requestId'))->toBe([$theirs->id])
        ->and($props['actions']['openForRemoved'])->toBeNull();
    PeopleFixtures::visit("/admin/data-requests/{$theirs->id}")->assertOk();
    PeopleFixtures::visit("/admin/data-requests/{$other->id}")->assertNotFound();
    PeopleFixtures::visit("/admin/data-requests/{$other->id}/history")->assertNotFound();
    draPatch($other, ['assign' => 'me'])->assertNotFound();
    PeopleFixtures::form('post', '/admin/data-requests', ['person_id' => $person->id, 'type' => 'export', 'reason' => 'A long enough reason'])->assertForbidden();
    expect($other->refresh()->assigned_to)->toBeNull();
});

it('gives nothing to a role without a scope rule, even when it holds the key', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $finance = AccessFixtures::staff(['FIN'], 'Fin One');
    $request = draRequest($user, $person, 'correction', ['assigned_to' => $finance->id]);
    RightsFixtures::panel($finance);
    PeopleFixtures::visit('/admin/data-requests')->assertForbidden();

    AdminGrants::unguarded(fn () => DB::statement("INSERT INTO role_permissions (role_id, permission_id)
        SELECT r.id, p.id FROM roles r, permissions p WHERE r.code = 'FIN' AND p.key = 'accounts.data_rights.process'"));
    app(PermissionSet::class)->flush();
    RightsFixtures::panel($finance);

    expect($finance->can('accounts.data_rights.process'))->toBeTrue()
        ->and(app(DataRightsRequestPolicy::class)->viewAny($finance))->toBeFalse()
        ->and(app(DataRightsRequestPolicy::class)->create($finance))->toBeFalse();
    PeopleFixtures::visit('/admin/data-requests')->assertForbidden();
    PeopleFixtures::visit("/admin/data-requests/{$request->id}")->assertNotFound();
    draPatch($request, ['status' => 'in_progress'])->assertNotFound();
});

it('refuses a guest and a patient, and has no route in the API', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $request = draRequest($user, $person);

    test()->getJson('/admin/data-requests')->assertUnauthorized();
    PeopleFixtures::web($user, stepUp: true);
    test()->getJson('/admin/data-requests')->assertForbidden()->assertJsonPath('code', 'wrong_surface');
    test()->patchJson("/admin/data-requests/{$request->id}", ['status' => 'in_progress'])->assertForbidden()->assertJsonPath('code', 'wrong_surface');
    PeopleFixtures::api('get', '/api/v1/admin/data-requests', [], PeopleFixtures::app($user, stepUp: true))->assertNotFound();

    expect($request->refresh()->status)->toBe('received');
});

/* One request. */

it('opens a request with the words of the patient, a masked phone and an access log row', function (): void {
    [$user, $person] = PeopleFixtures::patient('Rahima Begum');
    $request = draRequest($user, $person, 'correction', ['details_enc' => 'My blood group is wrong']);
    RightsFixtures::panel($this->ops);

    [$component, $props] = PeopleFixtures::page("/admin/data-requests/{$request->id}");

    $log = DB::table('access_logs')->where('subject_id', $request->id)->get();
    expect($component)->toBe('admin/data-rights/show')
        ->and(AdminPagesContract::mismatches($component, $props))->toBe([])
        ->and($props['request']['details'])->toBe('My blood group is wrong')
        ->and($props['request']['requester']['name'])->toBe('Rahima Begum')
        ->and($props['request']['requester']['phoneMasked'])->toContain(substr((string) $user->phone_enc, -3))
        ->and(json_encode($props))->not->toContain((string) $user->phone_enc)
        ->and($props['correction']['version'])->toBe(PeopleFixtures::version($person))
        ->and($props['correction']['name'])->toBe('Rahima Begum')
        ->and($props['correction']['birthDate'])->toBe('1990-04-12')
        ->and($props['nextStatuses'])->toBe(['in_progress'])
        ->and($props['actions']['assignToMe'])->not->toBeNull()
        ->and($props['actions']['retryExport'])->toBeNull()
        // Decision 33 (CR-28): a deletion is accepted here; no address starts its end.
        ->and($props['actions'])->not->toHaveKey('runDeletion')
        ->and($props['actions']['acceptDeletion'])->toBeNull()
        ->and($props['actions']['undoAccept'])->toBeNull()
        ->and($props['request']['switchedOff'])->toBeNull()
        ->and($log)->toHaveCount(1)
        ->and($log[0]->basis)->toBe('staff_permission')
        ->and($log[0]->user_id)->toBe($this->ops->id)
        ->and($log[0]->person_id)->toBe($person->id);
});

it('has no action left on a request the person cancelled', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $request = draRequest($user, $person, 'correction', ['status' => 'cancelled']);
    RightsFixtures::panel($this->ops);

    [, $props] = PeopleFixtures::page("/admin/data-requests/{$request->id}");

    expect($props['request']['status'])->toBe('cancelled')
        ->and($props['correction'])->toBeNull()
        ->and($props['nextStatuses'])->toBe([])
        ->and($props['actions']['update'])->toBeNull()
        ->and($props['actions']['assignToMe'])->toBeNull();
    draPatch($request, ['assign' => 'me'])->assertSessionHasErrors('form');
    test()->patchJson("/admin/data-requests/{$request->id}", ['status' => 'in_progress'])->assertStatus(409)->assertJsonPath('code', 'data_request_closed');
});

it('assigns a request to the caller and to nobody else', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $other = AccessFixtures::staff(['OPS'], 'Ops Two');
    $request = draRequest($user, $person);
    RightsFixtures::panel($this->ops);

    test()->patchJson("/admin/data-requests/{$request->id}", ['assign' => $other->id])->assertStatus(422);
    draPatch($request, ['assign' => 'me', 'assigned_to' => $other->id])->assertRedirect("/admin/data-requests/{$request->id}")->assertSessionHasNoErrors();

    expect($request->refresh()->assigned_to)->toBe($this->ops->id)
        ->and($request->status)->toBe('received')
        ->and(AccessFixtures::audits('data_request.assigned'))->toHaveCount(1);
    // A second press writes nothing.
    draPatch($request, ['assign' => 'me'])->assertSessionHasNoErrors();
    expect(AccessFixtures::audits('data_request.assigned'))->toHaveCount(1);
});

/* The steps. */

it('moves a correction step by step, keeps the outcome encrypted and the note in the trail, and tells the asker', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $request = draRequest($user, $person);
    RightsFixtures::panel($this->ops);

    draPatch($request, ['status' => 'in_progress', 'note' => 'Called the clinic', 'outcome' => ''])->assertStatus(303)->assertSessionHasNoErrors();
    draPatch($request, ['status' => 'waiting_patient', 'note' => '', 'outcome' => 'Please send a photo of the report'])->assertSessionHasNoErrors();
    draPatch($request, ['status' => 'in_progress'])->assertSessionHasNoErrors();
    draPatch($request, ['status' => 'done', 'outcome' => 'Your report was corrected'])->assertSessionHasNoErrors();

    $request->refresh();
    $trail = AccessFixtures::audits('data_request.updated');
    expect($request->status)->toBe('done')
        ->and($request->outcome_enc)->toBe('Your report was corrected')
        ->and($request->closed_at)->not->toBeNull()
        ->and((string) DB::table('data_rights_requests')->where('id', $request->id)->value('outcome_enc'))->not->toContain('corrected')
        ->and($trail)->toHaveCount(4)
        ->and($trail[0]->reason)->toBe('Called the clinic')
        ->and(RightsFixtures::auditText('data_request.updated'))->not->toContain('photo')
        ->and(RightsFixtures::auditText('data_request.updated'))->not->toContain('was corrected')
        ->and(AccessFixtures::notices($user, 'accounts.data_request_updated'))->toBe(4);
});

it('refuses a step that is not open from here', function (string $type, string $from, string $to): void {
    [$user, $person] = PeopleFixtures::patient();
    $request = draRequest($user, $person, $type);
    draStatus($request, $from);
    RightsFixtures::panel($this->ops);

    test()->patchJson("/admin/data-requests/{$request->id}", ['status' => $to, 'outcome' => 'Words for the patient'])
        ->assertStatus(422)->assertJsonPath('code', 'request_step_not_open');

    expect($request->refresh()->status)->toBe($from)->and(TransitionDataRequest::next($request))->not->toContain($to);
})->with([
    'a new correction is not closed at once' => ['correction', 'received', 'done'],
    'a new correction is not refused at once' => ['correction', 'received', 'refused'],
    'a waiting correction is not closed' => ['correction', 'waiting_patient', 'done'],
    'a deletion is never done by hand: only the run says so' => ['deletion', 'in_progress', 'done'],
    'an export has no step' => ['export', 'received', 'in_progress'],
]);

it('needs an outcome to close or to refuse', function (string $status): void {
    [$user, $person] = PeopleFixtures::patient();
    $request = draRequest($user, $person);
    draStatus($request, 'in_progress');
    RightsFixtures::panel($this->ops);

    draPatch($request, ['status' => $status, 'outcome' => '   '])->assertSessionHasErrors('outcome');

    expect($request->refresh()->status)->toBe('in_progress');
})->with(['done', 'refused']);

it('never starts a deletion unannounced: in-app and by SMS to whoever can still cancel it', function (): void {
    [$holder, , $group, $child] = RightsFixtures::family();
    [$adult, $own] = PeopleFixtures::patient('Salma Khatun');
    PeopleFixtures::adult($group, $own);
    [$plain, $plainOwn] = PeopleFixtures::patient('Rafiq Mia');
    PeopleFixtures::adult($group, $plainOwn, manages: false);
    $request = draRequest($holder, $child, 'deletion');
    RightsFixtures::panel($this->ops);

    draPatch($request, ['status' => 'in_progress'])->assertSessionHasNoErrors();

    foreach ([$holder, $adult] as $manager) {
        $texts = AccessFixtures::texts((string) $manager->phone_enc, 'accounts.deletion_in_progress');
        expect(AccessFixtures::notices($manager, 'accounts.deletion_in_progress'))->toBe(1)
            ->and($texts)->toHaveCount(1)
            ->and($texts[0])->not->toContain('Tuni')
            ->and($texts[0])->not->toContain('{{');
    }
    expect(AccessFixtures::notices($plain, 'accounts.deletion_in_progress'))->toBe(0)
        ->and(AccessFixtures::texts((string) $plain->phone_enc, 'accounts.deletion_in_progress'))->toBe([])
        ->and(DB::table('notifications')->where('template_key', 'accounts.deletion_in_progress')->distinct()->pluck('person_id')->all())->toBe([$child->id]);

    // Asked again after a wait: announced again. A refusal is the plain news.
    draPatch($request, ['status' => 'waiting_patient', 'outcome' => 'Please call us about the record'])->assertSessionHasNoErrors();
    draPatch($request, ['status' => 'in_progress'])->assertSessionHasNoErrors();
    draPatch($request, ['status' => 'refused', 'outcome' => 'The law keeps this record'])->assertSessionHasNoErrors();
    expect(AccessFixtures::notices($holder, 'accounts.deletion_in_progress'))->toBe(2)
        ->and(AccessFixtures::notices($holder, 'accounts.data_request_updated'))->toBe(2);
});

/* Exports. */

it('makes a failed export again, and only a failed one', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    [$request, $job] = RightsFixtures::export($user, $person);
    RightsFixtures::panel($this->ops);

    test()->patchJson("/admin/data-requests/{$request->id}", ['retry_export' => true])->assertStatus(409)->assertJsonPath('code', 'export_not_failed');
    (new ExportDataJob($job->id))->failed(new RuntimeException('no store'));
    [, $props] = PeopleFixtures::page("/admin/data-requests/{$request->id}");
    draPatch($request, ['retry_export' => true])->assertStatus(303)->assertSessionHasNoErrors();

    expect($props['request']['export']['status'])->toBe('failed')
        ->and($props['actions']['retryExport'])->not->toBeNull()
        ->and($job->refresh()->status)->toBe('queued')
        ->and(ExportJob::query()->count())->toBe(1)
        ->and(AccessFixtures::audits('export.retried'))->toHaveCount(1);
    Queue::assertPushed(ExportDataJob::class, 2);

    app()->forgetScopedInstances();
    app()->call([new ExportDataJob($job->id), 'handle']);
    expect($job->refresh()->status)->toBe('ready')
        ->and($job->requested_by)->toBe($user->id)
        ->and($request->refresh()->status)->toBe('done');
});

/* A dependant removed past the restore window. */

it('opens a request for a dependant removed past the restore window, with the reason in the trail', function (string $type): void {
    [$user, , $group, $child] = RightsFixtures::family();
    RightsFixtures::remove($user, $group, $child);
    $this->clock->advance('31 days');
    RightsFixtures::panel($this->ops);

    $answer = PeopleFixtures::form('post', '/admin/data-requests', ['person_id' => $child->id, 'type' => $type, 'reason' => 'The father wrote to us on paper'], '/admin/data-requests');

    $request = DataRightsRequest::query()->where('person_id', $child->id)->sole();
    $answer->assertRedirect("/admin/data-requests/{$request->id}")->assertSessionHasNoErrors();
    $audit = AccessFixtures::audits('data_request.created');
    expect($request->getAttribute('origin'))->toBe('operations')
        ->and($request->type)->toBe($type)
        ->and($request->status)->toBe('received')
        ->and($request->requested_by)->toBe($this->ops->id)
        ->and($request->export_job_id === null)->toBe($type !== 'export')
        ->and($audit)->toHaveCount(1)
        ->and($audit[0]->reason)->toBe('The father wrote to us on paper')
        ->and(DB::table('access_logs')->where('subject_id', $request->id)->where('basis', 'staff_permission')->count())->toBe(1);

    if ($type === 'deletion') {
        // One open deletion per person: the second ask opens the first.
        PeopleFixtures::form('post', '/admin/data-requests', ['person_id' => $child->id, 'type' => $type, 'reason' => 'Asked a second time'], '/admin/data-requests')
            ->assertRedirect("/admin/data-requests/{$request->id}");
        expect(DataRightsRequest::query()->count())->toBe(1);
    }
})->with(['export', 'correction', 'deletion']);

it('refuses to open one for anybody the family can still act for, and for an unknown person', function (string $who): void {
    [$user, $holder, $group, $child] = RightsFixtures::family();
    if ($who === 'removed yesterday') {
        RightsFixtures::remove($user, $group, $child);
        $this->clock->advance('1 day');
    }
    $id = match ($who) {
        'removed yesterday', 'a dependant' => $child->id,
        'an account holder' => $holder->id,
        'nobody' => '01900000-0000-7000-8000-000000000001',
    };
    RightsFixtures::panel($this->ops);

    test()->postJson('/admin/data-requests', ['person_id' => $id, 'type' => 'export', 'reason' => 'A long enough reason'])
        ->assertStatus(422)->assertJsonPath('code', 'not_a_removed_dependant');

    expect(DataRightsRequest::query()->count())->toBe(0);
})->with(['removed yesterday', 'a dependant', 'an account holder', 'nobody']);

it('needs a reason of 10 to 300 characters to open one', function (string $reason): void {
    [$user, , $group, $child] = RightsFixtures::family();
    RightsFixtures::remove($user, $group, $child);
    $this->clock->advance('31 days');
    RightsFixtures::panel($this->ops);

    PeopleFixtures::form('post', '/admin/data-requests', ['person_id' => $child->id, 'type' => 'export', 'reason' => $reason], '/admin/data-requests')->assertSessionHasErrors('reason');

    expect(DataRightsRequest::query()->count())->toBe(0);
})->with(['too short' => ['  short    '], 'too long' => [str_repeat('a', 301)]]);

/* The trail, the notices, the origin. */

it('shows the trail of a request on the shared history page', function (): void {
    [$user, $person] = PeopleFixtures::patient('Rahima Begum');
    $request = draRequest($user, $person);
    RightsFixtures::panel($this->ops);
    draPatch($request, ['status' => 'in_progress', 'note' => 'Started today'])->assertSessionHasNoErrors();

    [$component, $props] = PeopleFixtures::page("/admin/data-requests/{$request->id}/history");

    expect($component)->toBe('admin/history')
        ->and(AdminPagesContract::mismatches($component, $props))->toBe([])
        ->and($props['subject'])->toBe(['type' => 'data_request', 'label' => 'Rahima Begum'])
        ->and($props['history']['data'])->toHaveCount(1)
        ->and($props['actions']['back'])->toEndWith("/admin/data-requests/{$request->id}");
});

it('tells operations of a new correction or deletion, and not of an export', function (string $type, int $told): void {
    [$user, $person] = PeopleFixtures::patient();
    PeopleFixtures::web($user, stepUp: true);

    PeopleFixtures::form('post', "/app/people/{$person->id}/data-requests", ['type' => $type, 'details' => 'My name is wrong'], '/app/account/data-rights')->assertSessionHasNoErrors();

    expect(AccessFixtures::notices($this->ops, 'accounts.data_request_new'))->toBe($told)
        ->and(AccessFixtures::notices($user, 'accounts.data_request_new'))->toBe(0);
})->with([['correction', 1], ['deletion', 1], ['export', 0]]);

it('keeps the origin of a deletion born from a withdrawal, and uses an open one again', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    PeopleFixtures::web($user, stepUp: true);
    app(AuditContext::class)->setDeviceSessionId((string) DB::table('device_sessions')->where('user_id', $user->id)->value('id'));

    [$first, $made] = app(MakeDataRequest::class)->handle($user, $person->id, 'deletion', origin: 'consent_withdrawal');
    [$second, $again] = app(MakeDataRequest::class)->handle($user, $person->id, 'deletion');

    expect($made)->toBeTrue()
        ->and($first->getAttribute('origin'))->toBe('consent_withdrawal')
        ->and($again)->toBeFalse()
        ->and($second->id)->toBe($first->id)
        ->and($second->getAttribute('origin'))->toBe('consent_withdrawal');
});

it('reads the restore window from its setting', function (): void {
    [$user, , $group, $child] = RightsFixtures::family();
    app(SettingsService::class)->asSystem()->set('accounts.dependant_restore_days', 5, SettingScope::global(), 'Test');
    RightsFixtures::remove($user, $group, $child);
    $this->clock->advance('6 days');
    RightsFixtures::panel($this->ops);

    PeopleFixtures::form('post', '/admin/data-requests', ['person_id' => $child->id, 'type' => 'correction', 'reason' => 'Asked on the phone line'], '/admin/data-requests')->assertSessionHasNoErrors();

    expect(DataRightsRequest::query()->where('person_id', $child->id)->count())->toBe(1);
});
