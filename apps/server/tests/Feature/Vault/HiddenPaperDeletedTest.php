<?php

declare(strict_types=1);

use App\Modules\Accounts\Models\PrivacyRule;
use Illuminate\Support\Facades\DB;
use Tests\Support\PeopleFixtures;
use Tests\Support\VaultFixtures;

/*
 * Walk of 26 Dec, L1: a paper that was hidden and then deleted stayed in the list "Hidden" of Privacy and sharing, as a line that
 * leads nowhere and cannot be told from a real one.
 */

beforeEach(function (): void {
    $this->clock = VaultFixtures::boot();
    [$this->user, $this->person] = PeopleFixtures::patient();
    $this->item = VaultFixtures::item($this->person, ['title' => 'Blood test']);
    $this->kept = VaultFixtures::item($this->person, ['title' => 'X-ray']);
    [$adult] = PeopleFixtures::patient('Salma Khatun');
    VaultFixtures::hide($this->item);
    VaultFixtures::hide($this->item, $adult);
    VaultFixtures::hide($this->kept);
    PeopleFixtures::web($this->user, stepUp: true);
    $this->listed = fn (): array => array_column(PeopleFixtures::page("/app/people/{$this->person->id}/sharing")[1]['hidden'], 'itemId');
});

it('takes the hiding of a paper away with the paper, for everyone and for one adult, and writes it down', function (): void {
    $page = "/app/people/{$this->person->id}/vault/items/{$this->item->id}";
    $version = PeopleFixtures::page($page)[1]['own']['change']['version'];
    expect(($this->listed)())->toHaveCount(3);

    PeopleFixtures::form('delete', $page, ['version' => $version], $page)->assertStatus(303)->assertSessionHasNoErrors();

    expect(($this->listed)())->toBe([$this->kept->id])
        ->and(PrivacyRule::query()->pluck('item_id')->all())->toBe([$this->kept->id])
        ->and(DB::table('audit_logs')->where('action', 'privacy_rule.removed')->count())->toBe(2);
});

it('does not list the hiding of a paper that was deleted before', function (): void {
    DB::table('vault_items')->where('id', $this->item->id)->update(['status' => 'deleted', 'deleted_at' => $this->clock->now()]);

    expect(($this->listed)())->toBe([$this->kept->id]);
});

it('still lists the hidden items of the other kinds', function (): void {
    PrivacyRule::factory()->create(['person_id' => $this->person->id, 'item_type' => 'observation', 'item_id' => $this->item->id]);
    DB::table('vault_items')->where('id', $this->item->id)->update(['status' => 'deleted', 'deleted_at' => $this->clock->now()]);

    expect(($this->listed)())->toEqualCanonicalizing([$this->item->id, $this->kept->id]);
});
