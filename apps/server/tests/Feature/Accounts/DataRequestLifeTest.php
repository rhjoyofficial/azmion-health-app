<?php

declare(strict_types=1);

use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Accounts\Jobs\ExportDataJob;
use App\Modules\Accounts\Models\AccessGrant;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\Person;
use App\Modules\Foundation\Models\ExportJob;
use App\Modules\Foundation\Support\AuthProblem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\AccountsPagesContract;
use Tests\Support\ActingFor;
use Tests\Support\FlowsFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RightsFixtures;

/*
 * plan-WP-08 decision 29 (group D1): making and cancelling a data-rights request on the patient website and in the app,
 * and the page "My data rights" (PA-97). The actor is the person or a family manager of a dependant, never a caregiver;
 * an export and a deletion need a fresh step-up and wait out the PIN-reset cool-off, a correction does not; one open
 * export and one open deletion per person; a removed dependant inside the restore window can be exported and nothing
 * else (decision 49). The export job itself is ExportTest, the download ExportDownloadTest.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    Queue::fake([ExportDataJob::class]);
});

/** A holder with one dependant. @return array{0: User, 1: Person, 2: FamilyGroup, 3: Person} */
function drqFamily(): array
{
    [$user, $holder] = PeopleFixtures::patient('Karim Ali');
    $group = PeopleFixtures::group($holder, max: 5);
    $child = PeopleFixtures::dependant($group);

    return [$user, $holder, $group, $child];
}

/** A caregiver of $person with the scopes a link can give. */
function drqCaregiver(Person $person): User
{
    [$caregiver, $own] = PeopleFixtures::patient('Nasrin Akter');
    $link = CaregiverLink::factory()->active()->create([
        'person_id' => $person->id, 'caregiver_user_id' => $caregiver->id, 'invited_by' => $person->user_id ?? $caregiver->id,
    ]);
    foreach (['profile', 'bookings', 'consults', 'prescriptions', 'vault_all', 'payments', 'act_for'] as $scope) {
        AccessGrant::factory()->create([
            'person_id' => $person->id, 'grantee_type' => 'user', 'grantee_id' => $caregiver->id, 'scope' => $scope, 'source' => 'caregiver_link',
            'caregiver_link_id' => $link->id, 'valid_from' => CarbonImmutable::now()->subHour(), 'granted_by' => $person->user_id ?? $caregiver->id,
        ]);
    }
    PeopleFixtures::sync($own);

    return $caregiver;
}

/** Removes a dependant through the family page, as the signed-in manager. */
function drqRemove(User $manager, FamilyGroup $group, Person $child): void
{
    PeopleFixtures::web($manager, stepUp: true);
    PeopleFixtures::form('delete', "/app/family/{$group->id}/dependants/{$child->id}")->assertStatus(303)->assertSessionHasNoErrors();
}

function drqUrl(Person $person): string
{
    return "/app/people/{$person->id}/data-requests";
}

function drqOnly(Person $person, string $type): DataRightsRequest
{
    return DataRightsRequest::query()->where('person_id', $person->id)->where('type', $type)->sole();
}

it('opens My data rights with the people the viewer may ask for, a removed dependant marked', function (): void {
    [$user, $holder, $group, $child] = drqFamily();
    $gone = PeopleFixtures::dependant($group, 'Mitu', '2019-03-02');
    drqRemove($user, $group, $gone);

    PeopleFixtures::web($user);
    [$component, $props] = PeopleFixtures::page('/app/account/data-rights');

    expect($component)->toBe('patient/account/data-rights')
        ->and(AccountsPagesContract::mismatches($component, $props))->toBe([])
        ->and($props['people'])->toEqual([
            ['personId' => $holder->id, 'name' => 'Karim Ali', 'removed' => false, 'requestUrl' => drqUrl($holder), 'soleManagerOf' => ['Tuni'], 'handOverFirst' => false],
            ['personId' => $child->id, 'name' => 'Tuni', 'removed' => false, 'requestUrl' => drqUrl($child)],
            ['personId' => $gone->id, 'name' => 'Mitu', 'removed' => true, 'requestUrl' => drqUrl($gone)],
        ])
        ->and($props['requests']['data'])->toBe([])
        ->and($props['exportLinkHours'])->toBe(24)
        ->and($props['exportMaxDownloads'])->toBe(3);
});

