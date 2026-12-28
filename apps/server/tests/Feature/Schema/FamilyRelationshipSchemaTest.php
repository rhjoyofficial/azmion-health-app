<?php

declare(strict_types=1);

use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Support\Relationship;
use Illuminate\Support\Facades\DB;

/*
 * family_members.relationship holds only the words of the enum Relationship (migration 2026_12_28_003100), as
 * account_invitations did from the beginning. The sample data wrote 'child' and 'relative' until WP-18a, so an old
 * database can still have them: there the migration stops and names the rows. It never changes one by itself.
 */

const FAMILY_RELATIONSHIP_CHECK = 'family_members_relationship_check';

function familyRelationshipMigration(): object
{
    return require database_path('migrations/2026_12_28_003100_check_relationship_of_family_members.php');
}

function familyRelationshipIsChecked(): bool
{
    return (bool) DB::scalar('SELECT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = ? AND convalidated)', [FAMILY_RELATIONSHIP_CHECK]);
}

/** An adult of a new group with this word. */
function familyRelationshipRow(?string $word): FamilyMember
{
    return FamilyMember::factory()->adult()->create(['family_group_id' => FamilyGroup::factory()->create()->id, 'relationship' => $word]);
}

it('takes every word of the enum, and no word at all', function (?string $word): void {
    schemaAccepts(fn () => familyRelationshipRow($word));
})->with([null, ...array_column(Relationship::cases(), 'value')]);

it('refuses a word the app does not know', function (string $word): void {
    schemaRefuses(fn () => familyRelationshipRow($word), FAMILY_RELATIONSHIP_CHECK);
})->with(['child', 'relative', 'wife', 'self', 'Son', '']);

it('holds the same words as the enum, in both tables', function (string $check): void {
    $rule = (string) DB::scalar('SELECT pg_get_constraintdef(oid) FROM pg_constraint WHERE conname = ?', [$check]);
    preg_match_all("/'([^']*)'::text/", $rule, $words);

    expect($words[1])->toEqualCanonicalizing(array_column(Relationship::cases(), 'value'));
})->with([FAMILY_RELATIONSHIP_CHECK, 'account_invitations_relationship_check']);

it('goes down and up again, and the rows stay as they are', function (): void {
    $row = familyRelationshipRow('spouse');

    familyRelationshipMigration()->down();
    expect(familyRelationshipIsChecked())->toBeFalse();

    familyRelationshipMigration()->up();
    expect(familyRelationshipIsChecked())->toBeTrue()
        ->and($row->refresh()->relationship)->toBe('spouse');
});

it('stops on old words, names the words and the rows, and changes nothing', function (): void {
    familyRelationshipMigration()->down();
    $child = familyRelationshipRow('child');
    $relative = familyRelationshipRow('relative');
    $right = familyRelationshipRow('mother');
    $before = DB::table('family_members')->orderBy('id')->get()->toArray();

    $said = null;
    try {
        familyRelationshipMigration()->up();
    } catch (RuntimeException $stop) {
        $said = $stop->getMessage();
    }

    expect($said)->toContain('2026_12_28_003100 stops', '2 row(s)', "{$child->id} (child)", "{$relative->id} (relative)")
        ->not->toContain((string) $right->id)
        ->and(familyRelationshipIsChecked())->toBeFalse()
        ->and(DB::table('family_members')->orderBy('id')->get()->toArray())->toEqual($before);

    // Somebody who knows the family has set the right words: now it goes up.
    $child->update(['relationship' => 'daughter']);
    $relative->update(['relationship' => 'other']);
    familyRelationshipMigration()->up();
    expect(familyRelationshipIsChecked())->toBeTrue();
});
