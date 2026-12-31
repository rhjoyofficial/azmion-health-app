<?php

declare(strict_types=1);

namespace App\Modules\Perks\Support;

use App\Modules\Payments\Support\PaymentProblem;
use Illuminate\Support\Facades\DB;

/**
 * The code itself (plan-WP-14 decision 8): a word of our own, or 8 letters that nobody guesses. It never names a kind of care: a code on a
 * receipt or in a message would tell why somebody went to a doctor.
 */
final class CouponWords
{
    /** What a code of our own looks like. */
    public const string PATTERN = '/^[A-Z0-9]{6,20}$/';

    /** Without 0, O, 1, I and L: read out on the phone, typed from paper. */
    private const string LETTERS = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    private const int LENGTH = 8;

    /** Shorter words of a name ("ent", "and") stand in too many honest codes. */
    private const int WORD = 6;

    public function random(): string
    {
        $code = '';
        for ($i = 0; $i < self::LENGTH; $i++) {
            $code .= self::LETTERS[random_int(0, strlen(self::LETTERS) - 1)];
        }

        return $code;
    }

    /** @throws PaymentProblem coupon_code_care (422) */
    public function own(string $code): string
    {
        $code = mb_strtoupper(trim($code));
        foreach (DB::table('specialities')->select(['name_en', 'slug'])->get() as $speciality) {
            foreach (["{$speciality->name_en}", "{$speciality->slug}"] as $name) {
                $words = preg_split('/[^A-Z0-9]+/', mb_strtoupper($name), flags: PREG_SPLIT_NO_EMPTY) ?: [];
                foreach ([implode('', $words), ...$words] as $word) {
                    if (strlen($word) >= self::WORD && str_contains($code, $word)) {
                        throw new PaymentProblem('coupon_code_care', 422, 'code');
                    }
                }
            }
        }

        return $code;
    }
}