it('asks for an export of the own data: a fresh step-up, then the request, its export job and one queued job', function (): void {
    [$user, $person] = PeopleFixtures::patient();

    PeopleFixtures::web($user);
    PeopleFixtures::form('post', drqUrl($person), ['type' => 'export'], '/app/account/data-rights')
        ->assertSessionHas(AuthProblem::FLASH.'.code', 'step_up_required');
    expect(DataRightsRequest::query()->count())->toBe(0);

    PeopleFixtures::web($user, stepUp: true);
    PeopleFixtures::form('post', drqUrl($person), ['type' => 'export'], '/app/account/data-rights')->assertStatus(303)->assertSessionHasNoErrors();

    $request = drqOnly($person, 'export');
    $job = ExportJob::query()->sole();
    expect($request->status)->toBe('received')
        ->and($request->origin)->toBe('request')
        ->and($request->requested_by)->toBe($user->id)
        ->and($request->due_at->equalTo($this->clock->now()->addDays(30)))->toBeTrue()
        ->and($request->export_job_id)->toBe($job->id)
        ->and($job->kind)->toBe('my_data')
        ->and($job->status)->toBe('queued')
        ->and($job->person_id)->toBe($person->id)
        ->and($job->requested_by)->toBe($user->id)
        ->and(AccessFixtures::audits('data_request.created'))->toHaveCount(1);
    Queue::assertPushedOn('reports', ExportDataJob::class);
    Queue::assertPushed(ExportDataJob::class, 1);
});

it('reads the days to answer from the setting', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    app(SettingsService::class)->asSystem()->set('data_rights.response_days', 10, SettingScope::global(), 'Test');

    PeopleFixtures::web($user);
    PeopleFixtures::form('post', drqUrl($person), ['type' => 'correction', 'details' => 'My birth year is 1991.'], '/app/account/data-rights')->assertStatus(303);

    expect(drqOnly($person, 'correction')->due_at->equalTo($this->clock->now()->addDays(10)))->toBeTrue();
});

it('refuses an export and a deletion during the cool-off after a PIN reset, and lets a correction through', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $user->forceFill(['pin_reset_at' => CarbonImmutable::now()->subHour()])->save();
    PeopleFixtures::web($user, stepUp: true);

    foreach (['export', 'deletion'] as $type) {
        PeopleFixtures::form('post', drqUrl($person), ['type' => $type], '/app/account/data-rights')
            ->assertSessionHas(AuthProblem::FLASH.'.code', 'cooloff_active');
    }
    PeopleFixtures::form('post', drqUrl($person), ['type' => 'correction', 'details' => 'My name is spelt Rahima Begum.'], '/app/account/data-rights')
        ->assertStatus(303)->assertSessionHasNoErrors();

    expect(DataRightsRequest::query()->pluck('type')->all())->toBe(['correction']);
    Queue::assertNothingPushed();
});

it('takes a correction without a step-up and keeps its words encrypted, out of the audit trail', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $words = 'The doctor wrote a penicillin allergy that I do not have.';

    PeopleFixtures::web($user);
    PeopleFixtures::form('post', drqUrl($person), ['type' => 'correction', 'details' => $words], '/app/account/data-rights')->assertStatus(303)->assertSessionHasNoErrors();

    $request = drqOnly($person, 'correction');
    $raw = (string) DB::table('data_rights_requests')->where('id', $request->id)->value('details_enc');
    expect($request->details_enc)->toBe($words)
        ->and($raw)->not->toContain('penicillin')
        ->and($request->export_job_id)->toBeNull()
        ->and(RightsFixtures::auditText('data_request.created'))->toContain($request->id)->not->toContain('penicillin');
    Queue::assertNothingPushed();
});

