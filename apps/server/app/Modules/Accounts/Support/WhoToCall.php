<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Database\Casts\PgArray;
use App\Models\User;
use App\Modules\Accounts\Enums\PhoneOf;
use Illuminate\Support\Facades\DB;

/**
 * Whom the office calls about a person, and on which number (plan-WP-12 decisions 31 and 46). A child or a parent without a
 * login has no phone, so the number is of somebody who can decide: the person's own login; else a manager of the family, the
 * holder first; else who booked, while that right still stands (a caregiver whose access has ended is not called). Nobody who
 * is on the way to deletion is called.
 *
 * It asks nobody's right: the caller has asked who may see the list, shows a number in full or masked, and writes the access log
 * of every person whose number it shows in full.
 *
 * @phpstan-type Contact array{phone: string, of: PhoneOf, name: string|null}
 */
final class WhoToCall
{
    public function __construct(private readonly PersonAccess $access, private readonly PrivacyFilter $hidden, private readonly PersonNames $names) {}

    /**
     * One question for all, and one more for each row whose person has no number of their own or of their family. The key is the
     * booking, not the person: two bookings of one person may be made by two people.
     *
     * @param  array<string, array{person: string, booker: string, consult: string|null}>  $asked
     * @return array<string, Contact> by the same key; nobody to call = no entry
     */
    public function of(array $asked): array
    {
        [$there, $open] = [SwitchedOff::presentSql('p'), SwitchedOff::openSql('caller')];
        $rows = DB::select(<<<SQL
            SELECT p.id AS person_id, u.id AS user_id, c.kind, caller.display_name AS name
              FROM persons p
              JOIN LATERAL (
                    SELECT p.id AS person_id, 'patient' AS kind, 0 AS place WHERE p.user_id IS NOT NULL
                    UNION ALL
                    SELECT m.person_id, 'manager', CASE m.member_role WHEN 'holder' THEN 1 ELSE 2 END
                      FROM family_members d JOIN family_members m ON m.family_group_id = d.family_group_id
                     WHERE p.user_id IS NULL AND d.person_id = p.id AND d.member_role = 'dependant' AND d.left_at IS NULL
                       AND m.left_at IS NULL AND m.member_role IN ('holder', 'adult') AND m.can_manage_dependants
                   ) c ON true
              JOIN persons caller ON caller.id = c.person_id
              JOIN users u ON u.id = caller.user_id AND u.status = 'active' AND u.phone_enc IS NOT NULL
             WHERE p.id = ANY (?::uuid[]) AND {$there} AND {$open}
             ORDER BY c.place, u.id
            SQL, [PgArray::literal(array_values(array_unique(array_column($asked, 'person'))))]);

        $chosen = [];
        foreach ($rows as $row) {
            $chosen[$row->person_id] ??= $row;
        }
        $logins = User::query()->whereIn('id', [...array_column($chosen, 'user_id'), ...array_column($asked, 'booker')])->get()->keyBy('id');

        $contacts = [];
        foreach ($asked as $key => $one) {
            $row = $chosen[$one['person']] ?? null;
            $login = $logins[$row->user_id ?? $one['booker']] ?? null;
            if ($login === null || ($row === null && ! $this->stillActs($login, $one['person'], $one['consult']))) {
                continue;
            }
            $phone = $login->phone_enc;
            if (is_string($phone) && $phone !== '') {
                $contacts[$key] = [
                    'phone' => $phone,
                    'of' => PhoneOf::from($row->kind ?? PhoneOf::Booker->value),
                    'name' => $row !== null ? $row->name : ($this->names->ofLogins([$login->id])[$login->id] ?? null),
                ];
            }
        }

        return $contacts;
    }

    /** Nobody is called about a consult that was hidden from them: the call would tell it. */
    private function stillActs(User $booker, string $personId, ?string $consultId): bool
    {
        return $booker->status === 'active'
            && in_array($this->access->basis($booker, $personId, Scope::Bookings), [PersonBasis::FamilyManager, PersonBasis::Caregiver], true)
            && ($consultId === null || ! $this->hidden->hides($booker, $personId, HiddenItemType::Consult->value, $consultId));
    }
}
