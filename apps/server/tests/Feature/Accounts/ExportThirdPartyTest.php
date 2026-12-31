<?php

declare(strict_types=1);

use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Models\DataRightsRequest;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RightsFixtures;

/*
 * plan-WP-08 decision 30 (group D1), security finding of 22 Dec: whose words an export carries. A dependant can have
 * several managers. What one of them wrote to operations, and the answer to it, are that manager's correspondence: they
 * are in no export and on no page of another manager. A request the person made themself keeps its words.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

afterEach(function (): void {
    RightsFixtures::cleanFiles();
});

/** A dependant (page in English) with two managers. @return array{0: App\Models\User, 1: App\Models\User, 2: App\Modules\Accounts\Models\Person} */
function xtpTwoManagers(): array
{
    [$first, , $group, $child] = RightsFixtures::family();
    [$second, $own] = PeopleFixtures::patient('Salma Khatun');
    PeopleFixtures::adult($group, $own);
    DB::table('persons')->where('id', $child->id)->update(['preferred_language' => 'en']);

    return [$first, $second, $child];
}

/** A closed correction with the asker's words and the answer of operations. */
function xtpCorrection(string $personId, string $by): DataRightsRequest
{
    $request = DataRightsRequest::factory()->create(['person_id' => $personId, 'requested_by' => $by, 'type' => 'correction', 'details_enc' => 'Words of the asker 4711']);
    $request->forceFill(['status' => 'in_progress'])->save();
    $request->forceFill(['status' => 'done', 'outcome_enc' => 'Answer to the asker 4712'])->save();

    return $request->refresh();
}

it('keeps the words of one manager, and the answer to them, out of the export another manager takes', function (): void {
    [$first, $second, $child] = xtpTwoManagers();
    xtpCorrection($child->id, $first->id);

    [, $job] = RightsFixtures::export($second, $child);
    $zip = RightsFixtures::zip((string) $job->file_id);

    expect(implode("\n", $zip))->not->toContain('Words of the asker')
        ->and(implode("\n", $zip))->not->toContain('Answer to the asker')
        ->and($zip['summary.html'])->toContain('a correction · done · 2027-01-15');
});

it('keeps them out of the export the asking manager takes too: the file is about the dependant, whoever downloads it', function (): void {
    [$first, , $child] = xtpTwoManagers();
    xtpCorrection($child->id, $first->id);

    [, $job] = RightsFixtures::export($first, $child);
    $zip = RightsFixtures::zip((string) $job->file_id);

    expect(implode("\n", $zip))->not->toContain('Words of the asker')->and(implode("\n", $zip))->not->toContain('Answer to the asker');
});

it('keeps an adult\'s own words and the answer in their own export, and not what operations opened about them', function (): void {
    [$user, $person] = PeopleFixtures::patient('Rahima Begum');
    xtpCorrection($person->id, $user->id);
    $ops = AccessFixtures::staff(['OPS'], 'Ops One');
    DataRightsRequest::factory()->create(['person_id' => $person->id, 'requested_by' => $ops->id, 'type' => 'correction', 'details_enc' => 'Written by somebody else 4713']);

    [, $job] = RightsFixtures::export($user, $person);
    $page = RightsFixtures::zip((string) $job->file_id)['summary.html'];

    expect($page)->toContain('Words of the asker 4711')
        ->and($page)->toContain('Answer to the asker 4712')
        ->and($page)->not->toContain('Written by somebody else');
});

it('shows the answer on My data and in the app to the one who asked, and only the status to another manager', function (): void {
    [$first, $second, $child] = xtpTwoManagers();
    $request = xtpCorrection($child->id, $first->id);
    $outcomes = [];

    foreach (['asker' => $first, 'other' => $second] as $who => $user) {
        PeopleFixtures::web($user);
        [, $props] = PeopleFixtures::page('/app/account/data-rights');
        $row = array_column($props['requests']['data'], null, 'requestId')[$request->id];
        $api = PeopleFixtures::api('get', "/api/v1/profiles/{$child->id}/data-requests", [], PeopleFixtures::app($user))->assertOk()->json('data.0');
        $outcomes[$who] = [$row['status'], $row['outcome'], $api['status'], $api['outcome']];
    }

    expect($outcomes['asker'])->toBe(['done', 'Answer to the asker 4712', 'done', 'Answer to the asker 4712'])
        ->and($outcomes['other'])->toBe(['done', null, 'done', null]);
});

