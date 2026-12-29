<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Checks;

use App\Modules\Prescriptions\Support\DoseWords;
use App\Modules\Prescriptions\Support\RxText;

/** "Really 10 tablets at once?" (plan-WP-17 decision 5): a question against a slip of the finger. It is no check of the dose. */
final class AmountCheck
{
    /** @return list<Finding> */
    public function findings(CheckedCase $case): array
    {
        $findings = [];
        foreach ($case->lines as $line) {
            $dose = $line->dose;
            $most = max((int) $dose->morning, (int) $dose->noon, (int) $dose->night, (int) $dose->amount);
            $limit = $case->askAbove[$dose->unit->value] ?? null;
            if ($limit !== null && $most > $limit * 10) {
                $say = static fn (string $locale): string => RxText::in($locale, 'rx_check.really', ['name' => $line->name, 'amount' => (new DoseWords($locale))->amount($most, $dose->unit)]);
                $findings[] = new Finding("amount:{$most}", 'dose', Level::Tick, $line->id, $say('bn'), $say('en'));
            }
        }

        return $findings;
    }
}
