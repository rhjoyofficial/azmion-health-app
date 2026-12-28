<?php

declare(strict_types=1);

use App\Modules\Payments\Contracts\BankTry;
use App\Modules\Payments\Contracts\GatewayFailed;
use App\Modules\Payments\Gateway\SslCommerzAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\SslCommerzFake as Bank;

uses(RefreshDatabase::class);

/*
 * What SSLCommerz says about one number of ours, read strictly (plan-WP-13 decisions 11 to 13). What cannot be read is "nothing is
 * known", never "nothing was paid" and never a sum of 0.
 */

const SSLC_NUMBER = 'PTESTNUMBER000000000000000001';

beforeEach(function (): void {
    Pay::boot();
    $this->bank = Bank::boot();
    $this->ask = fn (?string $valId = null): array => app(SslCommerzAccount::class)->gateway()->ask(SSLC_NUMBER, $valId);
    $this->short = fn (?string $valId = null): array => array_map(static fn (BankTry $try): array => [$try->state->value, $try->paisa, $try->currency, $try->bankTranId], ($this->ask)($valId));
    $this->why = function (?string $valId = null): string {
        try {
            ($this->ask)($valId);
        } catch (GatewayFailed $e) {
            expect($e->getPrevious())->toBeNull();

            return $e->why;
        }

        return 'an answer';
    };
});

it('reads one paid try: the state, both numbers, paisa, the brand of the card and nothing else of it', function (): void {
    $this->bank->tries[SSLC_NUMBER] = [Bank::paid(SSLC_NUMBER)];
    $try = ($this->ask)()[0];

    expect([$try->state->value, $try->bankTranId, $try->valId, $try->paisa, $try->currency, $try->isRisky, $try->cardBrand, $try->feePaisa, $try->at?->toIso8601ZuluString()])
        ->toBe(['valid', '2701151205001BaNk0000000000', '2701151205001VaLiD0000000000', 50000, 'BDT', false, 'VISA', 1250, '2027-01-15T06:05:00Z']);
    $all = serialize($try);
    foreach ([Bank::CARD, Bank::HOLDER, 'TRUST BANK', 'Brac'] as $secret) {
        expect($all)->not->toContain($secret);
    }
});

it('asks by our number at the fixed address, with the store and nothing else', function (): void {
    ($this->ask)();
    expect($this->bank->calls)->toBe([['kind' => 'ask', 'method' => 'GET', 'host' => Bank::SANDBOX,
        'fields' => ['tran_id' => SSLC_NUMBER, 'format' => 'json', 'store_id' => Bank::STORE, 'store_passwd' => Bank::PASSWORD], 'depth' => 1]]);
});

it('knows a number the bank does not know from a bank that says nothing', function (): void {
    expect(($this->ask)())->toBe([]);
    foreach ([['APIConnect' => 'DONE', 'no_of_trans_found' => '0'], ['APIConnect' => 'DONE', 'no_of_trans_found' => 0, 'element' => ''], ['APIConnect' => 'DONE', 'no_of_trans_found' => 0, 'element' => null]] as $answer) {
        $this->bank->raw['ask'] = [200, json_encode($answer)];
        expect(($this->ask)())->toBe([]);
    }
});

it('reads each word of the bank', function (string $word, string $state): void {
    $this->bank->tries[SSLC_NUMBER] = [Bank::notPaid(SSLC_NUMBER, $word)];
    expect(($this->short)()[0][0])->toBe($state);
})->with([['FAILED', 'failed'], ['CANCELLED', 'cancelled'], ['EXPIRED', 'expired'], ['UNATTEMPTED', 'unattempted'], ['PENDING', 'unattempted']]);

it('counts VALIDATED as paid: it only says that we asked before', function (): void {
    $this->bank->tries[SSLC_NUMBER] = [Bank::paid(SSLC_NUMBER, ['status' => 'VALIDATED'])];
    expect(($this->short)())->toBe([['valid', 50000, 'BDT', '2701151205001BaNk0000000000']]);
});

