<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Checks;

/**
 * Never by telemedicine (plan-WP-17 decision 10): a list in the database that wins over every rule. A line whose contents nobody knows
 * stops too. The signing trigger holds the same, should this ever be left out.
 */
final class NeverRemoteCheck
{
    /** @return list<Finding> */
    public function findings(CheckedCase $case): array
    {
        $findings = [];
        foreach ($case->lines as $line) {
            if ($line->contents === []) {
                $findings[] = Finding::say('contents', 'not_checked', Level::Stop, $line->id, 'no_contents', ['name' => $line->name]);
            }
            foreach ($line->contents as $content) {
                if ($content->neverRemote) {
                    $findings[] = Finding::say("never:{$content->id}", 'rule', Level::Stop, $line->id, 'never', ['content' => $content->name], sayDoNotStop: true);
                }
            }
            if (! $line->onList) {
                $findings[] = Finding::say('left_list', 'not_checked', Level::Quiet, $line->id, 'left_list', ['name' => $line->name]);
            }
        }

        return $findings;
    }
}
