<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Checks;

/**
 * Each allergy of the profile and of today against each content (plan-WP-17 decision 16). What cannot be compared is named: "The app
 * cannot check this", because silence would look like a yes.
 */
final class AllergyCheck
{
    /** @return list<Finding> */
    public function findings(CheckedCase $case): array
    {
        $findings = [];
        foreach ($case->lines as $line) {
            foreach ($line->contents as $content) {
                $words = array_unique(array_map(static fn (AllergyRow $one): string => $one->text,
                    array_filter($case->allergies, static fn (AllergyRow $one): bool => in_array($content->id, $one->contentIds ?? [], true))));
                if ($words !== []) {
                    $findings[] = Finding::say("allergy:{$content->id}", 'allergy', Level::Serious, $line->id, 'allergy', ['content' => $content->name, 'words' => implode(', ', $words)]);
                }
            }
        }
        $unknown = [];
        foreach ($case->allergies as $one) {
            if ($one->contentIds === null) {
                $unknown[$one->text] = true;
            }
        }
        foreach (array_keys($unknown) as $number => $text) {
            $findings[] = Finding::say('allergy_words:'.($number + 1), 'not_checked', Level::Quiet, null, 'allergy_unknown', ['words' => (string) $text]);
        }

        return $findings;
    }
}
