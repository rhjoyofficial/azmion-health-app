<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Family;

use App\Core\Audit\AuditLogger;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\Families;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Makes the actor's family group (plan-WP-08 decision 11): the group and its holder member row in one transaction, each
 * pointing at the other (deferred FK). Explicit, or as the first step of the first dependant or invitation, then inside
 * that Action's transaction. One held group per person: a second one answers 409 `already_holds_family`, also when two
 * calls run at the same moment (the partial UNIQUE decides).
 */
final class CreateFamilyGroup
{
    public const int NAME_MAX = 60;

    public function __construct(
        private readonly Families $families,
        private readonly SettingsService $settings,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /** @param  string|null  $name  1 to 60, checked by the Form Request; null: "{first name}'s family" in the language of the request */
    public function handle(User $actor, ?string $name = null): FamilyGroup
    {
        try {
            return DB::transaction(function () use ($actor, $name): FamilyGroup {
                $person = $this->families->ownPerson($actor);
                if (FamilyMember::query()->where('person_id', $person->id)->where('member_role', 'holder')->whereNull('left_at')->exists()) {
                    throw new AccountsProblem('already_holds_family', 409);
                }
                $now = $this->clock->now();
                $memberId = (string) Str::uuid7();
                $name ??= self::madeUpName($person->display_name);
                $group = FamilyGroup::query()->create([
                    'name' => $name,
                    'holder_user_id' => $actor->id,
                    'holder_member_id' => $memberId,
                    'max_members_snapshot' => $this->settings->int('family.max_members'),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                (new FamilyMember)->forceFill([
                    'id' => $memberId,
                    'family_group_id' => $group->id,
                    'person_id' => $person->id,
                    'member_role' => 'holder',
                    'can_manage_dependants' => true,
                    'joined_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->save();
                $this->audit->audit('family_group.created', $group, after: ['max_members_snapshot' => $group->max_members_snapshot]);

                return $group;
            }, 2);
        } catch (UniqueConstraintViolationException) {
            throw new AccountsProblem('already_holds_family', 409);
        }
    }

    private static function madeUpName(string $displayName): string
    {
        $first = explode(' ', trim($displayName))[0];
        $around = mb_strlen(Words::get('accounts.family.default_name', ['name' => '']));

        return Words::get('accounts.family.default_name', ['name' => mb_substr($first, 0, self::NAME_MAX - $around)]);
    }
}
