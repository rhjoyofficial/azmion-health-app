<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Profile;

use App\Core\Audit\AuditLogger;
use App\Core\Crypto\BlindIndex;
use App\Core\Http\RateLimits;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Models\PersonIdentity;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Accounts\Support\SensitiveAction;
use App\Modules\Foundation\Actions\RaiseFraudSignal;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Saves the NID and the address of the own person or a managed dependant (plan-WP-08 decision 7), encrypted, with the
 * NID's blind index. Order: manage scope (404), fresh step-up and cool-off (decision 46), then the count of the try, then
 * the save. "This number is held by someone" is the one thing a refusal tells, so every try of a NID counts, taken or
 * refused; the count is here and not on the route, because an address alone, or removing the number, is no try and the hit
 * writes rows. The first try over the limit writes the audit row and the fraud signal; later ones of the same window only
 * answer 429.
 * Two saves of one number in a race: the database's UNIQUE decides, the loser gets the same 422 `nid_unavailable`.
 */
final class SaveIdentity
{
    private const int COUNTED_DAYS = 30;

    private const string NID_UNIQUE = 'person_identities_nid_hash_unique';

    public function __construct(
        private readonly PersonAccess $access,
        private readonly SensitiveAction $sensitive,
        private readonly RaiseFraudSignal $fraud,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /** @param  array{nid?: string|null, address?: string|null}  $data  only what was sent; the NID as digits (NidNumber), null to remove it */
    public function handle(User $actor, string $personId, array $data): void
    {
        $this->access->authorize($actor, $personId, Scope::Manage);
        $this->sensitive->check($actor);
        if (isset($data['nid'])) {
            $this->countTry($actor);
        }

        $this->save($actor, $personId, $data);
    }

    /**
     * Two unique keys can refuse the row. The NID's own is the answer of decision 7; the person's means that another first
     * save of the same person was quicker, so the row is there now and the save runs once more (review L3).
     *
     * @param  array{nid?: string|null, address?: string|null}  $data
     */
    private function save(User $actor, string $personId, array $data, bool $again = false): void
    {
        try {
            DB::transaction(function () use ($actor, $personId, $data): void {
                // The person row first, then the right again: the profile may have become a tombstone while this waited (decision 38).
                DB::update('UPDATE persons SET updated_at = updated_at WHERE id = ?', [$personId]);
                $this->access->forget();
                $this->access->authorize($actor, $personId, Scope::Manage);
                $now = $this->clock->now();
                $row = PersonIdentity::query()->where('person_id', $personId)->lockForUpdate()->first();
                $changes = [];
                if (array_key_exists('nid', $data) && $row?->nid_number_enc !== $data['nid']) {
                    $changes['nid_number_enc'] = $data['nid'];
                    $changes['nid_hash'] = $data['nid'] === null ? null : BlindIndex::of(BlindIndex::NID, $data['nid']);
                }
                if (array_key_exists('address', $data) && $row?->address_enc !== $data['address']) {
                    $changes['address_enc'] = $data['address'];
                }
                if ($changes === []) {
                    return;
                }
                $row ??= new PersonIdentity(['person_id' => $personId, 'created_at' => $now]);
                $before = array_intersect_key(['nid_number_enc' => $row->nid_number_enc, 'address_enc' => $row->address_enc], $changes);
                $row->forceFill([...$changes, 'verified_at' => null, 'verified_by' => null, 'updated_at' => $now])->save();
                // The trail says which of the two changed, never a value: both columns are encrypted (AuditFieldClassifier).
                $this->audit->audit('identity.saved', $row, before: $before, after: array_diff_key($changes, ['nid_hash' => true]));
            }, 2);
        } catch (UniqueConstraintViolationException $e) {
            if (str_contains($e->getMessage(), self::NID_UNIQUE)) {
                throw new AccountsProblem('nid_unavailable', 422, 'nid');
            }
            if ($again) {
                throw $e;
            }
            $this->save($actor, $personId, $data, again: true);
        }
    }

    /** @throws AccountsProblem nid_limit (429) */
    private function countTry(User $actor): void
    {
        [$count, $minutes] = RateLimits::accountPair('nid_save');
        $key = "nid_save:{$actor->id}";
        $tries = RateLimiter::hit($key, $minutes * 60);
        // For the list of misuse: every try of thirty days, so that one decision there does not silence a login that goes on.
        $all = RateLimiter::hit("nid_tries:{$actor->id}", self::COUNTED_DAYS * 86400);
        if ($tries <= $count) {
            return;
        }
        $isFirst = $tries === $count + 1;
        if ($isFirst || ($tries - 1) % max(1, $count) === 0) {
            DB::transaction(function () use ($actor, $all, $isFirst): void {
                if ($isFirst) {
                    $this->audit->audit('identity.nid_limit_hit', $actor);
                }
                $this->fraud->handle('other', 'users', $actor->id, 50, ['kind' => 'nid_tries'], $all);
            });
        }

        throw new AccountsProblem('nid_limit', 429, 'nid', ['m' => max(1, intdiv(RateLimiter::availableIn($key) + 59, 60))]);
    }
}
