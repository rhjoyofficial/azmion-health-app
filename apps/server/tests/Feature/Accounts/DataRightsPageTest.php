<?php

declare(strict_types=1);

use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Http\Middleware\HandleInertiaRequests;
use App\Modules\Accounts\Jobs\ExportDataJob;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Foundation\Models\ExportJob;
use App\Modules\Foundation\Support\AuthProblem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Support\AccessFixtures;
use Tests\Support\AccountsPagesContract;
use Tests\Support\PeopleFixtures;
use Tests\Support\RightsFixtures;

/*
 * plan-WP-08 decisions 30, 35 and 41 (group D1), with the review of the patient screens of 22 Dec. The page asks for the
 * file with an Inertia request, which cannot save a file: that request is checked in full, counts and logs nothing, and
 * sends the browser to the same address, whose plain GET counts, logs and streams. The download has its own limit (3 a
 * file), so it does not use up the 5 requests a day. A page address may name the person it starts on.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

afterEach(function (): void {
    RightsFixtures::cleanFiles();
});

function drpUrl(DataRightsRequest $request): string
{
    return "/app/data-requests/{$request->id}/download";
}

/** The GET of the page's own button: an Inertia visit with the current asset version. */
function drpInertia(DataRightsRequest $request): TestResponse
{
    app()->forgetScopedInstances();

    return test()->get(drpUrl($request), [
        'X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
        'X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'text/html, application/xhtml+xml', 'referer' => url('/app/account/data-rights'),
    ]);
}

/** @return array{int, int, int} downloads counted, access log rows and audit rows of this request */
function drpTraces(DataRightsRequest $request, ExportJob $job): array
{
    return [
        (int) DB::table('export_jobs')->where('id', $job->id)->value('download_count'),
        DB::table('access_logs')->where('subject_id', $request->id)->count(),
        count(AccessFixtures::audits('export.downloaded')),
    ];
}

it('sends the page\'s own request to the same address and counts nothing; the plain GET counts once', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    [$request, $job] = RightsFixtures::export($user, $person);
    PeopleFixtures::web($user, stepUp: true);

    drpInertia($request)->assertStatus(409)->assertHeader('X-Inertia-Location', url(drpUrl($request)));
    $before = drpTraces($request, $job);
    $answer = PeopleFixtures::visit(drpUrl($request))->assertOk()->assertHeader('Content-Type', 'application/zip');

    expect($before)->toBe([0, 0, 0])
        ->and(array_keys(RightsFixtures::unzip($answer->streamedContent())))->toContain('data.json')
        ->and(drpTraces($request, $job))->toBe([1, 1, 1]);
});

it('refuses the page\'s own request with the words or the step-up on the page, and counts nothing', function (string $case, string $sees): void {
    if ($case === 'not ready') {
        Queue::fake([ExportDataJob::class]);
    }
    [$user, $person] = PeopleFixtures::patient();
    [$request, $job] = RightsFixtures::export($user, $person);
    if ($case === 'used up') {
        DB::table('export_jobs')->where('id', $job->id)->update(['download_count' => 3]);
    }
    if ($case === 'cool-off') {
        $user->forceFill(['pin_reset_at' => CarbonImmutable::now()->subHour()])->save();
    }
    if ($case === 'file gone') {
        DB::table('files')->where('id', $job->file_id)->update(['deleted_at' => $this->clock->now()->format('Y-m-d H:i:s.uP')]);
    }
    if ($case === 'past its hour') {
        $this->clock->advance('24 hours');
    }
    $before = drpTraces($request, $job);
    PeopleFixtures::web($user, stepUp: $case !== 'no step-up');

    $answer = drpInertia($request)->assertStatus(303)->assertRedirect('/app/account/data-rights')->assertHeaderMissing('X-Inertia-Location');

    str_contains($sees, '_') ? $answer->assertSessionHas(AuthProblem::FLASH.'.code', $sees) : $answer->assertSessionHasErrors($sees);
    expect(drpTraces($request, $job))->toBe($before);
})->with([
    ['no step-up', 'step_up_required'], ['cool-off', 'cooloff_active'], ['not ready', 'form'], ['past its hour', 'form'], ['used up', 'form'], ['file gone', 'form'],
]);

