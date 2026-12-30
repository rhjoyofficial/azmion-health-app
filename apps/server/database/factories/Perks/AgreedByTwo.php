<?php

declare(strict_types=1);

namespace Database\Factories\Perks;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A step or a shop tier that is on needs a second person who agreed to its terms in the same transaction (plan-WP-14, 014010). The factories
 * write that agreement too, so that a test asks for a step and gets one.
 *
 * @template TModel of Model
 */
trait AgreedByTwo
{
    /** @param  Collection<int, TModel>  $results */
    protected function store(Collection $results): void
    {
        DB::transaction(function () use ($results): void {
            $results->each(function (Model $row): void {
                $row->setAttribute('id', $row->getAttribute('id') ?? (string) Str::uuid7());
                if ($row->getAttribute('is_active') === true) {
                    self::agree($row->getTable(), (string) $row->getKey(), $row->only(['discount_bp', 'max_discount_taka', 'applies_to', 'measure', 'threshold']));
                }
            });
            parent::store($results);
        });
    }

    /**
     * Two fresh people agree to these terms, now.
     *
     * @param  array<string, mixed>  $terms  the terms as the row will have them
     */
    public static function agree(string $table, string $id, array $terms): void
    {
        [$asks, $agrees] = User::factory()->count(2)->create()->modelKeys();
        $approval = (string) Str::uuid7();
        DB::insert("INSERT INTO money_approvals (id, kind, subject_id, amount_taka, reason, payload, payload_hash, requested_by, expires_at)
            VALUES (?, 'step_terms', ?, 0, 'made by a factory', perks_step_terms(?, ?::jsonb), sha256('factory'), ?, now() + interval '7 days')",
            [$approval, $id, $table, json_encode($terms, JSON_THROW_ON_ERROR), $asks]);
        DB::update("UPDATE money_approvals SET status = 'approved', decided_by = ? WHERE id = ?", [$agrees, $approval]);
    }
}