it('sorts several tries itself, oldest first, whatever order the bank has', function (array $order): void {
    $tries = [
        Bank::notPaid(SSLC_NUMBER, 'FAILED', ['tran_date' => '2027-01-15 12:01:00', 'bank_tran_id' => 'T1']),
        Bank::notPaid(SSLC_NUMBER, 'CANCELLED', ['tran_date' => '2027-01-15 12:03:00', 'bank_tran_id' => 'T2']),
        // The same second: its own number says which came later.
        Bank::notPaid(SSLC_NUMBER, 'PENDING', ['tran_date' => '2027-01-15 12:03:00', 'bank_tran_id' => 'T3']),
    ];
    $this->bank->tries[SSLC_NUMBER] = array_map(static fn (int $i): array => $tries[$i], $order);
    expect(array_column(($this->short)(), 3))->toBe(['T1', 'T2', 'T3'])->and(array_column(($this->short)(), 0))->toBe(['failed', 'cancelled', 'unattempted']);
})->with([[[0, 1, 2]], [[2, 1, 0]], [[1, 2, 0]], [[2, 0, 1]]]);

it('gives both when two tries were paid', function (): void {
    $this->bank->tries[SSLC_NUMBER] = [Bank::paid(SSLC_NUMBER, ['tran_date' => '2027-01-15 12:09:00', 'bank_tran_id' => 'B2', 'val_id' => 'V2']), Bank::paid(SSLC_NUMBER, ['bank_tran_id' => 'B1', 'val_id' => 'V1'])];
    expect(($this->short)())->toBe([['valid', 50000, 'BDT', 'B1'], ['valid', 50000, 'BDT', 'B2']]);
});

it('reads a sum to the paisa and never through a float', function (mixed $amount, int $paisa): void {
    $this->bank->tries[SSLC_NUMBER] = [Bank::paid(SSLC_NUMBER, ['amount' => $amount, 'currency_amount' => $amount])];
    expect(($this->short)()[0][1])->toBe($paisa);
})->with([['500', 50000], ['500.5', 50050], ['500.05', 50005], ['0.29', 29], ['99999999.99', 9999999999], [500, 50000], [500.5, 50050], [1.15, 115]]);

it('says "nothing is known" when a paid try cannot be read', function (array $but, string $why): void {
    $this->bank->tries[SSLC_NUMBER] = [Bank::paid(SSLC_NUMBER, $but)];
    expect(($this->why)())->toBe($why);
    // The same beside a try that can be read: a second money that nobody understands is not passed over.
    $this->bank->tries[SSLC_NUMBER][] = Bank::paid(SSLC_NUMBER, ['bank_tran_id' => 'B9', 'val_id' => 'V9']);
    expect(($this->why)())->toBe($why);
})->with([
    'no sum' => [['amount' => null], 'a paid try without a readable amount'],
    'an empty sum' => [['amount' => ''], 'a paid try without a readable amount'],
    'a word' => [['amount' => 'five'], 'a paid try without a readable amount'],
    'below zero' => [['amount' => '-500.00'], 'a paid try without a readable amount'],
    'a comma' => [['amount' => '1,500.00'], 'a paid try without a readable amount'],
    'a power' => [['amount' => '5e2'], 'a paid try without a readable amount'],
    'three places' => [['amount' => '500.001'], 'a paid try without a readable amount'],
    'a list' => [['amount' => ['500.00']], 'a paid try without a readable amount'],
    'a line end' => [['amount' => "500.00\n"], 'a paid try without a readable amount'],
    'no currency' => [['currency' => null], 'a paid try without a readable currency'],
    'no currency of ours' => [['currency_type' => ''], 'a paid try without a readable currency'],
    'no currency, but a word' => [['currency_type' => 'taka'], 'a paid try without a readable currency'],
    'two sums in taka for one money' => [['currency_amount' => '5.00'], 'a paid try with two amounts'],
    'no number of the bank' => [['bank_tran_id' => ''], 'a paid try without a number of the bank'],
    'a number that is none' => [['bank_tran_id' => "B1' OR 1"], 'a paid try without a number of the bank'],
    'a number of somebody else' => [['tran_id' => 'PSOMEBODYELSE'], 'a try of another number'],
    'no number of ours' => [['tran_id' => null], 'a try of another number'],
]);

