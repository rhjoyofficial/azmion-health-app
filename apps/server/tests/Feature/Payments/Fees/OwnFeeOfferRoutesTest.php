<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Doctors\Models\Speciality;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Payments\Models\DoctorFeeOffer;
use App\Modules\Payments\Support\FeeOfferThreads;
use Database\Seeders\Accounts\ConsentDocumentSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Support\AccessFixtures;
use Tests\Support\DoctorsPagesContract;
use Tests\Support\FactorsFixtures;
use Tests\Support\FeeFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\OfferTemplates;
use Tests\Support\SettingsFixtures;

/*
 * The page about the own fee and its three writes (plan-WP-11 decision 30): an applicant without a role and a doctor, each
 * on the own row and on no other one.
 */

beforeEach(function (): void {
    $this->clock = SettingsFixtures::bootRoutes();
    OfferTemplates::add();
    Queue::fake();
    $this->speciality = Speciality::factory()->create(['name_en' => 'Heart', 'name_bn' => 'হৃদরোগ']);
    $this->admin = AccessFixtures::staff(['ADM'], 'Marker Staffname');
    $this->own = function (string $status = 'approved', bool $hasSpeciality = true): User {
        $login = FactorsFixtures::user($status === 'approved' ? ['DOC'] : [], kind: 'doctor');
        $doctor = FeeFixtures::doctor($status, $this->speciality, $login);
        if (! $hasSpeciality) {
            DB::table('doctor_specialities')->where('doctor_id', $doctor->id)->delete();
        }
        $this->doctor = $doctor;
        $this->actingAs($login)->withSession(FlowsFixtures::webSession($login, Surface::Console));

        return $login;
    };
    $this->offer = fn (string $side, array $values = []): DoctorFeeOffer => DoctorFeeOffer::factory()->create([
        'doctor_id' => $this->doctor->id, 'speciality_id' => $this->speciality->id, 'made_by_side' => $side, 'mode' => 'video', 'fee_taka' => 800,
        'made_by' => $side === 'admin' ? $this->admin->id : $this->doctor->user_id, 'applies_from' => $side === 'admin' ? '2027-02-01' : null, ...$values,
    ]);
    $this->page = fn (): TestResponse => $this->withHeaders(SettingsFixtures::inertia())->get('/console/fee-offers');
});

it('shows an applicant and a doctor the page of the contract, never cached', function (string $status, bool $canAccept): void {
    ($this->own)($status);
    $offer = ($this->offer)('admin', ['note' => 'We hope you agree']);
    $answer = ($this->page)()->assertOk();
    $props = $answer->json('props');

    expect($answer->json('component'))->toBe('console/fee-offers/index')
        ->and($answer->headers->get('Cache-Control'))->toContain('no-store')
        ->and(DoctorsPagesContract::mismatches('console/fee-offers/index', array_filter($props, fn (string $key): bool => DoctorsPagesContract::declares('console/fee-offers/index', $key), ARRAY_FILTER_USE_KEY)))->toBe([])
        ->and($props['canAccept'])->toBe($canAccept)
        ->and($props['speciality'])->toBe(['bn' => 'হৃদরোগ', 'en' => 'Heart'])
        ->and($props['bounds'])->toBe(['minTaka' => 50, 'maxTaka' => 5000])
        ->and($props['threads'][0]['steps'][0])->toMatchArray(['madeBy' => 'admin', 'feeTaka' => 800, 'appliesFrom' => '2027-02-01', 'note' => 'We hope you agree'])
        ->and($props['actions'])->toBe(['propose' => null, 'answer' => url("/console/fee-offers/{$offer->id}/answer"), 'withdraw' => null])
        // Nobody of the office is named to a doctor.
        ->and($answer->getContent())->not->toContain('Marker Staffname')->not->toContain($this->admin->id);
})->with([['draft', false], ['applied', false], ['changes_requested', false], ['approved', true]]);

it('offers what can be done now', function (string $status, ?string $offerOf, bool $hasSpeciality, array $possible, array $modes): void {
    ($this->own)($status, $hasSpeciality);
    if ($offerOf !== null) {
        ($this->offer)($offerOf);
    }
    $props = ($this->page)()->assertOk()->json('props');

    expect(array_keys(array_filter($props['actions'])))->toBe($possible)
        ->and($props['modes'])->toBe($modes)
        ->and($props['speciality'] !== null)->toBe($hasSpeciality);
})->with([
    'nothing yet' => ['draft', null, true, ['propose'], ['video', 'audio']],
    'no speciality yet' => ['draft', null, false, ['propose'], ['video', 'audio']],
    'own offer waits' => ['approved', 'doctor', true, ['withdraw'], ['video', 'audio']],
    'suspended, the offer of the office can be declined' => ['suspended', 'admin', true, ['answer'], []],
    'rejected' => ['rejected', null, true, [], []],
]);

