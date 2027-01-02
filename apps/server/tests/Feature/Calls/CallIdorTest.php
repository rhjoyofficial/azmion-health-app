<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Calls\Broadcasting\ConsultChannel;
use App\Modules\Calls\Models\CallInvite;
use App\Modules\Foundation\SignIn\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\BookingFixtures;
use Tests\Support\CallScene;
use Tests\Support\MyBookingFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PeopleFixtures;

uses(RefreshDatabase::class);

/*
 * plan-WP-16: nobody opens, hears of or changes a call that is not theirs, on any address of the call. A new address with a consult in it
 * turns the first test red until it stands in the table.
 */

/** Method, address, body. The address is the end behind ".../call". */
const CALL16_ROOM = [
    ['get', '', []], ['get', '/state', []], ['post', '/token', []], ['post', '/tried', ['reason' => 'no_camera']], ['post', '/published', []], ['post', '/leave', []],
    ['get', '/messages', []], ['post', '/messages', ['body' => 'Hello']], ['get', '/papers', []], ['post', '/papers', []], ['post', '/numbers', []],
];
/** A health worker beside the patient (WP-24): what the call itself needs, and no lines, papers, guests or bell. */
const CALL16_HELPER = [
    ['get', '', []], ['get', '/state', []], ['post', '/token', []], ['post', '/tried', []], ['post', '/published', []], ['post', '/leave', []], ['post', '/numbers', []],
];
const CALL16_SIDE = [
    ['post', '/ring/answer', []], ['post', '/ring/decline', []], ['post', '/consent/take-back', []],
    ['get', '/invitations', []], ['post', '/invitations', ['phone' => '01712345678']], ['delete', '/invitations/{invitation}', []],
];
const CALL16_DOCTOR = [
    ['post', '/start', []], ['post', '/without-recording', []], ['post', '/spoken-consent', ['step' => 'agreed']], ['post', '/consent/take-back', []], ['post', '/ring', []], ['post', '/end', []], ['post', '/call-again', []],
    ['put', '/checklist', ['key' => 'said_name_degree', 'state' => 'done']], ['post', '/enough', ['is_enough' => true]],
];

/** @param  array<string, mixed>  $body */
function call16_try(User $user, Surface $surface, string $method, string $url, array $body = []): TestResponse
{
    app()->forgetScopedInstances();
    OfficeFixtures::signIn($user, $surface);
    $url = str_replace('{invitation}', (string) (CallInvite::query()->value('id') ?? Str::uuid7()), $url);

    return test()->flushHeaders()->json(strtoupper($method), $url, $body, ['Idempotency-Key' => (string) Str::uuid7()]);
}

function call16_side_url(CallScene $scene, ?string $person = null): string
{
    return '/app/people/'.($person ?? $scene->person->id)."/consults/{$scene->consultId}/call";
}

/** @return list<mixed> what a write could have changed, as text: a column of bytes is a new stream at every reading */
function call16_picture(): array
{
    return array_map(fn (string $table): array => DB::table($table)->orderBy('id')->selectRaw("row_to_json({$table})::text AS line")->pluck('line')->all(), ['consults', 'call_sessions', 'call_participants', 'call_rings', 'consult_checklist_items', 'call_messages', 'call_invites', 'call_quality_stats', 'vault_items', 'bookings']);
}

it('has every address of a call in its tables', function (): void {
    $known = [];
    foreach ([['app/people/{person}/consults/{consult}/call', [...CALL16_ROOM, ...CALL16_SIDE]], ['app/calls/{consult}/call', CALL16_ROOM], ['console/consults/{consult}/call', [...CALL16_ROOM, ...CALL16_DOCTOR]],
        ['hw/sessions/{session}/consults/{consult}/call', CALL16_HELPER]] as [$base, $doors]) {
        foreach ($doors as [$method, $end]) {
            $known[] = strtoupper($method)." {$base}{$end}";
        }
    }
    $real = collect(Route::getRoutes()->getRoutes())->filter(fn ($route): bool => str_contains($route->uri(), '{consult}/call') && ! str_starts_with($route->uri(), 'admin/'))
        ->map(fn ($route): string => $route->methods()[0].' '.$route->uri())->values()->all();

    expect($real)->toEqualCanonicalizing($known);
});