it('refuses a correction without words, words past 1,000 characters and an unknown type', function (array $form, string $field): void {
    [$user, $person] = PeopleFixtures::patient();
    PeopleFixtures::web($user, stepUp: true);

    $answer = PeopleFixtures::form('post', drqUrl($person), $form, '/app/account/data-rights')->assertStatus(303);

    expect(PeopleFixtures::errors($answer))->toHaveKey($field)
        ->and(DataRightsRequest::query()->count())->toBe(0);
})->with([
    'no words' => [['type' => 'correction'], 'details'],
    'blank words' => [['type' => 'correction', 'details' => '   '], 'details'],
    'too long' => [['type' => 'correction', 'details' => str_repeat('a', 1001)], 'details'],
    'unknown type' => [['type' => 'everything'], 'type'],
    'no type' => [[], 'type'],
]);

it('asks for a deletion with a step-up: a request and no export job', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    PeopleFixtures::web($user);
    PeopleFixtures::form('post', drqUrl($person), ['type' => 'deletion'], '/app/account/data-rights')
        ->assertSessionHas(AuthProblem::FLASH.'.code', 'step_up_required');

    PeopleFixtures::web($user, stepUp: true);
    PeopleFixtures::form('post', drqUrl($person), ['type' => 'deletion'], '/app/account/data-rights')->assertStatus(303)->assertSessionHasNoErrors();

    expect(drqOnly($person, 'deletion')->status)->toBe('received')
        ->and(ExportJob::query()->count())->toBe(0);
    Queue::assertNothingPushed();
});

it('keeps one open export and one open deletion per person: the second ask shows the open one', function (string $type): void {
    [$user, $person] = PeopleFixtures::patient();
    PeopleFixtures::web($user, stepUp: true);
    PeopleFixtures::form('post', drqUrl($person), ['type' => $type], '/app/account/data-rights')->assertStatus(303)->assertSessionHasNoErrors();
    $first = drqOnly($person, $type);

    $this->clock->advance('1 minute');
    PeopleFixtures::form('post', drqUrl($person), ['type' => $type], '/app/account/data-rights')->assertStatus(303)->assertSessionHasNoErrors();
    $again = PeopleFixtures::api('post', '/api/v1/me/data-requests', ['type' => $type], RightsFixtures::making($user, stepUp: true));

    $again->assertOk()->assertJsonPath('id', $first->id);
    expect(DataRightsRequest::query()->where('type', $type)->count())->toBe(1)
        ->and(ExportJob::query()->count())->toBe($type === 'export' ? 1 : 0)
        ->and(AccessFixtures::audits('data_request.created'))->toHaveCount(1);
})->with(['export', 'deletion']);

it('opens a new export once the one before is closed', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $old = DataRightsRequest::factory()->create(['person_id' => $person->id, 'requested_by' => $user->id, 'type' => 'export']);
    DB::table('data_rights_requests')->where('id', $old->id)->update(['status' => 'cancelled']);

    PeopleFixtures::web($user, stepUp: true);
    PeopleFixtures::form('post', drqUrl($person), ['type' => 'export'], '/app/account/data-rights')->assertStatus(303)->assertSessionHasNoErrors();

    expect(DataRightsRequest::query()->where('person_id', $person->id)->where('status', 'received')->count())->toBe(1);
});

it('lets a family manager ask for a dependant, as acting for them', function (): void {
    [$user, , , $child] = drqFamily();
    PeopleFixtures::web($user, stepUp: true);

    PeopleFixtures::form('post', drqUrl($child), ['type' => 'export'], '/app/account/data-rights')->assertStatus(303)->assertSessionHasNoErrors();

    $request = drqOnly($child, 'export');
    expect($request->requested_by)->toBe($user->id)
        ->and(ExportJob::query()->sole()->person_id)->toBe($child->id);
    ActingFor::assertAuditedActingFor($child->id, 'data_request.created');
});