it('tells another currency, in whichever field it stands', function (array $but, string $currency): void {
    $this->bank->tries[SSLC_NUMBER] = [Bank::paid(SSLC_NUMBER, $but)];
    expect(($this->short)()[0][2])->toBe($currency);
})->with([[['currency_type' => 'USD', 'currency_amount' => '5.00'], 'USD'], [['currency' => 'EUR'], 'EUR']]);

it('calls a payment safe only when the bank says 0', function (mixed $level, bool $isRisky): void {
    $this->bank->tries[SSLC_NUMBER] = [Bank::paid(SSLC_NUMBER, ['risk_level' => $level])];
    expect(($this->ask)()[0]->isRisky)->toBe($isRisky);
})->with([['0', false], [0, false], ['1', true], [1, true], ['2', true], ['', true], [null, true]]);

it('keeps the brand only when it is one the bank names', function (mixed $brand, ?string $kept): void {
    $this->bank->tries[SSLC_NUMBER] = [Bank::paid(SSLC_NUMBER, ['card_brand' => $brand])];
    expect(($this->ask)()[0]->cardBrand)->toBe($kept);
})->with([['MOBILE BANKING', 'MOBILE BANKING'], ['visa', 'VISA'], ['4111111111111111', null], ['ABDUL KARIM', null], [null, null]]);

it('does not know the last word when an unpaid try has no time, or a word is new', function (): void {
    $this->bank->tries[SSLC_NUMBER] = [Bank::notPaid(SSLC_NUMBER, 'FAILED', ['tran_date' => 'yesterday'])];
    expect(($this->short)()[0][0])->toBe('failed');
    $this->bank->tries[SSLC_NUMBER][] = Bank::notPaid(SSLC_NUMBER, 'PENDING');
    expect(($this->why)())->toBe('tries without a time');
    $this->bank->tries[SSLC_NUMBER] = [Bank::notPaid(SSLC_NUMBER, 'SOMETHING_NEW')];
    expect(($this->why)())->toBe('a try with a new word');
    // Money that is there counts all the same.
    $this->bank->tries[SSLC_NUMBER][] = Bank::paid(SSLC_NUMBER);
    expect(($this->short)())->toBe([['valid', 50000, 'BDT', '2701151205001BaNk0000000000']]);
});

it('does not say "not paid" from a list that is not whole', function (): void {
    $this->bank->raw['ask'] = [200, json_encode(['APIConnect' => 'DONE', 'no_of_trans_found' => 2, 'element' => [Bank::notPaid(SSLC_NUMBER)]])];
    expect(($this->why)())->toBe('a list that is not whole');
    $this->bank->raw['ask'] = [200, json_encode(['APIConnect' => 'DONE', 'no_of_trans_found' => 2, 'element' => [Bank::paid(SSLC_NUMBER)]])];
    expect(($this->short)())->toHaveCount(1);
});

