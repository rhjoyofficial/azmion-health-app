<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Vault\Models\UploadSession;
use App\Modules\Vault\Models\VaultItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\ActingFor;
use Tests\Support\PeopleFixtures;
use Tests\Support\VaultFixtures;
use Tests\Support\VaultPapers;

/*
 * Review of the uploads, findings 3 and 4: the app gets the whole paper as the answer to a save and to an edit. For anybody but
 * the person that is a read, and the answer may be kept nowhere, the repeated one included.
 */

beforeEach(function (): void {
    $this->clock = VaultFixtures::boot();
    [$this->user, $this->person] = PeopleFixtures::patient();
});

function asrSave(User $user, Person $person, UploadSession $upload, ?string $key = null): TestResponse
{
    return PeopleFixtures::api('POST', "/api/v1/profiles/{$person->id}/vault-items", ['upload_id' => $upload->id, 'kind' => 'report', 'title' => 'Blood test', 'occurred_on' => '2027-01-10'],
        PeopleFixtures::app($user) + ['Idempotency-Key' => $key ?? (string) Str::uuid()]);
}

/** @return list<array<string, mixed>> */
function asrReads(): array
{
    return DB::table('access_logs')->orderBy('occurred_at')->orderBy('id')->get(['user_id', 'role', 'person_id', 'subject_type', 'subject_id', 'basis'])
        ->map(fn (object $row): array => (array) $row)->all();
}

it('writes one row when a caregiver saves the same upload again and is shown the paper as it is now', function (): void {
    $caregiver = ActingFor::asCaregiver($this->person, ['vault_all']);
    $upload = VaultPapers::upload($caregiver, $this->person);
    asrSave($caregiver, $this->person, $upload)->assertCreated();
    $item = VaultItem::query()->sole();
    $item->update(['title' => 'New words of the owner']);
    $first = asrReads();
    $this->clock->advance('20 days');

    asrSave($caregiver, $this->person, $upload)->assertCreated()->assertJsonPath('title', 'New words of the owner');

    $row = ['user_id' => $caregiver->id, 'role' => 'CG', 'person_id' => $this->person->id, 'subject_type' => 'vault_items', 'subject_id' => $item->id, 'basis' => 'acting_for'];
    expect($first)->toBe([$row])
        ->and(asrReads())->toBe([$row, $row]);
});

it('writes one row when a parent edits a paper of the child', function (): void {
    [$parent, $child] = VaultFixtures::visitor('family manager');
    $item = VaultPapers::paper($child);
    $url = "/api/v1/profiles/{$child->id}/vault-items/{$item->id}";
    $headers = PeopleFixtures::app($parent);
    $version = (string) PeopleFixtures::api('GET', $url, [], $headers)->assertOk()->headers->get('ETag');
    $before = count(asrReads());

    PeopleFixtures::api('PATCH', $url, ['title' => 'Sugar test'], $headers + ['If-Match' => $version])->assertOk();

    $reads = asrReads();
    expect($reads)->toHaveCount($before + 1)
        ->and($reads[$before]['subject_id'])->toBe($item->id)
        ->and($reads[$before]['basis'])->toBe('acting_for');
});

it('writes nothing when the person saves and edits an own paper', function (): void {
    $upload = VaultPapers::upload($this->user, $this->person);
    $saved = asrSave($this->user, $this->person, $upload)->assertCreated();
    asrSave($this->user, $this->person, $upload)->assertCreated();
    PeopleFixtures::api('PATCH', "/api/v1/profiles/{$this->person->id}/vault-items/{$saved->json('id')}", ['title' => 'Sugar test'],
        PeopleFixtures::app($this->user) + ['If-Match' => (string) $saved->headers->get('ETag')])->assertOk();

    expect(asrReads())->toBe([]);
});

it('writes nothing for a save that is refused', function (): void {
    $caregiver = ActingFor::asCaregiver($this->person, ['vault_all']);

    asrSave($caregiver, $this->person, VaultPapers::upload($caregiver, $this->person, [1], ['page_count' => 2]))->assertStatus(409);

    expect(asrReads())->toBe([]);
});

it('gives the repeated answer of a save with the same key as uncacheable as the first', function (): void {
    $upload = VaultPapers::upload($this->user, $this->person);
    $key = (string) Str::uuid();
    $first = asrSave($this->user, $this->person, $upload, $key)->assertCreated();

    $again = asrSave($this->user, $this->person, $upload, $key)->assertCreated()->assertHeader('Idempotent-Replayed', 'true');

    expect($again->getContent())->toBe($first->getContent())
        ->and((string) $first->headers->get('Cache-Control'))->toContain('no-store')
        ->and((string) $again->headers->get('Cache-Control'))->toContain('no-store');
});