it('answers 404 to a caregiver, a stranger and an adult who does not manage, on the website and in the app', function (string $who, string $type): void {
    [$manager, $holder, $group, $child] = drqFamily();
    $asker = match ($who) {
        'caregiver' => drqCaregiver($child),
        'stranger' => PeopleFixtures::patient('Stranger One')[0],
        'adult' => (function () use ($group): User {
            [$adult, $own] = PeopleFixtures::patient('Salma Khatun');
            PeopleFixtures::adult($group, $own, manages: false);

            return $adult;
        })(),
    };

    PeopleFixtures::web($asker, stepUp: true);
    PeopleFixtures::form('post', drqUrl($child), ['type' => $type, 'details' => 'Wrong birth date.'], '/app/account/data-rights')->assertNotFound();
    PeopleFixtures::api('post', "/api/v1/profiles/{$child->id}/data-requests", ['type' => $type, 'details' => 'Wrong birth date.'], PeopleFixtures::app($asker, stepUp: true))
        ->assertNotFound();
    PeopleFixtures::api('get', "/api/v1/profiles/{$child->id}/data-requests", [], PeopleFixtures::app($asker))->assertNotFound();

    expect(DataRightsRequest::query()->count())->toBe(0);
    Queue::assertNothingPushed();
})->with(['caregiver', 'stranger', 'adult'])->with(['export', 'correction', 'deletion']);

it('answers 404 to a caregiver who asks for the data of the adult they care for', function (): void {
    [, $rahima] = PeopleFixtures::patient('Rahima Begum');
    $caregiver = drqCaregiver($rahima);

    PeopleFixtures::web($caregiver, stepUp: true);
    PeopleFixtures::form('post', drqUrl($rahima), ['type' => 'export'], '/app/account/data-rights')->assertNotFound();
    PeopleFixtures::api('post', "/api/v1/profiles/{$rahima->id}/data-requests", ['type' => 'export'], PeopleFixtures::app($caregiver, stepUp: true))->assertNotFound();

    expect(DataRightsRequest::query()->count())->toBe(0);
});

it('lets a removed dependant be exported inside the restore window, and nothing else', function (): void {
    [$user, , $group, $child] = drqFamily();
    drqRemove($user, $group, $child);

    PeopleFixtures::web($user, stepUp: true);
    foreach (['correction', 'deletion'] as $type) {
        PeopleFixtures::form('post', drqUrl($child), ['type' => $type, 'details' => 'Wrong birth date.'], '/app/account/data-rights')->assertNotFound();
        PeopleFixtures::api('post', "/api/v1/profiles/{$child->id}/data-requests", ['type' => $type, 'details' => 'Wrong birth date.'], PeopleFixtures::app($user, stepUp: true))
            ->assertNotFound();
    }
    PeopleFixtures::web($user, stepUp: true);
    PeopleFixtures::form('post', drqUrl($child), ['type' => 'export'], '/app/account/data-rights')->assertStatus(303)->assertSessionHasNoErrors();

    expect(DataRightsRequest::query()->pluck('type')->all())->toBe(['export']);
    [, $props] = PeopleFixtures::page('/app/account/data-rights');
    expect(array_column($props['requests']['data'], 'requestId'))->toBe([drqOnly($child, 'export')->id]);
});

it('answers 404 for a removed dependant once the restore window is over', function (): void {
    [$user, , $group, $child] = drqFamily();
    drqRemove($user, $group, $child);
    $this->clock->advance('31 days');

    PeopleFixtures::web($user, stepUp: true);
    PeopleFixtures::form('post', drqUrl($child), ['type' => 'export'], '/app/account/data-rights')->assertNotFound();
    PeopleFixtures::api('post', "/api/v1/profiles/{$child->id}/data-requests", ['type' => 'export'], PeopleFixtures::app($user, stepUp: true))->assertNotFound();

    [, $props] = PeopleFixtures::page('/app/account/data-rights');
    expect(array_column($props['people'], 'personId'))->not->toContain($child->id)
        ->and(DataRightsRequest::query()->count())->toBe(0);
});

