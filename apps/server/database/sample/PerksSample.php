<?php

declare(strict_types=1);

namespace Database\Sample;

use App\Core\Sample\SampleTally;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * What the office gives away (plan-WP-14): the step Silver is on, agreed to by two sample people as the database wants it, and one code that
 * works. The other steps and the tiers of the shop stay off, so that the page has something to switch on. After the logins, whose names stand
 * on both; before the money, so a reset takes the baskets that used the code first.
 */
final class PerksSample extends SamplePart
{
    public const string STEP = 'sample_silver';

    /** 40 uses of 50 taka: what one person may switch on alone. */
    public const string COUPON = 'SAMPLE50';

    protected function write(SampleTally $tally): void
    {
        [$asks, $agrees] = array_map(static fn (string $code): string => (string) (DB::table('users')->where('email', LoginsSample::email($code))->where('is_sample', true)->value('id')
            ?? throw new RuntimeException('PerksSample needs the sample logins: LoginsSample must run first.')), ['ADM', 'APR']);
        $step = DB::table('loyalty_tiers')->where('key', self::STEP)->first(['id', 'is_active']) ?? throw new RuntimeException('PerksSample needs the steps: CatalogueSample must run first.');
        if (! $step->is_active) {
            // The yes counts only in the transaction in which the step goes on.
            DB::transaction(function () use ($tally, $step, $asks, $agrees): void {
                $id = (string) Str::uuid7();
                // A sample login as the one it is for: by that a reset knows the row (2026_12_24_013016).
                DB::insert("INSERT INTO money_approvals (id, kind, subject_id, beneficiary_user_id, amount_taka, reason, payload, payload_hash, requested_by, expires_at)
                    SELECT ?, 'step_terms', t.id, (SELECT id FROM users WHERE email = ?), 0, ?, perks_step_terms('loyalty_tiers', to_jsonb(t)), sha256('sample'), ?, now() + interval '7 days'
                    FROM loyalty_tiers t WHERE t.id = ?", [$id, LoginsSample::email('PAT'), 'নমুনা: পরীক্ষার জন্য চালু করা হয়েছে।', $asks, $step->id]);
                DB::table('money_approvals')->where('id', $id)->update(['status' => 'approved', 'decided_by' => $agrees]);
                DB::table('loyalty_tiers')->where('id', $step->id)->update(['is_active' => true]);
                $tally->add('money_approvals', 1);
            });
        }
        $now = $this->clock->now();
        $this->ensure($tally, 'coupons', ['code' => self::COUPON], ['kind' => 'fixed', 'value_taka' => 50, 'applies_to' => self::textArray(['booking']), 'valid_from' => $now, 'valid_to' => $now->addYear(),
            'max_uses' => 40, 'max_uses_per_user' => 5, 'is_active' => true, 'created_by' => $asks]);
    }

    protected function remove(SampleTally $tally): void
    {
        // Somebody real who used it keeps their discount, so the code stays too, switched off.
        DB::table('coupons')->where('code', self::COUPON)->update(['is_active' => false]);
        $this->delete($tally, 'coupons', static fn (Builder $q) => $q->where('code', self::COUPON)->whereNotExists(static fn (Builder $use) => $use->from('coupon_redemptions')->whereColumn('coupon_id', 'coupons.id')));
    }
}
