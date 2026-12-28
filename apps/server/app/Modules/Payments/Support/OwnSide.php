<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Which rows of a list are money of the reader's own side, so that the page shows no button there. TwoPeople::isOwn() is the rule and asks
 * several questions per row; here three queries for the whole list first find the few rows where the answer could be yes at all, and only
 * these are asked about. The sieve is wider than the rule (it looks at no date and no state of a link), never narrower.
 *
 * It only hides buttons. Whoever presses is asked again by the Action.
 */
final readonly class OwnSide
{
    public function __construct(private TwoPeople $people) {}

    /**
     * @param  iterable<array{0: string, 1: string|null}>  $rows  who gets the money, and the patient it was for
     * @return array<string, bool> key() of each row => is it the reader's own side
     */
    public function of(User $reader, iterable $rows): array
    {
        $pairs = collect($rows)->keyBy(static fn (array $row): string => self::key($row[0], $row[1]));
        if ($pairs->isEmpty()) {
            return [];
        }
        $near = $this->personsNear($reader);
        $payers = $this->payersNear($reader, array_values($pairs->map(static fn (array $row): string => $row[0])->unique()->all()), $near);

        return $pairs->map(fn (array $row): bool => ($payers->contains($row[0]) || ($row[1] !== null && $near->contains($row[1])))
            && $this->people->isOwn($reader, $row[0], $row[1]))->all();
    }

    public static function key(string $payerId, ?string $personId): string
    {
        return "{$payerId}|{$personId}";
    }

    /** @return Collection<int, string> every record that one of the reader's logins ever had to do with */
    private function personsNear(User $reader): Collection
    {
        return collect(DB::select(<<<'SQL'
            WITH mine AS (
                SELECT u.id FROM users u WHERE u.id = ? OR u.phone_hash = (SELECT me.phone_hash FROM users me WHERE me.id = ?)
            )
            SELECT p.id FROM persons p WHERE p.user_id IN (SELECT id FROM mine)
            UNION SELECT other.person_id FROM family_members me JOIN persons mp ON mp.id = me.person_id
                JOIN family_members other ON other.family_group_id = me.family_group_id WHERE mp.user_id IN (SELECT id FROM mine)
            UNION SELECT g.person_id FROM access_grants g WHERE g.grantee_id IN (SELECT id FROM mine)
                OR g.grantee_id IN (SELECT d.id FROM doctors d WHERE d.user_id IN (SELECT id FROM mine))
            SQL, [$reader->id, $reader->id]))->map(static fn (object $row): string => (string) $row->id)->values();
    }

    /**
     * Those of the payers who are the reader, or who have to do with one of these records.
     *
     * @param  list<string>  $payerIds
     * @param  Collection<int, string>  $near
     * @return Collection<int, string>
     */
    private function payersNear(User $reader, array $payerIds, Collection $near): Collection
    {
        return collect(DB::select(<<<'SQL'
            SELECT DISTINCT payer.id FROM users payer
            JOIN users same ON same.id = payer.id OR same.phone_hash = payer.phone_hash
            WHERE payer.id = ANY (?::uuid[]) AND (
                users_same_person(payer.id, ?::uuid)
                OR EXISTS (SELECT 1 FROM persons p WHERE p.user_id = same.id AND p.id = ANY (?::uuid[]))
                OR EXISTS (SELECT 1 FROM persons p JOIN family_members me ON me.person_id = p.id JOIN family_members other ON other.family_group_id = me.family_group_id
                    WHERE p.user_id = same.id AND other.person_id = ANY (?::uuid[]))
            )
            SQL, [self::array($payerIds), $reader->id, self::array($near->all()), self::array($near->all())]))->map(static fn (object $row): string => (string) $row->id)->values();
    }

    /** @param array<array-key, string> $ids */
    private static function array(array $ids): string
    {
        return '{'.implode(',', $ids).'}';
    }
}