it('shows a removed dependant only its export requests, never an older correction', function (): void {
    [$user, , $group, $child] = drqFamily();
    PeopleFixtures::web($user);
    PeopleFixtures::form('post', drqUrl($child), ['type' => 'correction', 'details' => 'Wrong birth date.'], '/app/account/data-rights')->assertStatus(303);
    drqRemove($user, $group, $child);

    PeopleFixtures::web($user);
    [, $props] = PeopleFixtures::page('/app/account/data-rights');

    expect($props['requests']['data'])->toBe([]);
});

it('lists the requests of the own person and of each dependant managed, newest first, and nobody else\'s', function (): void {
    [$user, $holder, , $child] = drqFamily();
    [$other, $stranger] = PeopleFixtures::patient('Stranger One');
    DataRightsRequest::factory()->create(['person_id' => $stranger->id, 'requested_by' => $other->id, 'type' => 'correction', 'details_enc' => 'Not yours.']);

    PeopleFixtures::web($user, stepUp: true);
    PeopleFixtures::form('post', drqUrl($holder), ['type' => 'export'], '/app/account/data-rights')->assertStatus(303);
    $this->clock->advance('1 minute');
    PeopleFixtures::form('post', drqUrl($child), ['type' => 'correction', 'details' => 'Her name is Tuni Ali.'], '/app/account/data-rights')->assertStatus(303);

    [$component, $props] = PeopleFixtures::page('/app/account/data-rights');
    $rows = $props['requests']['data'];
    $export = drqOnly($holder, 'export');

    expect(AccountsPagesContract::mismatches($component, $props))->toBe([])
        ->and(array_column($rows, 'type'))->toBe(['correction', 'export'])
        ->and($rows[0]['person'])->toEqual(['personId' => $child->id, 'name' => 'Tuni'])
        ->and($rows[0]['export'])->toBeNull()
        ->and($rows[0]['cancelUrl'])->toBe('/app/data-requests/'.drqOnly($child, 'correction')->id.'/cancel')
        ->and($rows[1]['requestId'])->toBe($export->id)
        ->and($rows[1]['status'])->toBe('received')
        ->and($rows[1]['origin'])->toBe('request')
        ->and($rows[1]['export'])->toEqual(['status' => 'queued', 'expiresAt' => null, 'downloadsLeft' => 3])
        ->and($rows[1]['downloadUrl'])->toBeNull()
        ->and($rows[1]['cancelUrl'])->toBe("/app/data-requests/{$export->id}/cancel")
        ->and(json_encode($props))->not->toContain('Not yours.');
});

it('cancels an open request without a step-up, from every open status', function (string $status): void {
    [$user, $person] = PeopleFixtures::patient();
    $request = DataRightsRequest::factory()->create(['person_id' => $person->id, 'requested_by' => $user->id, 'type' => 'deletion']);
    if ($status !== 'received') {
        DB::table('data_rights_requests')->where('id', $request->id)->update(['status' => 'in_progress']);
    }
    if ($status === 'waiting_patient') {
        DB::table('data_rights_requests')->where('id', $request->id)->update(['status' => 'waiting_patient']);
    }

    PeopleFixtures::web($user);
    PeopleFixtures::form('post', "/app/data-requests/{$request->id}/cancel", [], '/app/account/data-rights')->assertStatus(303)->assertSessionHasNoErrors();

    $request->refresh();
    expect($request->status)->toBe('cancelled')
        ->and($request->closed_at)->not->toBeNull()
        ->and(AccessFixtures::audits('data_request.cancelled'))->toHaveCount(1)
        ->and(AccessFixtures::notices($user, 'accounts.data_request_updated'))->toBe(0);
    [, $props] = PeopleFixtures::page('/app/account/data-rights');
    expect($props['requests']['data'][0]['status'])->toBe('cancelled')
        ->and($props['requests']['data'][0]['cancelUrl'])->toBeNull();
})->with(['received', 'in_progress', 'waiting_patient']);

