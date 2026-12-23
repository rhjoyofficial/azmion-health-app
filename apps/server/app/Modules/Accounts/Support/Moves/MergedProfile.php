<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support\Moves;

use App\Core\Time\Clock;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Models\Person;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * What stays of the profile a young person got when they signed up, once their login has moved to the record the family
 * kept for them (plan-WP-08 decision 38): a tombstone other rows may point at, its consent rows kept as they are, and one
 * line in the deletion log. Only for a profile OwnAccountRefusals found empty, so nothing of anybody is lost here.
 */
final class MergedProfile
{
    /** No name of anybody; no page ever shows it, for the row is erased. */
    public const string NAME = 'Merged profile';

    public const string RULE = 'accounts.own_account_move';

    public function __construct(private readonly Clock $clock) {}

    /** Takes the login off the profile first: a login has one person (persons_user_id_unique). */
    public function leave(Person $signUp, AccountInvitation $move): void
    {
        $now = $this->clock->now();
        $signUp->forceFill([
            'user_id' => null, 'display_name' => self::NAME, 'birth_date' => null, 'upazila_id' => null, 'blood_group' => null,
            'completeness_pct' => 0, 'erased_at' => $now, 'updated_at' => $now,
        ])->save();
        DB::table('deletion_logs')->insert([
            'data_type' => 'persons', 'record_id' => $signUp->id, 'person_id' => $signUp->id, 'method' => 'tombstoned', 'trigger' => 'data_rights',
            'rule_key' => self::RULE, 'rule_value' => $move->id, 'files_deleted' => 0, 'job_run_id' => (string) Str::uuid7(), 'deleted_at' => $now->format('Y-m-d H:i:s.uP'),
        ]);
    }
}