it('writes the last digits of an invited number only while the invitation waits, as the pages do', function (): void {
    [$first, $second, $child] = xtpTwoManagers();
    $row = ['person_id' => $child->id, 'invited_by' => $first->id];
    AccountInvitation::factory()->caregiver()->create([...$row, 'phone_last3' => '481', 'expires_at' => CarbonImmutable::now()->addDay()]);
    AccountInvitation::factory()->caregiver()->create([...$row, 'phone_last3' => '592', 'expires_at' => CarbonImmutable::now()->subMinute()]);
    AccountInvitation::factory()->caregiver()->create([...$row, 'phone_last3' => '603', 'expires_at' => CarbonImmutable::now()->addDay()])->forceFill(['status' => 'declined', 'responded_at' => CarbonImmutable::now()])->save();

    [, $job] = RightsFixtures::export($second, $child);
    $page = RightsFixtures::zip((string) $job->file_id)['summary.html'];

    expect($page)->toContain('number ending · 481')
        ->and($page)->not->toContain('· 592')
        ->and($page)->not->toContain('· 603')
        ->and($page)->toContain('declined');
});

it('never writes the digits of the number a dependant is moved to: no page shows them to another manager', function (): void {
    [$first, $second, $child] = xtpTwoManagers();
    $group = (string) DB::table('family_members')->where('person_id', $child->id)->whereNull('left_at')->value('family_group_id');
    AccountInvitation::factory()->create([
        'kind' => 'own_account', 'person_id' => $child->id, 'family_group_id' => $group, 'invite_code_hash' => null,
        'invited_by' => $first->id, 'phone_last3' => '714', 'expires_at' => CarbonImmutable::now()->addDay(),
    ]);

    [, $job] = RightsFixtures::export($second, $child);
    $page = RightsFixtures::zip((string) $job->file_id)['summary.html'];

    expect($page)->not->toContain('· 714')->and($page)->not->toContain('number ending');
});

it('names a caregiver only while they care for the person: an ended link keeps its scopes and dates, without the name', function (string $how): void {
    [$first, $second, $child] = xtpTwoManagers();
    RightsFixtures::caregiver($child, 'Nasrin Akter');
    RightsFixtures::caregiver($child, 'Former Carer');
    $former = DB::table('caregiver_links as l')->join('persons as p', 'p.user_id', '=', 'l.caregiver_user_id')->where('p.display_name', 'Former Carer')->value('l.id');
    DB::table('caregiver_links')->where('id', $former)->update(['accepted_at' => '2027-01-05 06:00:00+00', ...match ($how) {
        'ended by hand' => ['status' => 'revoked', 'revoked_at' => '2027-01-12 06:00:00+00'],
        'expired' => ['status' => 'expired', 'valid_until' => '2027-01-12 06:00:00+00'],
        // The page stops showing it at its last moment, before the job has said so.
        'past its end' => ['valid_until' => '2027-01-12 06:00:00+00'],
    }]);
    DB::table('access_grants')->where('caregiver_link_id', $former)->update(['revoked_at' => '2027-01-12 06:00:00+00']);

    [, $job] = RightsFixtures::export($second, $child);
    $zip = RightsFixtures::zip((string) $job->file_id);

    expect(implode("\n", $zip))->not->toContain('Former Carer')
        ->and($zip['summary.html'])->toContain('Nasrin Akter · active')
        ->and($zip['summary.html'])->toMatch('/<dd>ended · since · 2027-01-05 · until · 2027-01-12 · [^<]+<\/dd>/')
        ->and($zip['data.json'])->toContain((string) $former)
        ->and($job->refresh()->status)->toBe('ready');
})->with(['ended by hand', 'expired', 'past its end']);
