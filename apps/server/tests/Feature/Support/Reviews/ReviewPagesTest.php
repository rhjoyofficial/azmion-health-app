<?php

declare(strict_types=1);

use App\Modules\Support\Models\Review;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\FlowsFixtures;
use Tests\Support\OpenApiAnswer;
use Tests\Support\PeopleFixtures;
use Tests\Support\RatingFixtures;
use Tests\Support\SupportFixtures;
use Tests\Support\SupportPagesContract;

/* Each page of reviews gets exactly what its type says (resources/js/types/review-pages.d.ts), and an app what openapi.yaml says. */

beforeEach(function (): void {
    $this->clock = SupportFixtures::boot();
    $this->patient = SupportFixtures::patient();
    [$this->consult, $this->doctor] = RatingFixtures::consult($this->patient);
});

it('gives each page what its type says', function (): void {
    $admin = SupportFixtures::staff(['ADM'], 'Ada Admin');
    Review::factory()->create(['consult_id' => $this->consult->id, 'author_user_id' => $this->patient->id]);
    Review::factory()->byDoctor()->approvedBy($admin)->create(['consult_id' => $this->consult->id]);
    Review::factory()->rejectedBy($admin)->create();

    $pages = [
        'patient/reviews/one' => [$this->patient, "/app/consults/{$this->consult->id}/review"],
        'admin/reviews/list' => [$admin, '/admin/reviews'],
        'admin/reviews/notes' => [$admin, '/admin/consult-notes'],
    ];
    $shared = ['errors', 'auth', 'prefs', 'brand', 'sidebar', 'sampleMode', 'notices', 'sessionTimeout', 'stepUp', 'unreadNotices', 'problem', 'pickedPerson', 'flash'];
    foreach ($pages as $component => [$user, $url]) {
        expect(SupportPagesContract::mismatches($component, array_diff_key(SupportFixtures::page($user, $url), array_flip($shared))))->toBe([], $component);
    }
});

it('answers an app as the file says, and never about the consult of somebody else', function (): void {
    $token = FlowsFixtures::bareToken($this->patient, ['app:patient']);
    $call = function (string $method, array $data = [], ?string $as = null) use ($token): TestResponse {
        $answer = PeopleFixtures::api($method, "/api/v1/consults/{$this->consult->id}/reviews", $data, ['Authorization' => 'Bearer '.($as ?? $token), ...($method === 'POST' ? ['Idempotency-Key' => (string) Str::uuid7()] : [])]);
        OpenApiAnswer::assertMatches('/consults/{consult}/reviews', strtolower($method), $answer);

        return $answer;
    };
    $call('GET')->assertOk()->assertJsonPath('data.can_give', true);
    $call('POST', ['stars' => 9])->assertStatus(422);
    $call('POST', ['stars' => 5, 'words' => 'Clear advice.'])->assertCreated()->assertJsonPath('data.state', 'waiting');
    $call('POST', ['stars' => 5])->assertConflict()->assertJsonPath('code', 'review_there');
    $call('GET')->assertOk()->assertJsonPath('data.review.words', 'Clear advice.');

    $other = FlowsFixtures::bareToken(SupportFixtures::patient('Karim Uddin'), ['app:patient']);
    foreach (['GET', 'DELETE'] as $method) {
        $call($method, as: $other)->assertNotFound();
    }
    $call('POST', ['stars' => 1], $other)->assertNotFound();
    $call('DELETE')->assertNoContent();
    expect(Review::query()->sole()->status)->toBe('withdrawn');

    $answer = $this->getJson("/api/v1/doctors/{$this->consult->doctor_id}/reviews");
    OpenApiAnswer::assertMatches('/doctors/{id}/reviews', 'get', $answer);
});