it('answers strangers of the patient\'s side with the 404 of a consult that does not exist, and writes nothing', function (): void {
    $scene = CallScene::booked()->talking(15);
    $stranger = PeopleFixtures::patient('Kamal Hossain');
    $reader = BookingFixtures::caregiver($scene->person, ['bookings']);
    $hidden = BookingFixtures::caregiver($scene->person, ['consults', 'consult_on_behalf']);
    MyBookingFixtures::hide($scene->bookingRow(), $hidden);
    CallInvite::factory()->create(['consult_id' => $scene->consultId, 'invited_by' => $scene->patient->id]);
    $before = call16_picture();
    foreach ([...CALL16_ROOM, ...CALL16_SIDE] as [$method, $end, $body]) {
        foreach ([[$stranger[0], $scene->person->id], [$stranger[0], $stranger[1]->id], [$reader, $scene->person->id], [$hidden, $scene->person->id]] as [$user, $person]) {
            expect([$end, call16_try($user, Surface::PatientWeb, $method, call16_side_url($scene, $person).$end, $body)->getStatusCode()])->toBe([$end, 404]);
        }
    }
    foreach (CALL16_ROOM as [$method, $end, $body]) {
        // The guest's address opens for a guest only: not for a stranger, and not for the patient, whose own address has a person in it.
        foreach ([$stranger[0], $scene->patient] as $user) {
            expect(call16_try($user, Surface::PatientWeb, $method, "/app/calls/{$scene->consultId}/call{$end}", $body)->getStatusCode())->toBe(404);
        }
    }

    expect(call16_picture())->toEqual($before);
});

it('answers every other doctor with the same 404, and the patient\'s login has no door in the console', function (): void {
    $scene = CallScene::booked();
    $other = $scene->another();
    $scene->talking(15);
    $before = call16_picture();
    foreach ([...CALL16_ROOM, ...CALL16_DOCTOR] as [$method, $end, $body]) {
        $url = "/console/consults/{$scene->consultId}/call{$end}";
        expect([$end, call16_try($other->doctorLogin, Surface::Console, $method, $url, $body)->getStatusCode()])->toBe([$end, 404]);
        expect(call16_try($scene->patient, Surface::PatientWeb, $method, $url, $body)->getStatusCode())->not->toBeIn([200, 204]);
    }

    expect(call16_picture())->toEqual($before);
});

it('opens for whoever belongs there, and tells a guest no more than the call', function (): void {
    $scene = CallScene::booked();
    $guest = PeopleFixtures::patient('Uncle Kamal')[0];
    CallInvite::factory()->create(['consult_id' => $scene->consultId, 'invited_user_id' => $guest->id, 'accepted_at' => now(), 'terms_version' => 1, 'invited_by' => $scene->patient->id]);

    call16_try($scene->patient, Surface::PatientWeb, 'get', call16_side_url($scene).'/state')->assertOk()->assertJson(['status' => 'waiting', 'waitsFor' => 'doctor', 'doctor' => null])
        ->assertHeader('Cache-Control', 'no-store, private');
    call16_try($scene->doctorLogin, Surface::Console, 'get', "/console/consults/{$scene->consultId}/call/state")->assertOk()->assertJsonPath('doctor.consentDue', false);
    $state = call16_try($guest, Surface::PatientWeb, 'get', "/app/calls/{$scene->consultId}/call/state")->assertOk();
    expect($state->json('doctor'))->toBeNull()->and((string) $state->getContent())->not->toContain($scene->person->id)->not->toContain($scene->bookingId);
    call16_try($guest, Surface::PatientWeb, 'post', "/app/calls/{$scene->consultId}/call/token")->assertOk();
});

it('writes down that the doctor opened the page of the call', function (): void {
    $scene = CallScene::booked();
    OfficeFixtures::signIn($scene->doctorLogin, Surface::Console);
    $this->get("/console/consults/{$scene->consultId}/call")->assertOk();

    expect(OfficeFixtures::reads($scene->doctorLogin))->toBe([[$scene->person->id, 'consult', 'DOC', $scene->consultId]]);
});

it('lets on the live line whoever may come in, and nobody else', function (): void {
    $scene = CallScene::booked();
    $other = $scene->another();
    $line = app(ConsultChannel::class);

    expect($line->join($scene->patient, $scene->consultId))->toBeTrue()->and($line->join($scene->doctorLogin, $scene->consultId))->toBeTrue()
        ->and($line->join($other->patient, $scene->consultId))->toBeFalse()->and($line->join($other->doctorLogin, $scene->consultId))->toBeFalse()
        ->and($line->join($scene->patient, 'no-id'))->toBeFalse()->and($line->join(OfficeFixtures::office(), $scene->consultId))->toBeFalse();
});
