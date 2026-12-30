<?php

declare(strict_types=1);

use App\Core\DataRights\PersonDataRegistry;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\Export\FhirShape;
use App\Modules\Calls\Models\CallInvite;
use App\Modules\Calls\Models\CallMessage;
use App\Modules\Calls\Models\CallParticipant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\CallScene;
use Tests\Support\DeletionFixtures;
use Tests\Support\ErasureFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RightsFixtures;

uses(RefreshDatabase::class);

/*
 * plan-WP-16, data rights: the consults of a person with what was written beside them stand in the copy of their data, a deletion keeps
 * them as a part of the health record and takes the numbers of those who were invited, and nobody is deleted out of a call that runs or
 * waits for the word of the office.
 */

beforeEach(function (): void {
    $this->scene = CallScene::booked();
    DB::table('persons')->where('id', $this->scene->person->id)->update(['preferred_language' => 'en']);
});

afterEach(fn () => RightsFixtures::cleanFiles());

/** @return array{0: list<string>, 1: list<array<string, mixed>>, 2: string} the lines of the page, the resources, all as one text */
function rights16_copy(User $user, Person $person): array
{
    app()->forgetScopedInstances();
    [, $job] = RightsFixtures::export($user, $person);
    expect($job->status)->toBe('ready');
    $zip = RightsFixtures::zip((string) $job->file_id);
    preg_match_all('/<dt>(.*?)<\/dt><dd>(.*?)<\/dd>/', $zip['summary.html'], $lines, PREG_SET_ORDER);

    return [
        array_map(fn (array $line): string => html_entity_decode($line[1].': '.$line[2], ENT_QUOTES | ENT_HTML5), $lines),
        array_column(json_decode($zip['data.json'], true, flags: JSON_THROW_ON_ERROR)['entry'], 'resource'),
        implode("\n", $zip),
    ];
}

/** Over, and answered: nothing of it waits for anybody. */
function rights16_over(CallScene $scene): void
{
    $scene->talking(15);
    $now = $scene->clock->now();
    DB::table('call_sessions')->where('consult_id', $scene->consultId)->update(['ended_at' => $now, 'closed_at' => $now, 'end_reason' => 'normal']);
    DB::table('consults')->where('id', $scene->consultId)->update(['status' => 'ended', 'ended_at' => $now, 'service_outcome' => 'enough']);
    DB::table('bookings')->where('id', $scene->bookingId)->update(['status' => 'in_call']);
    DB::table('bookings')->where('id', $scene->bookingId)->update(['status' => 'completed']);
}

it('holds the consult, who was in it and every line beside it', function (): void {
    rights16_over($this->scene);
    foreach ([[$this->scene->patient, 'The tablet is called Metformin'], [$this->scene->doctorLogin, 'Take it after dinner']] as [$sender, $line]) {
        $this->scene->clock->advance('1 second');
        CallMessage::factory()->create(['consult_id' => $this->scene->consultId, 'sender_user_id' => $sender->id, 'body_enc' => $line, 'sent_at' => $this->scene->clock->now()]);
    }
    [$lines, $resources] = rights16_copy($this->scene->patient, $this->scene->person);
    $has = fn (string ...$parts): bool => array_any($lines, fn (string $line): bool => array_all($parts, fn (string $part): bool => str_contains($line, $part)));

    expect($has('Video consult', 'Dr. Farhana Haque', $this->scene->bookingRow()->number))->toBeTrue()
        ->and($has('In the call', 'me'))->toBeTrue()->and($has('In the call', 'Dr. Farhana Haque', 'the doctor'))->toBeTrue()
        ->and($has('Message in the consult', 'me', 'The tablet is called Metformin'))->toBeTrue()
        ->and($has('Message in the consult', 'Dr. Farhana Haque', 'Take it after dinner'))->toBeTrue()
        ->and(array_column(array_filter($resources, fn (array $one): bool => $one['resourceType'] === 'Encounter'), 'id'))->toBe([$this->scene->consultId])
        ->and(count(array_filter($resources, fn (array $one): bool => $one['resourceType'] === 'Communication')))->toBe(2);
});

