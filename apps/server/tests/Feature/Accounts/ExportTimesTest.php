<?php

declare(strict_types=1);

use App\Modules\Accounts\Support\Sections\SectionPart;

/*
 * summary.html is read by the person: every time in it is the time of the clock in Bangladesh. UTC belongs into data.json only.
 */

it('gives a time to read by the clock of Bangladesh', function (): void {
    expect(SectionPart::time('2027-01-02T03:38:43Z'))->toBe('2027-01-02 09:38')->and(SectionPart::time(null))->toBeNull();
});

it('puts a moment in UTC into no line of any part of the copy', function (): void {
    $wrong = [];
    foreach ([...glob(app_path('Modules/*/DataRights/*.php')) ?: [], ...glob(app_path('Modules/*/Support/Sections/*.php')) ?: []] as $file) {
        foreach (file($file) ?: [] as $number => $line) {
            if (str_contains($line, '->line(') && str_contains($line, 'moment(')) {
                $wrong[] = basename($file).':'.($number + 1);
            }
        }
    }

    expect($wrong)->toBe([]);
});