it('lets the doctor offer, answer and take back, and tells it in one line', function (): void {
    ($this->own)();
    $this->postJson('/console/fee-offers', ['mode' => 'audio', 'fee_taka' => 700, 'note' => ' Evenings '])->assertStatus(303);
    $mine = DoctorFeeOffer::query()->sole();
    expect($mine->only(['doctor_id', 'mode', 'fee_taka', 'note', 'made_by_side', 'booking_kind']))
        ->toBe(['doctor_id' => $this->doctor->id, 'mode' => 'audio', 'fee_taka' => 700, 'note' => 'Evenings', 'made_by_side' => 'doctor', 'booking_kind' => 'scheduled']);
    $this->postJson('/console/fee-offers', ['mode' => 'audio', 'fee_taka' => 700])->assertStatus(409)->assertJsonPath('code', 'offer_open');
    $this->clock->advance('1 minute');
    $this->deleteJson("/console/fee-offers/{$mine->id}")->assertStatus(303);

    $theirs = ($this->offer)('admin');
    $this->postJson("/console/fee-offers/{$theirs->id}/answer", ['answer' => 'counter', 'fee_taka' => 900, 'reason' => 'More work'])->assertStatus(303);
    $next = DoctorFeeOffer::query()->where('status', 'open')->sole();
    expect([$mine->fresh()->status, $theirs->fresh()->status, $next->fee_taka, $next->note, $next->thread_id])->toBe(['withdrawn', 'countered', 900, 'More work', $theirs->thread_id]);
});

it('is a 404 for the offer of somebody else, for the wrong side and for staff', function (): void {
    ($this->own)();
    $foreign = ($this->offer)('admin');
    ($this->own)();
    $own = ($this->offer)('doctor');

    foreach ([$foreign->id, $own->id, fake()->uuid(), 'x'] as $id) {
        $this->postJson("/console/fee-offers/{$id}/answer", ['answer' => 'decline'])->assertNotFound();
    }
    $this->deleteJson("/console/fee-offers/{$foreign->id}")->assertNotFound();
    expect(($this->page)()->json('props.threads.*.id'))->toBe([$own->thread_id]);

    // A login without a doctor row, and staff, find nothing here.
    foreach ([FactorsFixtures::user([], kind: 'doctor'), $this->admin] as $user) {
        $this->actingAs($user)->withSession(FlowsFixtures::webSession($user, Surface::Console));
        expect($this->getJson('/console/fee-offers')->status())->toBeIn([401, 403, 404]);
    }
});

it('names the field of each mistake', function (array $body, array $fields): void {
    ($this->own)();
    expect(array_keys($this->postJson('/console/fee-offers', $body)->assertStatus(422)->json('errors')))->toBe($fields);
})->with([
    [['mode' => 'chat', 'fee_taka' => 700], ['mode']],
    [['mode' => 'video', 'fee_taka' => 700.5], ['fee_taka']],
    [['mode' => 'video', 'fee_taka' => 6000], ['fee_taka']],
    [['mode' => 'video', 'fee_taka' => 700, 'note' => str_repeat('a', 501)], ['note']],
]);

it('sends back to the form without the typed words in the session', function (): void {
    ($this->own)();
    $this->withHeaders(SettingsFixtures::inertia('/console/fee-offers'))->post('/console/fee-offers', ['mode' => 'video', 'fee_taka' => 6000, 'note' => 'Private words'])
        ->assertRedirect('/console/fee-offers')->assertSessionHasErrors('fee_taka');
    expect(json_encode(session()->all()))->not->toContain('Private words');
});

it('lists the exchanges newest first with their steps oldest first, in a fixed number of queries', function (): void {
    ($this->own)();
    foreach (range(1, 3) as $round) {
        $this->clock->advance('1 minute');
        $first = ($this->offer)('admin', ['status' => 'countered', 'answered_by' => $this->doctor->user_id, 'answered_at' => $this->clock->now()]);
        $this->clock->advance('1 minute');
        $last = ($this->offer)('doctor', ['thread_id' => $first->thread_id, 'status' => 'declined', 'answered_by' => $this->admin->id, 'answered_at' => $this->clock->now(), 'answer_reason' => "No {$round}"]);
        $order[] = [$first->thread_id, [$first->id, $last->id]];
    }
    DB::enableQueryLog();
    $threads = app(FeeOfferThreads::class)->of($this->doctor->id);

    expect(count(DB::getQueryLog()))->toBe(3)
        ->and(array_map(fn (array $thread): array => [$thread['id'], array_column($thread['steps'], 'id')], $threads))->toBe(array_reverse($order))
        ->and($threads[0]['steps'][1]['answerReason'])->toBe('No 3');
});

it('shows the banner of a new text to a doctor who works here and to nobody else', function (string $status, bool $isShown): void {
    ($this->own)($status);
    $this->seed(ConsentDocumentSeeder::class);

    expect(($this->page)()->json('props.consentDueUrl'))->toBe($isShown ? url('/console/consent/doctor') : null);
})->with([['approved', true], ['suspended', true], ['applied', false]]);
