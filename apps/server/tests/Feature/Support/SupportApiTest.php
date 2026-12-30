<?php

declare(strict_types=1);

use App\Modules\Support\Actions\Complaints\ReplyToComplaint;
use App\Modules\Support\Models\Complaint;
use App\Modules\Support\Models\SupportThread;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\ComplaintFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\OpenApiAnswer;
use Tests\Support\PeopleFixtures;
use Tests\Support\SupportFixtures;

/* Support and the own complaints for the apps (spec/05 M09, plan-WP-15): the same Actions, the shapes of openapi.yaml, and never another login's. */

beforeEach(function (): void {
    $this->clock = SupportFixtures::boot();
    $this->patient = SupportFixtures::patient();
    $this->token = FlowsFixtures::bareToken($this->patient, ['app:patient']);
});

/** @param  array<string, mixed>  $data */
function wp15bApi(string $method, string $path, array $data = [], ?string $token = null, ?string $shape = null): TestResponse
{
    $headers = ['Authorization' => 'Bearer '.($token ?? test()->token), ...($method === 'POST' ? ['Idempotency-Key' => (string) Str::uuid7()] : [])];
    $answer = PeopleFixtures::api($method, '/api/v1'.$path, $data, $headers);
    OpenApiAnswer::assertMatches($shape ?? $path, strtolower($method), $answer);

    return $answer;
}

it('opens a conversation, goes on in it, and says when a danger word was in it', function (): void {
    wp15bApi('GET', '/support/threads')->assertOk()->assertJsonPath('data.chat', null);
    wp15bApi('POST', '/support/threads', ['body' => 'Where is my receipt?'])->assertCreated()->assertExactJson(['data' => ['is_danger' => false]]);
    $chat = SupportThread::query()->sole();
    $path = "/support/threads/{$chat->id}/messages";
    wp15bApi('POST', $path, ['body' => 'And I have chest pain'], shape: '/support/threads/{thread}/messages')->assertCreated()->assertJsonPath('data.is_danger', true);
    expect(wp15bApi('GET', '/support/threads')->json('data'))->toMatchArray(['is_danger' => true])
        ->and($chat->messages()->count())->toBe(2);

    $other = FlowsFixtures::bareToken(SupportFixtures::patient('Karim Uddin'), ['app:patient']);
    wp15bApi('POST', $path, ['body' => 'Hello'], $other, '/support/threads/{thread}/messages')->assertNotFound();
    wp15bApi('POST', '/support/threads', ['body' => ' '])->assertStatus(422);
});

it('takes the wish for a call once', function (): void {
    wp15bApi('POST', '/support/callback-requests', ['at' => '2027-01-15T09:00:00Z', 'note' => null])->assertCreated();
    wp15bApi('POST', '/support/callback-requests', ['at' => '2027-01-15T10:00:00Z'])->assertConflict()->assertJsonPath('code', 'call_waits');
});

it('files a complaint, shows it, and lets the person say whether the answer is enough', function (): void {
    $id = wp15bApi('POST', '/complaints', ['topic' => 'technical', 'body' => 'The picture froze.', 'clinical' => false])->assertCreated()->json('data.id');
    ComplaintFixtures::settle();
    $one = '/complaints/{complaint}';
    expect(wp15bApi('GET', '/complaints')->assertOk()->json('data.*.id'))->toBe([$id])
        ->and(wp15bApi('GET', "/complaints/{$id}", shape: $one)->assertOk()->json('data'))->toMatchArray(['words' => 'The picture froze.', 'state' => 'received', 'can_write' => true]);
    wp15bApi('POST', "/complaints/{$id}/messages", ['body' => 'Twice.'], shape: "{$one}/messages")->assertCreated();
    wp15bApi('POST', "/complaints/{$id}/accept", shape: "{$one}/accept")->assertConflict();
    $office = SupportFixtures::staff();
    ComplaintFixtures::answered($office, Complaint::query()->findOrFail($id));
    wp15bApi('POST', "/complaints/{$id}/reopen", ['body' => 'It froze again.'], shape: "{$one}/reopen")->assertCreated();
    ComplaintFixtures::settle();
    $this->clock->advance('1 minute');
    app()->forgetScopedInstances();
    app(ReplyToComplaint::class)->resolve($office, $id, 'Now it is repaired.', null, true);
    ComplaintFixtures::settle();
    wp15bApi('POST', "/complaints/{$id}/accept", shape: "{$one}/accept")->assertNoContent();

    $other = FlowsFixtures::bareToken(SupportFixtures::patient('Karim Uddin'), ['app:patient']);
    wp15bApi('GET', "/complaints/{$id}", token: $other, shape: $one)->assertNotFound();
    wp15bApi('POST', "/complaints/{$id}/messages", ['body' => 'Mine?'], $other, "{$one}/messages")->assertNotFound();
});

it('gives the numbers for an emergency to anybody, as the file says', function (): void {
    $answer = $this->getJson('/api/v1/emergency-info')->assertOk();
    OpenApiAnswer::assertMatches('/emergency-info', 'get', $answer);
});
