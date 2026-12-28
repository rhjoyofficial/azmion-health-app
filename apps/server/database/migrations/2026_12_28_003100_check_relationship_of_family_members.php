<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * family_members.relationship holds only the words the app knows (plan-WP-08 decision 13), like account_invitations. The
 * list is written out here, because a migration does not change with the code; FamilyRelationshipSchemaTest compares it
 * with the enum App\Modules\Accounts\Support\Relationship. NULL stays allowed: the holder has no word.
 *
 * Sample data from before WP-18a can hold 'child' or 'relative'. Which word is right only the family knows, so up() stops
 * and names the rows. It never changes one.
 */
return new class extends Migration
{
    private const string WORDS = "('son','daughter','father','mother','grandparent','grandchild','spouse','sibling','other')";

    public function up(): void
    {
        $wrong = DB::select('SELECT id, relationship FROM family_members WHERE relationship NOT IN '.self::WORDS.' ORDER BY id');
        if ($wrong !== []) {
            throw new RuntimeException(sprintf(
                '2026_12_28_003100 stops: a family member has a relationship the app does not know. %d row(s): %s. On a local database run sample:reset first.',
                count($wrong),
                implode(', ', array_map(fn (object $row): string => "{$row->id} ({$row->relationship})", $wrong)),
            ));
        }

        DB::statement('ALTER TABLE family_members ADD CONSTRAINT family_members_relationship_check CHECK (relationship IS NULL OR relationship IN '.self::WORDS.')');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE family_members DROP CONSTRAINT family_members_relationship_check');
    }
};
