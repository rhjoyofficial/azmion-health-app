<?php

declare(strict_types=1);

use Tests\Architecture\Support\AuditWordsScan;

/*
 * Words about a payer stand in the row of the money, where the deletion of the account finds them (plan-WP-13 decision 48), and never in
 * the audit log, which nothing can take them out of. So an audit line of the money has a reason only in the places below, and each of
 * them is about the office or a doctor's fee. A new one: write the words into a row, or say here why they are about no payer.
 */

const REASONS_ABOUT_NO_PAYER = [
    // A doctor's fee: what the office and the doctor agreed, and why an offer ended.
    'AnswerFeeOffer::accept', 'AnswerFeeOffer::counter', 'AnswerFeeOffer::decline', 'CloseOpenOffer::handle', 'FeeRows::begin', 'ProposeFee::open',
    // How a difference with the bank was settled: only where it belongs to nobody. About a payer it hands over nothing (BankPagesTest).
    'SolveDifference::handle',
    // Why the office stopped the payouts of a doctor.
    'StopPayouts::open',
    // Why a limit of the office was changed; where a payer is named it hands over nothing.
    'TwoPeople::ask',
    'WithdrawFeeOffer::run', 'WithdrawFutureFee::handle', 'WithdrawFutureFee::unlink',
];

/** @return list<string> */
function wp13_paymentFiles(): array
{
    $files = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2).'/app/Modules/Payments', FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() === 'php') {
            $files[] = $file->getPathname();
        }
    }

    return $files;
}

it('hands words to the audit log only where they are about no payer', function (): void {
    expect(AuditWordsScan::withReason(wp13_paymentFiles()))->toBe(REASONS_ABOUT_NO_PAYER);
});

it('sees a reason by name, by place and out of a list, and no other call', function (): void {
    $file = (string) tempnam(sys_get_temp_dir(), 'words');
    file_put_contents($file, <<<'PHP'
        <?php
        class A {
            function byName() { $this->audit->audit('a', $row, reason: $note); }
            function byPlace() { $this->audit->audit('a', $row, [], [], $note); }
            function outOfAList() { $this->audit->audit(...$all); }
            function without() { $this->audit->audit('a', $row, [], ['status' => 'x']); $this->other->write(reason: $note); }
        }
        PHP);
    $name = basename($file, '.php');
    expect(AuditWordsScan::withReason([$file]))->toBe(["{$name}::byName", "{$name}::byPlace", "{$name}::outOfAList"]);
    unlink($file);
});