it('refuses to cancel a request that is already closed', function (string $status): void {
    [$user, $person] = PeopleFixtures::patient();
    $request = DataRightsRequest::factory()->create(['person_id' => $person->id, 'requested_by' => $user->id, 'type' => 'correction', 'details_enc' => 'x']);
    DB::table('data_rights_requests')->where('id', $request->id)->update(['status' => 'in_progress']);
    DB::table('data_rights_requests')->where('id', $request->id)->update(['status' => $status]);

    PeopleFixtures::web($user);
    $answer = PeopleFixtures::form('post', "/app/data-requests/{$request->id}/cancel", [], '/app/account/data-rights')->assertStatus(303);
    expect(PeopleFixtures::errors($answer))->toHaveKey('form');
    PeopleFixtures::api('post', "/api/v1/me/data-requests/{$request->id}/cancel", [], PeopleFixtures::app($user))
        ->assertStatus(409)->assertJsonPath('code', 'data_request_closed');

    expect($request->refresh()->status)->toBe($status)
        ->and(AccessFixtures::audits('data_request.cancelled'))->toBe([]);
})->with(['done', 'refused', 'cancelled']);

it('lets the other manager cancel a request about a shared dependant, and tells the one who asked', function (): void {
    [$user, , $group, $child] = drqFamily();
    [$second, $own] = PeopleFixtures::patient('Salma Khatun');
    PeopleFixtures::adult($group, $own, manages: true);
    $request = DataRightsRequest::factory()->create(['person_id' => $child->id, 'requested_by' => $user->id, 'type' => 'deletion']);

    PeopleFixtures::web($second);
    PeopleFixtures::form('post', "/app/data-requests/{$request->id}/cancel", [], '/app/account/data-rights')->assertStatus(303)->assertSessionHasNoErrors();

    expect($request->refresh()->status)->toBe('cancelled')
        ->and(AccessFixtures::notices($user, 'accounts.data_request_updated'))->toBe(1)
        ->and(AccessFixtures::notices($second, 'accounts.data_request_updated'))->toBe(0);
    ActingFor::assertAuditedActingFor($child->id, 'data_request.cancelled');
});

it('answers 404 to a cancel by a caregiver, a stranger and for an unknown request', function (): void {
    [$user, , , $child] = drqFamily();
    $request = DataRightsRequest::factory()->create(['person_id' => $child->id, 'requested_by' => $user->id, 'type' => 'deletion']);
    $missing = '018f0000-0000-7000-8000-000000000001';

    foreach ([drqCaregiver($child), PeopleFixtures::patient('Stranger One')[0]] as $asker) {
        PeopleFixtures::web($asker);
        PeopleFixtures::form('post', "/app/data-requests/{$request->id}/cancel", [], '/app/account/data-rights')->assertNotFound();
        PeopleFixtures::api('post', "/api/v1/me/data-requests/{$request->id}/cancel", [], PeopleFixtures::app($asker))->assertNotFound();
    }
    PeopleFixtures::web($user);
    PeopleFixtures::form('post', "/app/data-requests/{$missing}/cancel", [], '/app/account/data-rights')->assertNotFound();
    PeopleFixtures::api('post', "/api/v1/me/data-requests/{$missing}/cancel", [], PeopleFixtures::app($user))->assertNotFound();

    expect($request->refresh()->status)->toBe('received');
});

