<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Support\DoctorShares;
use App\Modules\Vault\Models\TimelineEntry;
use App\Modules\Vault\Models\VaultItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\PeopleFixtures;
use Tests\Support\VaultFixtures;
use Tests\Support\VaultPapers;

/*
 * plan-WP-18 decision 19, first half: Delete takes an own upload out of every read at once. Its title and its files go later
 * (PurgeDeletedFilesTest), because a legal hold must keep them.
 */

beforeEach(function (): void {
    $this->withoutVite(); // the page files come with the page group: here the props are what counts
    $this->clock = VaultFixtures::boot();
    [$this->user, $this->person] = PeopleFixtures::patient();
    $this->item = VaultPapers::paper($this->person, 2, ['title' => 'HIV test']);
});

/** Delete as the item page sends it, after the PIN. */
function dliDelete(User $user, VaultItem $item, ?string $version = null, bool $stepUp = true): TestResponse
{
    $page = "/app/people/{$item->person_id}/vault/items/{$item->id}";
    PeopleFixtures::web($user, $stepUp);
    if ($version === null) {
        $version = (string) (PeopleFixtures::visit($page)->viewData('page')['props']['own']['change']['version'] ?? '');
    }

    return PeopleFixtures::form('delete', $page, ['version' => $version], $page);
}

it('takes the paper out of every read and ends its shares, and keeps the title and the files for now', function (): void {
    [, $doctorId] = VaultFixtures::doctor();
    VaultFixtures::shareWithDoctor($this->item, $doctorId);
    $kept = VaultPapers::paper($this->person);
    VaultFixtures::shareWithDoctor($kept, $doctorId);

    dliDelete($this->user, $this->item)->assertStatus(303)->assertRedirect("/app/people/{$this->person->id}/vault")->assertSessionHasNoErrors();

    $item = $this->item->refresh();
    $audit = DB::table('audit_logs')->where('action', 'vault.item.deleted')->sole();
    expect($item->only(['status', 'title', 'purged_at']))->toBe(['status' => 'deleted', 'title' => 'HIV test', 'purged_at' => null])
        ->and($item->deleted_at?->equalTo($this->clock->now()))->toBeTrue()
        ->and($item->pages()->count())->toBe(2)
        ->and(VaultPapers::live($item->pages()->pluck('file_id')->all()))->toHaveCount(2)
        ->and(TimelineEntry::query()->pluck('ref_id')->all())->toBe([$kept->id])
        ->and(array_map(fn ($share): ?string => $share->itemId, app(DoctorShares::class)->live($this->person->id)))->toBe([$kept->id])
        ->and($audit->subject_id)->toBe($item->id)
        // The hashes of the row are binary, the rest is text.
        ->and(json_encode(array_filter((array) $audit, is_string(...)), JSON_THROW_ON_ERROR))->not->toContain('HIV');
    PeopleFixtures::visit("/app/people/{$this->person->id}/vault/items/{$item->id}")->assertNotFound();
    expect((string) PeopleFixtures::visit("/app/people/{$this->person->id}/vault")->getContent())->not->toContain('HIV');
});

it('asks for the PIN first, and flashes nothing about the paper', function (): void {
    dliDelete($this->user, $this->item, 'x', stepUp: false)->assertStatus(303);

    expect($this->item->refresh()->status)->toBe('active')
        ->and(json_encode(session()->all()))->toContain('step_up_required')->not->toContain('HIV');
});

it('waits after a PIN reset, like Show again', function (): void {
    $this->user->forceFill(['pin_reset_at' => $this->clock->now()->subHours(23)])->save();

    dliDelete($this->user, $this->item)->assertStatus(303);

    expect($this->item->refresh()->status)->toBe('active')
        ->and(json_encode(session()->all()))->toContain('cooloff_active');
});

it('refuses an old page', function (): void {
    DB::table('vault_items')->where('id', $this->item->id)->update(['title' => 'Changed', 'updated_at' => '2027-01-15 05:00:00.5+00']);

    dliDelete($this->user, $this->item, '"00000000000000000000000000000000"')->assertStatus(409);

    expect($this->item->refresh()->status)->toBe('active');
});

it('is for the own side only', function (string $kind, bool $allowed): void {
    [$viewer, $person] = VaultFixtures::visitor($kind);
    $item = VaultPapers::paper($person);

    $answer = dliDelete($viewer, $item);

    expect($item->refresh()->status)->toBe($allowed ? 'deleted' : 'active')
        ->and($allowed || in_array($answer->status(), [403, 404], true))->toBeTrue();
})->with([
    ['own', true], ['family manager', true], ['caregiver with vault_all', false], ['adult with a family share', false], ['stranger', false],
]);

it('leaves what a doctor or the system made', function (string $source): void {
    $item = VaultFixtures::item($this->person, ['source' => $source]);
    $headers = PeopleFixtures::app($this->user, stepUp: true);
    $url = "/api/v1/profiles/{$this->person->id}/vault-items/{$item->id}";
    $version = (string) PeopleFixtures::api('GET', $url, [], $headers)->headers->get('ETag');

    PeopleFixtures::api('DELETE', $url, [], $headers + ['If-Match' => $version])->assertStatus(409)->assertJsonPath('code', 'clinical_document');

    expect($item->refresh()->status)->toBe('active');
})->with(['consult', 'partner_lab', 'ocr', 'system']);

it('works the same way in the app, once', function (): void {
    $headers = PeopleFixtures::app($this->user, stepUp: true);
    $url = "/api/v1/profiles/{$this->person->id}/vault-items/{$this->item->id}";
    $version = (string) PeopleFixtures::api('GET', $url, [], $headers)->headers->get('ETag');

    PeopleFixtures::api('DELETE', $url, [], $headers + ['If-Match' => '"00000000000000000000000000000000"'])->assertStatus(412);
    PeopleFixtures::api('DELETE', $url, [], $headers + ['If-Match' => $version])->assertNoContent();
    PeopleFixtures::api('DELETE', $url, [], $headers + ['If-Match' => $version])->assertNotFound();

    expect($this->item->refresh()->status)->toBe('deleted');
});
