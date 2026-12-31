<?php

declare(strict_types=1);

namespace App\Modules\Perks\Actions;

use App\Core\Audit\AuditLogger;
use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Payments\Contracts\AskedTerms;
use App\Modules\Payments\Contracts\PerkTerms;
use App\Modules\Payments\Support\PaymentProblem;
use App\Modules\Payments\Support\TwoPeople;
use App\Modules\Perks\Models\TokenEarnRule;
use App\Modules\Perks\Support\OfficeRights;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * A rule for earning tokens (plan-WP-14 decisions 6 and 9, WP-14c). It is born off and goes on only when a second person agrees; off one person
 * does alone and at once. What it gives never changes, because every lot of tokens names its rule: other terms are another rule.
 *
 * Every press carries the version of the page it was made on. Lock order: the request, then the rule.
 */
final readonly class SaveEarnRule
{
    private const string TABLE = 'token_earn_rules';

    public function __construct(private TwoPeople $people, private Clock $clock, private AuditLogger $audit) {}

    /**
     * @param  array<string, mixed>  $terms  of EarnRuleRequest
     *
     * @throws AuthorizationException
     */
    public function make(User $by, array $terms): TokenEarnRule
    {
        OfficeRights::change($by);

        return DB::transaction(function () use ($by, $terms): TokenEarnRule {
            $rule = TokenEarnRule::query()->create([...$terms, 'transaction_type' => 'consult', 'is_active' => false, 'created_by' => $by->id])->refresh();
            $this->audit->audit('earn_rule.made', $rule, after: $rule->only(['name', ...array_keys($terms), 'is_active']));

            return $rule;
        });
    }

    /**
     * Asks a second person to switch it on.
     *
     * @throws PaymentProblem earn_rule_is_on, earn_rule_over, waits_already (409)
     * @throws StaleWrite
     * @throws AuthorizationException
     */
    public function askOn(User $by, string $ruleId, string $reason, ?string $version): void
    {
        OfficeRights::change($by);
        DB::transaction(function () use ($by, $ruleId, $reason, $version): void {
            $rule = TokenEarnRule::query()->find($ruleId) ?? throw new NotFoundHttpException;
            $this->assertCanGoOn($rule);
            $this->people->ask(PerkTerms::RULE, $rule->id, 0, $by, $reason, payload: self::payload($rule));
            ETag::check(self::TABLE, $rule->id, $version);
        }, 3);
    }

    /**
     * At once and alone; a second tap changes nothing.
     *
     * @throws StaleWrite
     * @throws AuthorizationException
     */
    public function switchOff(User $by, string $ruleId, string $reason, ?string $version): void
    {
        OfficeRights::change($by);
        DB::transaction(function () use ($ruleId, $reason, $version): void {
            $rule = self::locked($ruleId);
            if ($rule->is_active) {
                ETag::check(self::TABLE, $rule->id, $version);
                $this->save($rule, false, $reason);
            }
        }, 3);
    }

    /**
     * The second person: from the same moment consults earn by it.
     *
     * @throws PaymentProblem nothing_waits, second_person_same, asker_may_not, earn_rule_is_on, earn_rule_over (409)
     * @throws AuthorizationException
     */
    public function decide(User $by, AskedTerms $asked, bool $agrees): void
    {
        OfficeRights::change($by);
        DB::transaction(function () use ($by, $asked, $agrees): void {
            $row = $this->people->decide($asked->id, $by, $agrees);
            if (! $agrees) {
                return;
            }
            $this->people->assertAskerMayStill($row->requested_by, ...OfficeRights::CHANGE);
            $rule = self::locked($row->subject_id);
            $this->assertCanGoOn($rule);
            // Its place or its last day has moved since: that is not what somebody agreed to.
            if (TwoPeople::hash(self::payload($rule)) !== TwoPeople::hash($row->payload ?? [])) {
                throw new PaymentProblem('nothing_waits');
            }
            $this->save($rule, true, $row->reason, $by->id);
        }, 3);
    }

    /** @throws PaymentProblem earn_rule_is_on, earn_rule_over (409) */
    private function assertCanGoOn(TokenEarnRule $rule): void
    {
        if ($rule->is_active) {
            throw new PaymentProblem('earn_rule_is_on');
        }
        if ($rule->valid_to?->lessThanOrEqualTo($this->clock->now()) === true) {
            throw new PaymentProblem('earn_rule_over');
        }
    }

    private function save(TokenEarnRule $rule, bool $isOn, string $reason, ?string $agreedBy = null): void
    {
        $rule->update(['is_active' => $isOn]);
        ETag::touch(self::TABLE, $rule->id);
        $this->audit->audit('earn_rule.changed', $rule, ['is_active' => ! $isOn], ['is_active' => $isOn, ...($agreedBy === null ? [] : ['agreed_by' => $agreedBy])], $reason);
    }

    /**
     * What the database compares with the row that goes on (token_earn_rules_second_person, 014030). The other terms cannot change.
     *
     * @return array{priority: int, until: int|null}
     */
    private static function payload(TokenEarnRule $rule): array
    {
        return ['priority' => $rule->priority, 'until' => $rule->valid_to?->getTimestamp()];
    }

    private static function locked(string $ruleId): TokenEarnRule
    {
        return TokenEarnRule::query()->whereKey($ruleId)->lockForUpdate()->first() ?? throw new NotFoundHttpException;
    }
}
