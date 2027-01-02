<?php

declare(strict_types=1);

namespace Database\Factories\Perks;

use App\Models\User;
use App\Modules\Perks\Models\TokenEarnRule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A step, a shop tier or a rule for earning that is on needs a second person who agreed to its terms in the same transaction (plan-WP-14, 014010 and 014030). The factories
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
                    $row instanceof TokenEarnRule ? self::agreeRule($row) : self::agree($row->getTable(), (string) $row->getKey(), $row->only(['discount_bp', 'max_discount_taka', 'applies_to', 'measure', 'threshold']));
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
        self::approved('step_terms', $id, 'perks_step_terms(?, ?::jsonb)', [$table, json_encode($terms, JSON_THROW_ON_ERROR)]);
    }

    /** A rule for earning (014030): its place among the others and its end. */
    private static function agreeRule(TokenEarnRule $rule): void
    {
        self::approved('earn_rule', (string) $rule->getKey(), '?::jsonb', [json_encode(['priority' => $rule->priority, 'until' => $rule->valid_to?->getTimestamp()], JSON_THROW_ON_ERROR)]);
    }

    /** @param  list<string>  $terms */
    private static function approved(string $kind, string $id, string $payload, array $terms): void
    {
        [$asks, $agrees] = User::factory()->count(2)->create()->modelKeys();
        $approval = (string) Str::uuid7();
        DB::insert("INSERT INTO money_approvals (id, kind, subject_id, amount_taka, reason, payload, payload_hash, requested_by, expires_at)
            VALUES (?, ?, ?, 0, 'made by a factory', {$payload}, sha256('factory'), ?, now() + interval '7 days')", [$approval, $kind, $id, ...$terms, $asks]);
        DB::update("UPDATE money_approvals SET status = 'approved', decided_by = ? WHERE id = ?", [$agrees, $approval]);
    }
}