it('says "nothing is known" for every answer that is none', function (int $status, string $body, string $why): void {
    $this->bank->raw['ask'] = [$status, $body, ['Location' => 'https://elsewhere.test/']];
    expect(($this->why)())->toBe($why)->and($this->bank->calls)->toHaveCount(1);
})->with([
    'an error of its server' => [500, '{"APIConnect":"DONE","no_of_trans_found":0}', 'an answer 500'],
    'sent on' => [302, '', 'an answer 302'],
    'refused' => [403, 'Forbidden', 'an answer 403'],
    'nothing in it' => [200, '', 'an answer that is no JSON'],
    'a page' => [200, '<html>Maintenance</html>', 'an answer that is no JSON'],
    'half of it' => [200, '{"APIConnect":"DONE","no_of_trans_fou', 'an answer that is no JSON'],
    'a word' => [200, '"DONE"', 'an answer that is no JSON'],
    'broken letters' => [200, "{\"APIConnect\":\"\xB1\x31\"}", 'an answer that is no JSON'],
    'a wrong password' => [200, '{"APIConnect":"FAILED"}', 'the store was not let in'],
    'a store that is off' => [200, '{"APIConnect":"INACTIVE"}', 'the store was not let in'],
    'a question it did not take' => [200, '{"APIConnect":"INVALID_REQUEST"}', 'the store was not let in'],
    'no word about the store' => [200, '{"no_of_trans_found":0,"element":[]}', 'the store was not let in'],
    'no count' => [200, '{"APIConnect":"DONE"}', 'a list that is not whole'],
    'elements that are none' => [200, '{"APIConnect":"DONE","no_of_trans_found":1,"element":["VALID"]}', 'a list that is not whole'],
    'far too long' => [200, '{"APIConnect":"DONE","x":"'.str_repeat('a', 1_100_000).'"}', 'an answer that is too long'],
]);

it('says "nothing is known" when nobody answers', function (): void {
    $this->bank->silent = ['ask'];
    expect(($this->why)())->toBe('no answer');
});

describe('with the id of a validation', function (): void {
    it('asks for it too, and one money stays one', function (): void {
        $paid = Bank::paid(SSLC_NUMBER);
        $this->bank->validations['V1'] = [...$paid, 'val_id' => 'V1', 'APIConnect' => 'DONE'];
        $this->bank->tries[SSLC_NUMBER] = [$paid];
        expect(($this->short)('V1'))->toBe([['valid', 50000, 'BDT', '2701151205001BaNk0000000000']])
            ->and($this->bank->kinds())->toBe(['validation', 'ask'])
            ->and($this->bank->calls[0]['fields'])->toBe(['val_id' => 'V1', 'format' => 'json', 'store_id' => Bank::STORE, 'store_passwd' => Bank::PASSWORD]);
    });

    it('takes money that only one of the two answers knows', function (): void {
        $this->bank->validations['V1'] = [...Bank::paid(SSLC_NUMBER, ['bank_tran_id' => 'B1', 'val_id' => 'V1']), 'APIConnect' => 'DONE'];
        $this->bank->tries[SSLC_NUMBER] = [Bank::notPaid(SSLC_NUMBER)];
        expect(array_column(($this->short)('V1'), 0))->toBe(['failed', 'valid']);
        $this->bank->silent = ['ask'];
        expect(array_column(($this->short)('V1'), 3))->toBe(['B1']);
        $this->bank->silent = ['validation'];
        $this->bank->tries[SSLC_NUMBER] = [Bank::paid(SSLC_NUMBER, ['bank_tran_id' => 'B2'])];
        expect(array_column(($this->short)('V1'), 3))->toBe(['B2']);
    });

    it('does not say "not paid" while the validation is not answered', function (): void {
        $this->bank->silent = ['validation'];
        $this->bank->tries[SSLC_NUMBER] = [Bank::notPaid(SSLC_NUMBER)];
        expect(($this->why)('V1'))->toBe('no answer');
    });

    it('passes over an id that is wrong or belongs to another payment', function (): void {
        $this->bank->validations['V9'] = [...Bank::paid('PSOMEBODYELSE'), 'APIConnect' => 'DONE'];
        $this->bank->tries[SSLC_NUMBER] = [Bank::notPaid(SSLC_NUMBER)];
        expect(array_column(($this->short)('V9'), 0))->toBe(['failed'])->and(array_column(($this->short)('V-unknown'), 0))->toBe(['failed']);
    });
});
