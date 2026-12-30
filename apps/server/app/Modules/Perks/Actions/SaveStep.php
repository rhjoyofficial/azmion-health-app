<?php

declare(strict_types=1);

namespace App\Modules\Perks\Actions;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Payments\Contracts\PerkTerms;
use App\Modules\Payments\Models\MoneyApproval;
use App\Modules\Payments\Support\PaymentProblem;
use App\Modules\Payments\Support\TwoPeople;
use App\Modules\Perks\Models\LoyaltyTier;
use App\Modules\Perks\Models\PerkTier;
use App\Modules\Perks\Support\OfficeRights;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * A loyalty step or a tier of the shop (plan-WP-14 decision 9). It gives a discount to everybody who stands on it, so it goes on, or gives more
 * while it is on, only when a second person agrees to exactly these terms; off, and less, one person does alone. The terms of a loyalty step
 * never change (001710): other terms are another step.
 *
 * Locks: the request (first), then the step.
 */
final readonly class SaveStep
{
    public const array MODELS = ['loyalty' => LoyaltyTier::class, 'shop' => PerkTier::class];

    public function __construct(private TwoPeople $people, private Clock $clock, private AuditLogger $audit) {}

    /**
     * A new step is off.
     *
     * @param  'loyalty'|'shop'  $kind
     * @param  array<string, mixed>  $terms  of SaveStepRequest
     *
     * @throws PaymentProblem step_key_taken (422)
     * @throws AuthorizationException
     */
    public function make(User $by, string $kind, array $terms): LoyaltyTier|PerkTier
    {
        OfficeRights::change($by);
        try {
            return DB::transaction(function () use ($kind, $terms): LoyaltyTier|PerkTier {
                $step = self::MODELS[$kind]::query()->create([...$terms, 'is_active' => false, ...($kind === 'loyalty' ? ['valid_from' => $this->clock->now()] : [])])->refresh();
                $this->audit->audit("{$kind}_step.made", $step, after: $step->only(['key', 'discount_bp', 'max_discount_taka', 'applies_to', 'is_active']));

                return $step;
            });
        } catch (UniqueConstraintViolationException) {
            throw new PaymentProblem('step_key_taken', 422, 'key');
        }
    }

    /**
     * Asks a second person: to switch it on, or for a tier of the shop that is on, to other terms.
     *
     * @param  'loyalty'|'shop'  $kind
     * @param  array{discount_bp?: int, max_discount_taka?: int|null}  $terms  what a tier of the shop gives from then on
     * @return bool it is done; false: it waits for a second person
     *
     * @throws PaymentProblem step_is_on, step_twice, waits_already (409)
     * @throws AuthorizationException
     */
    public function change(User $by, string $kind, string $stepId, string $reason, array $terms = []): bool
    {
        OfficeRights::change($by);
        $terms = $kind === 'shop' ? $terms : [];

        return DB::transaction(function () use ($by, $kind, $stepId, $reason, $terms): bool {
            $step = self::MODELS[$kind]::query()->find($stepId) ?? throw new NotFoundHttpException;
            [$bp, $most] = [$step->discount_bp, $step->max_discount_taka ?? PHP_INT_MAX];
            $step->fill($terms);
            $isLess = $step->discount_bp <= $bp && ($step->max_discount_taka ?? PHP_INT_MAX) <= $most;
            if ($step->is_active && ! $step->isDirty()) {
                throw new PaymentProblem('step_is_on');
            }
            // Less, or a step that is off: nobody gets more by it.
            if ($terms !== [] && ($isLess || ! $step->is_active)) {
                $this->write($kind, $stepId, $terms, $reason);

                return true;
            }
            $this->assertAlone($kind, $step);
            $this->people->ask(PerkTerms::STEP, $stepId, 0, $by, $reason, payload: self::payload($step));

            return false;
        }, 3);
    }

    /** At once and alone. */
    public function switchOff(User $by, string $kind, string $stepId, string $reason): void
    {
        OfficeRights::change($by);
        DB::transaction(fn () => $this->write($kind, $stepId, ['is_active' => false], $reason), 3);
    }

    /** @param  array{name_en: string, name_bn: string}  $names */
    public function rename(User $by, string $kind, string $stepId, array $names): void
    {
        OfficeRights::change($by);
        DB::transaction(fn () => $this->write($kind, $stepId, $names, null), 3);
    }

    /**
     * The second person: from the same moment the step gives exactly what was asked for.
     *
     * @throws PaymentProblem nothing_waits, second_person_same, asker_may_not, step_twice (409)
     * @throws AuthorizationException
     */
    public function decide(User $by, MoneyApproval $asked, bool $agrees): void
    {
        OfficeRights::change($by);
        DB::transaction(function () use ($by, $asked, $agrees): void {
            $row = $this->people->decide($asked->id, $by, $agrees);
            if (! $agrees) {
                return;
            }
            $this->people->assertAskerMayStill($row->requested_by, ...OfficeRights::CHANGE);
            $terms = $row->payload ?? [];
            $kind = ($terms['table'] ?? null) === 'loyalty_tiers' ? 'loyalty' : 'shop';
            $step = self::locked($kind, $row->subject_id);
            $this->assertAlone($kind, $step);
            // The terms of a loyalty step stand for ever; those of the shop are the ones that were agreed to.
            $step->fill([...($kind === 'shop' ? ['discount_bp' => $terms['discount_bp'] ?? 0, 'max_discount_taka' => $terms['max_discount_taka'] ?? null] : []), 'is_active' => true]);
            // Another column has moved since: that is not what somebody agreed to.
            if (TwoPeople::hash(self::payload($step)) !== TwoPeople::hash($terms)) {
                throw new PaymentProblem('nothing_waits');
            }
            $this->save($kind, $step, $row->reason, $by->id);
        }, 3);
    }

    /** @param  array<string, mixed>  $change */
    private function write(string $kind, string $stepId, array $change, ?string $reason): void
    {
        $step = self::locked($kind, $stepId)->fill($change);
        if ($step->isDirty()) {
            $this->save($kind, $step, $reason);
        }
    }

    private function save(string $kind, LoyaltyTier|PerkTier $step, ?string $reason, ?string $agreedBy = null): void
    {
        $changed = array_keys($step->getDirty());
        $before = array_intersect_key($step->getOriginal(), array_flip($changed));
        $step->save();
        $this->audit->audit("{$kind}_step.changed", $step, $before, [...$step->only($changed), ...($agreedBy === null ? [] : ['agreed_by' => $agreedBy])], $reason);
    }

    /**
     * Two steps that count the same way from the same number: nobody could say on which one a person stands.
     *
     * @throws PaymentProblem step_twice (409)
     */
    private function assertAlone(string $kind, LoyaltyTier|PerkTier $step): void
    {
        if ($step instanceof LoyaltyTier && LoyaltyTier::query()->whereKeyNot($step->id)->where('is_active', true)->where('measure', $step->measure)->where('threshold', $step->threshold)->exists()) {
            throw new PaymentProblem('step_twice');
        }
    }

    /**
     * The database compares it word by word with the row that is saved (perks_step_terms, 014010).
     *
     * @return array<string, mixed>
     */
    private static function payload(LoyaltyTier|PerkTier $step): array
    {
        return ['table' => $step->getTable(), 'discount_bp' => $step->discount_bp, 'max_discount_taka' => $step->max_discount_taka, 'applies_to' => $step->applies_to,
            'measure' => $step instanceof LoyaltyTier ? $step->measure : null, 'threshold' => $step instanceof LoyaltyTier ? $step->threshold : null];
    }

    private static function locked(string $kind, string $stepId): LoyaltyTier|PerkTier
    {
        return self::MODELS[$kind]::query()->whereKey($stepId)->lockForUpdate()->first() ?? throw new NotFoundHttpException;
    }
}
