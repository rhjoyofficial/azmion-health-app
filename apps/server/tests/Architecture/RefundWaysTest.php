<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

/*
 * A refund that is tried again may have been paid under an earlier number. Whoever moves its money asks the bank first, in one place
 * (AskBeforeItLeaves). A new way out makes this test red: give it the same question, and a line in EarlierNumberTest "every way out".
 * The files are found from this one: an architecture test may run before any Laravel app exists (no app_path()).
 */

/** @return list<string> the files of app/ with these words, by their name */
function filesOfAppWith(string $pattern): array
{
    $names = [];
    foreach (Finder::create()->files()->in(dirname(__DIR__, 2).'/app/Modules')->name('*.php') as $file) {
        if (preg_match($pattern, $file->getContents()) === 1) {
            $names[] = $file->getBasename('.php');
        }
    }
    sort($names);

    return $names;
}

it('knows every way out of a refund that is decided', function (): void {
    // A follower is made by the bank's no, and by the two presses for the wallet. The bank is told by two jobs; the second one carries wallet money.
    expect(filesOfAppWith('/OpenRefund \$[\s\S]*->follow\(/'))->toBe(['RecordRefundAnswer', 'RetryRefund'])
        ->and(filesOfAppWith('/->refund\(\$order\)/'))->toBe(['SendRefund', 'SendWalletPayout'])
        ->and(filesOfAppWith('/SendRefundJob::dispatch/'))->toBe(['DueRefundsJob', 'RetryRefund']);
});

it('asks the bank at each of them', function (): void {
    $source = static fn (string $class): string => (string) file_get_contents(dirname(__DIR__, 2)."/app/Modules/Payments/Actions/Refunds/{$class}.php");
    expect(substr_count($source('RetryRefund'), '$this->ask->orRefuse('))->toBe(3)
        ->and(substr_count($source('SendRefund'), '$this->ask->look('))->toBe(1)
        ->and(filesOfAppWith('/EarlierNumbers \$/'))->toBe(['AskBankAboutRefund', 'AskBeforeItLeaves', 'TellPanel']);
});
