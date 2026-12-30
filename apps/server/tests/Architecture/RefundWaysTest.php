<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

/*
 * A refund that is tried again may have been paid under an earlier number. Whoever moves its money asks the bank first, in one place
 * (AskBeforeItLeaves). A new way out makes this test red: give it the same question, and a line in EarlierNumberTest "every way out".
 */

/** @return list<string> the files of app/ with these words, by their name */
function filesOfAppWith(string $pattern): array
{
    $names = [];
    foreach (Finder::create()->files()->in(app_path('Modules'))->name('*.php') as $file) {
        if (preg_match($pattern, $file->getContents()) === 1) {
            $names[] = $file->getBasename('.php');
        }
    }
    sort($names);

    return $names;
}

it('knows every way out of a refund that is decided', function (): void {
    // A follower is made by the bank's no, and by the three presses. The bank is told by two jobs; the second one carries wallet money.
    expect(filesOfAppWith('/refunds->follow\(/'))->toBe(['RecordRefundAnswer', 'RetryRefund'])
        ->and(filesOfAppWith('/OpenRefund \$/'))->toBe(['DecideHeldPayment', 'RecordRefundAnswer', 'RetryRefund'])
        ->and(filesOfAppWith('/->refund\(\$order\)/'))->toBe(['SendRefund', 'SendWalletPayout'])
        ->and(filesOfAppWith('/SendRefundJob::dispatch/'))->toBe(['DueRefundsJob', 'RetryRefund']);
});

it('asks the bank at each of them', function (): void {
    $source = static fn (string $class): string => (string) file_get_contents(app_path("Modules/Payments/Actions/Refunds/{$class}.php"));
    expect(substr_count($source('RetryRefund'), '$this->ask->orRefuse('))->toBe(3)
        ->and(substr_count($source('SendRefund'), '$this->ask->look('))->toBe(1)
        ->and(filesOfAppWith('/EarlierNumbers \$/'))->toBe(['AskBankAboutRefund', 'AskBeforeItLeaves', 'TellPanel']);
});