it('answers 404 to the page\'s own request of a stranger and for a request that is no export', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    [$request, $job] = RightsFixtures::export($user, $person);
    $correction = DataRightsRequest::factory()->create(['person_id' => $person->id, 'requested_by' => $user->id, 'type' => 'correction']);

    PeopleFixtures::web($user, stepUp: true);
    drpInertia($correction)->assertNotFound();
    PeopleFixtures::web(PeopleFixtures::patient('Stranger One')[0], stepUp: true);
    drpInertia($request)->assertNotFound();

    expect(drpTraces($request, $job))->toBe([0, 0, 0]);
});

it('gives all three downloads of a file on the day it was asked for, after both GETs of the page each time', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    [$request, $job] = RightsFixtures::export($user, $person);
    PeopleFixtures::web($user, stepUp: true);

    foreach (range(1, 3) as $ignored) {
        drpInertia($request)->assertStatus(409);
        PeopleFixtures::visit(drpUrl($request))->assertOk();
    }
    PeopleFixtures::visit(drpUrl($request))->assertRedirect('/app/account/data-rights')->assertSessionHasErrors('form');
    // The downloads used none of the 5 requests a day.
    PeopleFixtures::form('post', "/app/people/{$person->id}/data-requests", ['type' => 'deletion'], '/app/account/data-rights')->assertStatus(303)->assertSessionHasNoErrors();

    expect(drpTraces($request, $job))->toBe([3, 3, 3]);
});

it('gives the app its downloads on the limit of the file, not on the requests of the day', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    app(SettingsService::class)->asSystem()->set('data_rights.export_max_downloads', 6, SettingScope::global(), 'Test');
    [$request, $job] = RightsFixtures::export($user, $person);
    $headers = PeopleFixtures::app($user, stepUp: true);

    foreach (range(1, 6) as $ignored) {
        PeopleFixtures::api('get', "/api/v1/me/data-requests/{$request->id}/download", [], $headers)->assertOk();
    }
    PeopleFixtures::api('get', "/api/v1/me/data-requests/{$request->id}/download", [], $headers)->assertStatus(410)->assertJsonPath('code', 'export_gone');

    expect(drpTraces($request, $job)[0])->toBe(6);
});

it('needs words for the patient before a request waits for them', function (string $type): void {
    [$user, $person] = PeopleFixtures::patient();
    $request = DataRightsRequest::factory()->create(['person_id' => $person->id, 'requested_by' => $user->id, 'type' => $type]);
    $request->forceFill(['status' => 'in_progress'])->save();
    RightsFixtures::panel(AccessFixtures::staff(['OPS'], 'Ops One'));
    $url = "/admin/data-requests/{$request->id}";

    PeopleFixtures::form('patch', $url, ['status' => 'waiting_patient', 'outcome' => '  '], $url)->assertSessionHasErrors('outcome');
    $kept = $request->refresh()->status;
    PeopleFixtures::form('patch', $url, ['status' => 'waiting_patient', 'outcome' => 'Which report do you mean?'], $url)->assertSessionHasNoErrors();

    expect($kept)->toBe('in_progress')
        ->and($request->refresh()->status)->toBe('waiting_patient')
        ->and($request->outcome_enc)->toBe('Which report do you mean?');
})->with(['correction', 'deletion']);

it('starts on the person the address names, only when the page offers that person', function (string $who): void {
    [$user, $holder, , $child] = RightsFixtures::family();
    [, $stranger] = PeopleFixtures::patient('Stranger One');
    $asked = match ($who) {
        'own person' => $holder->id,
        'dependant' => $child->id,
        'dependant, capitals' => strtoupper($child->id),
        'stranger' => $stranger->id,
        'nobody' => '01900000-0000-7000-8000-000000000001',
        default => $who,
    };
    PeopleFixtures::web($user);

    [$component, $props] = PeopleFixtures::page('/app/account/data-rights'.($who === 'none' ? '' : '?'.http_build_query(['person' => $asked])));

    expect(AccountsPagesContract::mismatches($component, $props))->toBe([])
        ->and($props['selectedPersonId'])->toBe(match ($who) {
            'own person' => $holder->id, 'dependant', 'dependant, capitals' => $child->id, default => null,
        })
        ->and(json_encode($props))->not->toContain($stranger->id);
})->with(['own person', 'dependant', 'dependant, capitals', 'stranger', 'nobody', 'not-an-id', 'none']);

it('takes a person given as a list for no person at all', function (): void {
    [$user, , , $child] = RightsFixtures::family();
    PeopleFixtures::web($user);

    expect(PeopleFixtures::page("/app/account/data-rights?person[]={$child->id}")[1]['selectedPersonId'])->toBeNull();
});