it('takes a consult and a line only of the one person of the file, with what each of them must say', function (): void {
    $check = fn (array ...$resources): array => FhirShape::check(['resourceType' => 'Bundle', 'type' => 'collection', 'entry' => array_map(fn (array $one): array => ['resource' => $one],
        [['resourceType' => 'Patient', 'id' => 'p1', 'name' => [['text' => 'Rahima']]], ...$resources])])['errors'];
    $consult = ['resourceType' => 'Encounter', 'id' => 'e1', 'status' => 'finished', 'class' => ['code' => 'VR'], 'subject' => ['reference' => 'Patient/p1'], 'period' => ['start' => '2027-01-15T06:00:00Z']];
    $line = ['resourceType' => 'Communication', 'id' => 'm1', 'status' => 'completed', 'subject' => ['reference' => 'Patient/p1'], 'sent' => '2027-01-15T06:01:00Z', 'payload' => [['contentString' => 'Hello']]];
    $paper = array_diff_key($line, ['payload' => true]);

    expect($check($consult, $line, $paper))->toBe([])
        ->and($check([...$consult, 'status' => 'over', 'class' => [], 'subject' => ['reference' => 'Patient/p2'], 'period' => ['start' => 'today']]))
        ->toEqualCanonicalizing(['Encounter/e1: subject.reference', 'Encounter/e1: status', 'Encounter/e1: class', 'Encounter/e1: period'])
        ->and($check([...$line, 'status' => 'sent', 'subject' => ['reference' => 'Patient/p2'], 'sent' => 'today', 'payload' => [[]]]))
        ->toEqualCanonicalizing(['Communication/m1: subject.reference', 'Communication/m1: status', 'Communication/m1: sent', 'Communication/m1: payload']);
});

it('tells a guest only when they were in a call, and nothing of it', function (): void {
    [$guest, $own] = PeopleFixtures::patient('Uncle Kamal');
    DB::table('persons')->where('id', $own->id)->update(['preferred_language' => 'en']);
    $this->scene->talking(15);
    CallInvite::factory()->create(['consult_id' => $this->scene->consultId, 'invited_user_id' => $guest->id, 'accepted_at' => $this->scene->clock->now(), 'terms_version' => 1, 'invited_by' => $this->scene->patient->id]);
    CallParticipant::factory()->create(['call_session_id' => $this->scene->session()->id, 'user_id' => $guest->id, 'role' => 'invitee', 'joined_at' => $this->scene->clock->now()]);
    CallMessage::factory()->create(['consult_id' => $this->scene->consultId, 'sender_user_id' => $guest->id, 'body_enc' => 'She has fever', 'sent_at' => $this->scene->clock->now()]);
    [$lines, , $all] = rights16_copy($guest, $own);

    expect(array_filter($lines, fn (string $line): bool => str_starts_with($line, 'Guest in a call of somebody else')))->toHaveCount(1)
        ->and($all)->not->toContain('fever')->not->toContain('Rahima')->not->toContain('Farhana')->not->toContain($this->scene->consultId);
});

it('stops a deletion while a call runs and while the office has not answered', function (): void {
    $words = fn (): array => array_values(array_intersect(app(PersonDataRegistry::class)->blockersFor($this->scene->person->id), ['open_call']));
    expect($words())->toBe([]);
    $this->scene->talking(15);
    expect($words())->toBe(['open_call']);
    $now = $this->scene->clock->now();
    DB::table('consults')->where('id', $this->scene->consultId)->update(['status' => 'ended', 'ended_at' => $now]);
    expect($words())->toBe(['open_call']);
    // Closing the consult answers nothing about the call.
    DB::table('consults')->where('id', $this->scene->consultId)->update(['status' => 'closed', 'closed_at' => $now, 'checklist_done_at' => $now, 'close_kind' => 'no_prescription']);
    expect($words())->toBe(['open_call']);
    DB::table('consults')->where('id', $this->scene->consultId)->update(['service_outcome' => 'enough']);

    expect($words())->toBe([]);
});

it('keeps the consult and its lines at a deletion, and takes the numbers of those who were invited', function (): void {
    DeletionFixtures::everythingIsBuilt();
    rights16_over($this->scene);
    CallMessage::factory()->create(['consult_id' => $this->scene->consultId, 'sender_user_id' => $this->scene->patient->id, 'body_enc' => 'Hello', 'sent_at' => $this->scene->clock->now()]);
    $guest = PeopleFixtures::patient('Uncle Kamal')[0];
    $number = ['phone_hash' => random_bytes(32), 'phone_last3' => '123', 'consult_id' => $this->scene->consultId, 'invited_by' => $this->scene->patient->id];
    $came = CallInvite::factory()->create([...$number, 'invited_user_id' => $guest->id, 'accepted_at' => $this->scene->clock->now(), 'terms_version' => 1]);
    CallInvite::factory()->create([...$number, 'phone_hash' => random_bytes(32), 'invited_user_id' => null]);

    $outcome = ErasureFixtures::outcome(ErasureFixtures::run(ErasureFixtures::due($this->scene->clock, $this->scene->person)));
    $kept = '1 kept (part of the health record, retention.health_records.years_after_last_activity, plan-WP-16)';

    expect($outcome['consults'])->toBe([$kept])->and($outcome['call_messages'])->toBe([$kept])
        ->and($outcome['call_invites'])->toBe(['1 deleted', '1 anonymised (phone_hash,phone_last3)'])
        ->and(DB::table('call_invites')->pluck('id')->all())->toBe([$came->id])
        ->and((array) DB::table('call_invites')->first(['phone_hash', 'phone_last3']))->toBe(['phone_hash' => null, 'phone_last3' => null])
        ->and(DB::table('call_messages')->count())->toBe(1);
});
