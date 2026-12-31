<?php

declare(strict_types=1);

use App\Modules\AI\Models\AiChatSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\BookingFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\HelperScene;
use Tests\Support\OpenApiAnswer;
use Tests\Support\PeopleFixtures;
use Tests\Support\QueueFixtures;
use Tests\Support\RosterFixtures;

uses(RefreshDatabase::class);

/* The page of the helper before a line is written, and the same talk for the apps (plan-WP-21, "Routes"): the same rights, the shapes of openapi.yaml. */

beforeEach(function (): void {
    $this->scene = HelperScene::signedUp();
});

/** @param  array<string, mixed>  $data */
function api21(string $method, string $path, array $data = [], ?string $shape = null): TestResponse
{
    app()->forgetScopedInstances();
    $answer = PeopleFixtures::api($method, '/api/v1/helper'.$path, $data, ['Authorization' => 'Bearer '.test()->token]);
    OpenApiAnswer::assertMatches('/helper'.($shape ?? $path), strtolower($method), $answer);

    return $answer;
}

it('shows the rule, the topics and the talk that is open, and begins none', function (): void {
    $page = $this->scene->page()->assertOk()->inertiaProps();

    expect($page)->toHaveKeys(['person', 'rule', 'topics', 'medicines', 'doctorsUrl', 'emergencyUrl'])->and($page['isOpen'])->toBeTrue()->and($page['talk'])->toBeNull()
        ->and($page['rule']['en'])->not->toBe('')->and(array_column($page['topics'], 'code'))->toContain('dry_throat')
        ->and(AiChatSession::query()->count())->toBe(0);

    $this->scene->say('Can I stop taking my tablets?');
    expect($this->scene->page()->inertiaProps('talk.id'))->toBe($this->scene->talkId);
    DB::table('ai_chat_sessions')->update(['started_at' => now()->subHours(30), 'last_message_at' => now()->subHours(25)]);
    expect($this->scene->page()->inertiaProps('talk'))->toBeNull();
});

it('goes from the menu to the own talk, and is nowhere for a stranger', function (): void {
    $this->scene->page(address: '/app/helper')->assertRedirect("/app/helper?person={$this->scene->person->id}");
    [$stranger] = PeopleFixtures::patient('Karim Uddin', '1985-01-01');
    $this->scene->page($stranger)->assertNotFound();
    $this->scene->page($stranger, '/app/helper?person='.Str::uuid7())->assertNotFound();
    $this->scene->page(BookingFixtures::caregiver($this->scene->person, ['bookings']))->assertNotFound();
    $this->scene->page(BookingFixtures::caregiver($this->scene->person, ['act_for']))->assertOk();
});

it('is the same talk for the app: beginning, a danger first, reading, sending to a doctor, the end', function (): void {
    $this->token = FlowsFixtures::bareToken($this->scene->user, ['app:patient']);
    QueueFixtures::shift(RosterFixtures::doctor(['DUT'], 'Farhana Haque'));
    $person = ['person_id' => $this->scene->person->id];
    expect(api21('GET', '?person_id='.$this->scene->person->id, shape: '')->assertOk()->json('data.talk'))->toBeNull();
    $id = api21('POST', '/conversations', $person)->assertCreated()->json('data.id');
    $one = '/conversations/{talk}';

    // No key and a text of the wrong kind stop no warning.
    api21('POST', "/conversations/{$id}/messages", ['text' => 'Can I stop taking my tablets?'], "{$one}/messages")->assertCreated()->assertJsonPath('data.is_danger', false);
    api21('POST', "/conversations/{$id}/messages", ['client_key' => 'x', 'text' => HelperScene::DANGER], "{$one}/messages")->assertCreated()->assertJsonPath('data.is_danger', true);
    $talk = api21('GET', "/conversations/{$id}", shape: $one)->assertOk()->json('data');
    expect($talk['level'])->toBe('danger')->and($talk['help']['number'])->toBe('999');
    $line = collect($talk['lines'])->firstWhere('is_me', true)['id'];
    expect(api21('POST', "/conversations/{$id}/send-to-doctor", ['lines' => [$line]], "{$one}/send-to-doctor")->assertCreated()->json('data.id'))->toBeString();
    api21('POST', "/conversations/{$id}/end", shape: "{$one}/end")->assertNoContent();

    api21('POST', "/conversations/{$id}/messages", [], "{$one}/messages")->assertStatus(422)->assertJsonPath('code', 'helper_empty');
});

it('is nowhere for another login of the app', function (): void {
    $id = $this->scene->open();
    [$stranger] = PeopleFixtures::patient('Karim Uddin', '1985-01-01');
    $this->token = FlowsFixtures::bareToken($stranger, ['app:patient']);

    api21('GET', "/conversations/{$id}", shape: '/conversations/{talk}')->assertNotFound();
    api21('POST', "/conversations/{$id}/messages", ['text' => 'Hello'], '/conversations/{talk}/messages')->assertNotFound();
    api21('POST', '/conversations', ['person_id' => $this->scene->person->id])->assertNotFound();
});
