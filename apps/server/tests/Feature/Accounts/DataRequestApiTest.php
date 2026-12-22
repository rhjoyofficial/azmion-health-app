<?php

declare(strict_types=1);

use App\Modules\Accounts\Jobs\ExportDataJob;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\Person;
use App\Modules\Foundation\Models\ExportJob;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AccessFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RightsFixtures;

/*
 * plan-WP-08 decision 29 (group D1), the app side of DataRequestLifeTest with the `Idempotency-Key` every IDEM route
 * asks for (spec/05 1.6). These are the correct forms of the cases of DataRequestLifeTest that called the two IDEM
 * POSTs without a key (or with a key that is no UUID), and of its audit-text case; that file is left as it was pushed.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    Queue::fake([ExportDataJob::class]);
});

it('asks for the key on the two routes that make a request, after the person is found', function (): void {
    [$user, , , $child] = RightsFixtures::family();
    [$stranger] = PeopleFixtures::patient('Stranger One');
    $form = ['type' => 'correction', 'details' => 'Wrong birth date.'];

    PeopleFixtures::api('post', '/api/v1/me/data-requests', $form, PeopleFixtures::app($user))
        ->assertStatus(400)->assertJsonPath('code', 'idempotency_key_required');
    PeopleFixtures::api('post', "/api/v1/profiles/{$child->id}/data-requests", $form, PeopleFixtures::app($user))
        ->assertStatus(400)->assertJsonPath('code', 'idempotency_key_required');
    PeopleFixtures::api('post', "/api/v1/profiles/{$child->id}/data-requests", $form, PeopleFixtures::app($stranger))->assertNotFound();

    expect(DataRightsRequest::query()->count())->toBe(0);
});

it('keeps the words of a correction out of the audit trail', function (): void {
    [$user, $person] = PeopleFixtures::patient();

    PeopleFixtures::api('post', '/api/v1/me/data-requests', ['type' => 'correction', 'details' => 'The doctor wrote a penicillin allergy that I do not have.'], RightsFixtures::making($user))
        ->assertCreated();

    $text = RightsFixtures::auditText('data_request.created');
    expect($text)->toContain(DataRightsRequest::query()->where('person_id', $person->id)->sole()->id)
        ->and($text)->not->toContain('penicillin')
        ->and($text)->not->toContain('doctor wrote');
});

it('keeps one open export and one open deletion per person: the app gets the open one back with 200', function (string $type): void {
    [$user, $person] = PeopleFixtures::patient();

    $first = PeopleFixtures::api('post', '/api/v1/me/data-requests', ['type' => $type], RightsFixtures::making($user, stepUp: true))->assertCreated();
    $this->clock->advance('1 minute');
    $again = PeopleFixtures::api('post', '/api/v1/me/data-requests', ['type' => $type], RightsFixtures::making($user, stepUp: true));

    $again->assertOk()->assertJsonPath('id', $first->json('id'));
    expect(DataRightsRequest::query()->where('person_id', $person->id)->where('type', $type)->count())->toBe(1)
        ->and(ExportJob::query()->count())->toBe($type === 'export' ? 1 : 0)
        ->and(AccessFixtures::audits('data_request.created'))->toHaveCount(1);
    Queue::assertPushed(ExportDataJob::class, $type === 'export' ? 1 : 0);
})->with(['export', 'deletion']);

it('lets the app export a removed dependant inside the restore window, and nothing else', function (): void {
    [$user, , $group, $child] = RightsFixtures::family();
    RightsFixtures::remove($user, $group, $child);

    foreach (['correction', 'deletion'] as $type) {
        PeopleFixtures::api('post', "/api/v1/profiles/{$child->id}/data-requests", ['type' => $type, 'details' => 'Wrong birth date.'], RightsFixtures::making($user, stepUp: true))
            ->assertNotFound();
    }
    $made = PeopleFixtures::api('post', "/api/v1/profiles/{$child->id}/data-requests", ['type' => 'export'], RightsFixtures::making($user, stepUp: true))->assertCreated();
    DataRightsRequest::factory()->create(['person_id' => $child->id, 'requested_by' => $user->id, 'type' => 'correction', 'details_enc' => 'Older.']);

    $list = PeopleFixtures::api('get', "/api/v1/profiles/{$child->id}/data-requests", [], PeopleFixtures::app($user))->assertOk();
    expect(array_column($list->json('data'), 'id'))->toBe([$made->json('id')])
        ->and(DataRightsRequest::query()->where('requested_by', $user->id)->where('origin', 'request')->where('type', 'export')->count())->toBe(1);

    $this->clock->advance('31 days');
    PeopleFixtures::api('post', "/api/v1/profiles/{$child->id}/data-requests", ['type' => 'export'], RightsFixtures::making($user, stepUp: true))->assertNotFound();
    PeopleFixtures::api('get', "/api/v1/profiles/{$child->id}/data-requests", [], PeopleFixtures::app($user))->assertNotFound();
});

it('serves the app: the own request, a dependant\'s request, the lists and the cancel', function (): void {
    [$user, $holder, , $child] = RightsFixtures::family();

    $made = PeopleFixtures::api('post', '/api/v1/me/data-requests', ['type' => 'export'], RightsFixtures::making($user, stepUp: true))->assertCreated();
    $this->clock->advance('1 minute');
    $forChild = PeopleFixtures::api('post', "/api/v1/profiles/{$child->id}/data-requests", ['type' => 'correction', 'details' => 'Her name is Tuni Ali.'], RightsFixtures::making($user))
        ->assertCreated();

    $made->assertJsonPath('person_id', $holder->id)->assertJsonPath('type', 'export')->assertJsonPath('status', 'received')
        ->assertJsonPath('origin', 'request')->assertJsonPath('export.status', 'queued')->assertJsonPath('export.downloads_left', 3)
        ->assertJsonPath('export.expires_at', null)->assertJsonPath('closed_at', null);
    $forChild->assertJsonPath('person_id', $child->id)->assertJsonPath('export', null);
    expect((string) $made->headers->get('Cache-Control'))->toContain('no-store')
        ->and($made->json())->not->toHaveKey('details')
        ->and($forChild->json())->not->toHaveKey('details')
        ->and(ExportJob::query()->sole()->person_id)->toBe($holder->id)
        ->and(CarbonImmutable::parse($made->json('due_at'))->equalTo($this->clock->now()->subMinute()->addDays(30)))->toBeTrue();
    Queue::assertPushedOn('reports', ExportDataJob::class);

    $headers = PeopleFixtures::app($user);
    $mine = PeopleFixtures::api('get', '/api/v1/me/data-requests', [], $headers)->assertOk();
    $hers = PeopleFixtures::api('get', "/api/v1/profiles/{$child->id}/data-requests", [], $headers)->assertOk();
    expect(array_column($mine->json('data'), 'id'))->toBe([$made->json('id')])
        ->and(array_column($hers->json('data'), 'id'))->toBe([$forChild->json('id')])
        ->and($mine->json('meta.has_more'))->toBeFalse()
        ->and(json_encode($hers->json()))->not->toContain('Tuni Ali');

    PeopleFixtures::api('post', '/api/v1/me/data-requests/'.$forChild->json('id').'/cancel', [], $headers)
        ->assertOk()->assertJsonPath('status', 'cancelled')->assertJsonPath('id', $forChild->json('id'));
    expect(DataRightsRequest::query()->findOrFail($forChild->json('id'))->status)->toBe('cancelled');
});

it('asks the app for a step-up and the cool-off as problem+json, and names the field of a refused form', function (): void {
    [$user] = PeopleFixtures::patient();

    PeopleFixtures::api('post', '/api/v1/me/data-requests', ['type' => 'export'], RightsFixtures::making($user))
        ->assertStatus(403)->assertJsonPath('code', 'step_up_required');
    PeopleFixtures::api('post', '/api/v1/me/data-requests', ['type' => 'deletion'], RightsFixtures::making($user))
        ->assertStatus(403)->assertJsonPath('code', 'step_up_required');
    $user->forceFill(['pin_reset_at' => CarbonImmutable::now()->subHour()])->save();
    foreach (['export', 'deletion'] as $type) {
        PeopleFixtures::api('post', '/api/v1/me/data-requests', ['type' => $type], RightsFixtures::making($user, stepUp: true))
            ->assertStatus(409)->assertJsonPath('code', 'cooloff_active');
    }
    $refused = PeopleFixtures::api('post', '/api/v1/me/data-requests', ['type' => 'correction'], RightsFixtures::making($user))
        ->assertStatus(422)->assertJsonPath('code', 'validation_failed');

    expect($refused->json('errors'))->toHaveKey('details')
        ->and(DataRightsRequest::query()->count())->toBe(0);
    Queue::assertNothingPushed();
});

it('replays the first answer for the same Idempotency-Key and writes one request', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $headers = RightsFixtures::making($user);
    $form = ['type' => 'correction', 'details' => 'My name is spelt Rahima Begum.'];

    $first = PeopleFixtures::api('post', '/api/v1/me/data-requests', $form, $headers)->assertCreated();
    $second = PeopleFixtures::api('post', '/api/v1/me/data-requests', $form, $headers)->assertCreated();
    $other = PeopleFixtures::api('post', '/api/v1/me/data-requests', ['type' => 'correction', 'details' => 'Another thing.'], $headers);

    $second->assertHeader('Idempotent-Replayed', 'true')->assertJsonPath('id', $first->json('id'));
    $other->assertStatus(409)->assertJsonPath('code', 'idempotency_key_reused');
    expect(DataRightsRequest::query()->where('person_id', $person->id)->count())->toBe(1);
});

it('stays open in the app to a person whose required consent is not current', function (): void {
    $user = FlowsFixtures::patient(consent: false);
    $person = Person::query()->where('user_id', $user->id)->sole();
    $user->forceFill(['consent_check_due' => true])->save();
    $headers = PeopleFixtures::app($user);

    PeopleFixtures::api('get', '/api/v1/me', [], $headers)->assertStatus(403)->assertJsonPath('code', 'consent_required');
    $made = PeopleFixtures::api('post', '/api/v1/me/data-requests', ['type' => 'deletion'], RightsFixtures::making($user, stepUp: true))->assertCreated();
    PeopleFixtures::api('get', '/api/v1/me/data-requests', [], $headers)->assertOk()->assertJsonPath('data.0.id', $made->json('id'));
    PeopleFixtures::api('post', '/api/v1/me/data-requests/'.$made->json('id').'/cancel', [], $headers)->assertOk();

    expect(DB::table('data_rights_requests')->where('person_id', $person->id)->value('status'))->toBe('cancelled');
});