it('closes the correction of a removed dependant with the removal; under removed_record only the export can be cancelled', function (): void {
    [$user, , $group, $child] = drqFamily();
    $export = DataRightsRequest::factory()->create(['person_id' => $child->id, 'requested_by' => $user->id, 'type' => 'export']);
    $correction = DataRightsRequest::factory()->create(['person_id' => $child->id, 'requested_by' => $user->id, 'type' => 'correction', 'details_enc' => 'x']);
    drqRemove($user, $group, $child);
    expect($correction->refresh()->status)->toBe('cancelled');

    PeopleFixtures::web($user);
    PeopleFixtures::form('post', "/app/data-requests/{$correction->id}/cancel", [], '/app/account/data-rights')->assertNotFound();
    PeopleFixtures::form('post', "/app/data-requests/{$export->id}/cancel", [], '/app/account/data-rights')->assertStatus(303)->assertSessionHasNoErrors();

    expect($export->refresh()->status)->toBe('cancelled');
});

it('serves the app: the own request, a dependant\'s request, the lists and the cancel', function (): void {
    [$user, $holder, , $child] = drqFamily();
    $headers = PeopleFixtures::app($user, stepUp: true);

    $made = PeopleFixtures::api('post', '/api/v1/me/data-requests', ['type' => 'export'], [...$headers, 'Idempotency-Key' => (string) Str::uuid()])->assertCreated();
    $this->clock->advance('1 minute');
    $forChild = PeopleFixtures::api('post', "/api/v1/profiles/{$child->id}/data-requests", ['type' => 'correction', 'details' => 'Her name is Tuni Ali.'], [...$headers, 'Idempotency-Key' => (string) Str::uuid()])->assertCreated();

    $made->assertJsonPath('person_id', $holder->id)->assertJsonPath('type', 'export')->assertJsonPath('status', 'received')
        ->assertJsonPath('origin', 'request')->assertJsonPath('export.status', 'queued')->assertJsonPath('export.downloads_left', 3);
    expect((string) $made->headers->get('Cache-Control'))->toContain('no-store');
    $forChild->assertJsonPath('person_id', $child->id)->assertJsonPath('export', null);
    expect($made->json())->not->toHaveKey('details')
        ->and(ExportJob::query()->sole()->person_id)->toBe($holder->id);

    $mine = PeopleFixtures::api('get', '/api/v1/me/data-requests', [], $headers)->assertOk();
    $hers = PeopleFixtures::api('get', "/api/v1/profiles/{$child->id}/data-requests", [], $headers)->assertOk();
    expect(array_column($mine->json('data'), 'id'))->toBe([$made->json('id')])
        ->and(array_column($hers->json('data'), 'id'))->toBe([$forChild->json('id')])
        ->and($mine->json('meta.has_more'))->toBeFalse();

    PeopleFixtures::api('post', '/api/v1/me/data-requests/'.$forChild->json('id').'/cancel', [], PeopleFixtures::app($user))
        ->assertOk()->assertJsonPath('status', 'cancelled');
    expect(drqOnly($child, 'correction')->status)->toBe('cancelled');
});

it('asks the app for a step-up and the cool-off as problem+json', function (): void {
    [$user] = PeopleFixtures::patient();

    PeopleFixtures::api('post', '/api/v1/me/data-requests', ['type' => 'export'], RightsFixtures::making($user))
        ->assertStatus(403)->assertJsonPath('code', 'step_up_required');
    $user->forceFill(['pin_reset_at' => CarbonImmutable::now()->subHour()])->save();
    PeopleFixtures::api('post', '/api/v1/me/data-requests', ['type' => 'deletion'], RightsFixtures::making($user, stepUp: true))
        ->assertStatus(409)->assertJsonPath('code', 'cooloff_active');
    PeopleFixtures::api('post', '/api/v1/me/data-requests', ['type' => 'correction'], RightsFixtures::making($user))
        ->assertStatus(422)->assertJsonPath('code', 'validation_failed');

    expect(DataRightsRequest::query()->count())->toBe(0);
});

it('replays the first answer for the same Idempotency-Key and writes one request', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $headers = [...PeopleFixtures::app($user), 'Idempotency-Key' => '01900000-0000-7000-8000-00000000d001'];
    $form = ['type' => 'correction', 'details' => 'My name is spelt Rahima Begum.'];

    $first = PeopleFixtures::api('post', '/api/v1/me/data-requests', $form, $headers)->assertCreated();
    $second = PeopleFixtures::api('post', '/api/v1/me/data-requests', $form, $headers)->assertCreated();

    $second->assertHeader('Idempotent-Replayed', 'true')->assertJsonPath('id', $first->json('id'));
    expect(DataRightsRequest::query()->where('person_id', $person->id)->count())->toBe(1);
});

