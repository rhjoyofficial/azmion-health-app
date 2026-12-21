<?php

declare(strict_types=1);

use App\Modules\Accounts\Actions\Access\GrantAccess;
use App\Modules\Accounts\Actions\Access\RevokeAccess;
use App\Modules\Accounts\Models\AccessGrant;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Doctors\Models\Doctor;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\FactorsFixtures;

/*
 * plan-WP-08 decision 17: the grant writers. Step 1 builds GrantAccess (revokes a passed row of the same key, then
 * inserts, so a re-share after an expiry never trips the live-scope UNIQUE) and RevokeAccess (sets revoked_at once).
 * The sharing page (GET/PUT /profiles/{id}/sharing, the diff under the person row lock, the set version) is added here
 * by its group.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->owner = FactorsFixtures::user(['PAT']);
    $this->person = Person::factory()->create(['user_id' => $this->owner->id, 'created_by' => $this->owner->id]);
    $this->grantee = FactorsFixtures::user(['PAT']);
});

/** @return list<string> the action words of the audit rows of one grant row, oldest first */
function shaAudits(string $grantId): array
{
    return DB::table('audit_logs')->where('subject_id', $grantId)->orderBy('occurred_at')->orderBy('id')->pluck('action')->all();
}

it('writes a live family share and audits it', function (): void {
    $grant = app(GrantAccess::class)->handle($this->owner, $this->person->id, 'family_share', 'user', $this->grantee->id, Scope::Bookings);

    expect($grant->source)->toBe('family_share')
        ->and($grant->scope)->toBe('bookings')
        ->and($grant->granted_by)->toBe($this->owner->id)
        ->and($grant->valid_from->equalTo(CarbonImmutable::now()))->toBeTrue()
        ->and($grant->valid_until)->toBeNull()
        ->and($grant->revoked_at)->toBeNull()
        ->and(shaAudits($grant->id))->toBe(['access_grant.granted']);
});

it('returns the live row unchanged when the same scope is granted twice', function (): void {
    $first = app(GrantAccess::class)->handle($this->owner, $this->person->id, 'family_share', 'user', $this->grantee->id, Scope::Bookings);
    $second = app(GrantAccess::class)->handle($this->owner, $this->person->id, 'family_share', 'user', $this->grantee->id, Scope::Bookings);

    expect($second->id)->toBe($first->id)
        ->and(AccessGrant::query()->where('person_id', $this->person->id)->count())->toBe(1)
        ->and(shaAudits($first->id))->toBe(['access_grant.granted']);
});

it('revokes a passed row of the same key before it inserts, so a re-share after an expiry works', function (): void {
    $old = app(GrantAccess::class)->handle($this->owner, $this->person->id, 'family_share', 'user', $this->grantee->id, Scope::Payments, validUntil: CarbonImmutable::now()->addDay());
    $this->clock->advance('2 days');

    $new = app(GrantAccess::class)->handle($this->owner, $this->person->id, 'family_share', 'user', $this->grantee->id, Scope::Payments);

    expect($new->id)->not->toBe($old->id)
        ->and($old->refresh()->revoked_at?->equalTo(CarbonImmutable::now()))->toBeTrue()
        ->and(shaAudits($old->id))->toBe(['access_grant.granted', 'access_grant.revoked'])
        ->and(AccessGrant::query()->where('person_id', $this->person->id)->whereNull('revoked_at')->pluck('id')->all())->toBe([$new->id]);
});

it('keeps a caregiver grant and a family share of the same scope as two rows with two lives', function (): void {
    $link = CaregiverLink::factory()->active()->create(['person_id' => $this->person->id, 'caregiver_user_id' => $this->grantee->id, 'invited_by' => $this->owner->id]);
    $share = app(GrantAccess::class)->handle($this->owner, $this->person->id, 'family_share', 'user', $this->grantee->id, Scope::Bookings);
    $care = app(GrantAccess::class)->handle($this->owner, $this->person->id, 'caregiver_link', 'user', $this->grantee->id, Scope::Bookings, $link->id);

    app(RevokeAccess::class)->handle($this->owner, $care);

    expect($care->id)->not->toBe($share->id)
        ->and($care->caregiver_link_id)->toBe($link->id)
        ->and($care->refresh()->revoked_at)->not->toBeNull()
        ->and($share->refresh()->revoked_at)->toBeNull();
});

it('writes a doctor share for one vault item with its end date', function (): void {
    $doctor = Doctor::factory()->create();
    $itemId = strtolower((string) Str::uuid7());
    $until = CarbonImmutable::now()->addDays(7);

    $grant = app(GrantAccess::class)->handle($this->owner, $this->person->id, 'doctor_share', 'doctor', $doctor->id, Scope::VaultItem, validUntil: $until, itemType: 'vault_document', itemId: $itemId);

    expect($grant->grantee_type)->toBe('doctor')
        ->and($grant->item_id)->toBe($itemId)
        ->and($grant->valid_until?->equalTo($until))->toBeTrue();
});

it('refuses the two scopes that are never a grant row', function (Scope $scope): void {
    expect(fn () => app(GrantAccess::class)->handle($this->owner, $this->person->id, 'family_share', 'user', $this->grantee->id, $scope))
        ->toThrow(InvalidArgumentException::class);
})->with([[Scope::Manage], [Scope::RemovedRecord]]);

it('revokes once and audits once; a second revoke changes nothing', function (): void {
    $grant = app(GrantAccess::class)->handle($this->owner, $this->person->id, 'family_share', 'user', $this->grantee->id, Scope::Consults);
    $this->clock->advance('60 seconds');

    expect(app(RevokeAccess::class)->handle($this->owner, $grant, 'no longer needed'))->toBeTrue();
    $revokedAt = $grant->refresh()->revoked_at;
    $this->clock->advance('60 seconds');

    expect(app(RevokeAccess::class)->handle($this->owner, $grant))->toBeFalse()
        ->and($grant->refresh()->revoked_at?->equalTo($revokedAt))->toBeTrue()
        ->and(shaAudits($grant->id))->toBe(['access_grant.granted', 'access_grant.revoked'])
        ->and(DB::table('audit_logs')->where('subject_id', $grant->id)->where('action', 'access_grant.revoked')->value('reason'))->toBe('no longer needed');
});