it('counts every ask on the exports limiter: the sixth in a day waits', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    PeopleFixtures::web($user);
    $form = ['type' => 'correction', 'details' => 'My name is spelt Rahima Begum.'];

    foreach (range(1, 5) as $ignored) {
        PeopleFixtures::form('post', drqUrl($person), $form, '/app/account/data-rights')->assertStatus(303);
    }
    test()->postJson(drqUrl($person), $form)->assertStatus(429)->assertJsonPath('code', 'too_many_attempts');

    expect(DataRightsRequest::query()->count())->toBe(5);
});

it('refuses the wrong account kind and a guest on every route', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $request = DataRightsRequest::factory()->create(['person_id' => $person->id, 'requested_by' => $user->id, 'type' => 'deletion']);
    $routes = [
        ['get', '/app/account/data-rights'], ['post', drqUrl($person)], ['post', "/app/data-requests/{$request->id}/cancel"],
    ];
    $api = [
        ['post', '/api/v1/me/data-requests'], ['get', '/api/v1/me/data-requests'], ['post', "/api/v1/profiles/{$person->id}/data-requests"],
        ['get', "/api/v1/profiles/{$person->id}/data-requests"], ['post', "/api/v1/me/data-requests/{$request->id}/cancel"],
    ];

    foreach ($routes as [$method, $url]) {
        test()->json($method, $url, ['type' => 'deletion'])->assertUnauthorized();
    }
    foreach ($api as [$method, $url]) {
        PeopleFixtures::api($method, $url, ['type' => 'deletion'])->assertUnauthorized();
    }

    $staff = AccessFixtures::actor(['OPS']);
    foreach ($routes as [$method, $url]) {
        test()->json($method, $url, ['type' => 'deletion'])->assertForbidden()->assertJsonPath('code', 'wrong_surface');
    }
    $doctor = FlowsFixtures::login(['DOC']);
    foreach ($api as [$method, $url]) {
        PeopleFixtures::api($method, $url, ['type' => 'deletion'], ['Authorization' => 'Bearer '.FlowsFixtures::bareToken($doctor, ['app:doctor'])])->assertForbidden();
    }

    expect($request->refresh()->status)->toBe('received')
        ->and(DataRightsRequest::query()->count())->toBe(1)
        ->and($staff->account_kind)->toBe('staff');
});

it('stays open to a person whose required consent is not current', function (): void {
    $user = FlowsFixtures::patient(consent: false);
    $person = Person::query()->where('user_id', $user->id)->sole();
    $user->forceFill(['consent_check_due' => true])->save();

    PeopleFixtures::web($user, stepUp: true);
    PeopleFixtures::visit('/app/account')->assertRedirect('/app/consent/renew');
    PeopleFixtures::visit('/app/account/data-rights')->assertOk();
    PeopleFixtures::form('post', drqUrl($person), ['type' => 'deletion'], '/app/account/data-rights')->assertStatus(303)->assertSessionHasNoErrors();
    $request = drqOnly($person, 'deletion');
    PeopleFixtures::form('post', "/app/data-requests/{$request->id}/cancel", [], '/app/account/data-rights')->assertStatus(303)->assertSessionHasNoErrors();
    $headers = PeopleFixtures::app($user, stepUp: true);
    PeopleFixtures::api('post', '/api/v1/me/data-requests', ['type' => 'deletion'], [...$headers, 'Idempotency-Key' => (string) Str::uuid()])->assertCreated();
    PeopleFixtures::api('get', '/api/v1/me/data-requests', [], $headers)->assertOk();

    expect($request->refresh()->status)->toBe('cancelled');
});
