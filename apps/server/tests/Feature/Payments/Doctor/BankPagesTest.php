<?php

declare(strict_types=1);

use App\Core\Ledger\EntryKind;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Payments\Enums\DifferenceKind;
use App\Modules\Payments\Http\Support\BankPages;
use App\Modules\Payments\Models\MoneyDifference;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Models\SettlementImport;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\DoctorMoneyPagesContract;
use Tests\Support\IndexPlan;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\PeopleFixtures;
use Tests\Support\RefundFixtures as Back;
use Tests\Support\SheetFixtures as Sheets;

/* The pages about the bank's files, the differences and the books (plan-WP-13, "Routes", decisions 41 and 43), each as a real request. */

const BANK13_NOTE = 'The bank paid it by hand on Monday.';

beforeEach(function (): void {
    $this->clock = Pay::boot();
    Queue::fake();
    $this->ann = OfficeFixtures::office(['FIN'], 'Ann Office');
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->payment = Pay::paid($this->user, Pay::booked($this->user, $this->person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-17 09:00'))->id);
    $this->page = function (string $url, string $component, ?User $by = null): array {
        app()->forgetScopedInstances();
        Back::signIn($by ?? $this->ann);
        $page = json_decode((string) json_encode(OfficeFixtures::visit($url)->assertOk()->viewData('page')), true);
        expect($page['component'])->toBe($component)->and(DoctorMoneyPagesContract::mismatches($component, $page['props']))->toBe([]);

        return $page['props'];
    };
    $this->files = fn (): array => ($this->page)('/admin/money/bank-files', 'admin/money/bank-files');
    $this->differences = fn (string $query = '', ?User $by = null): array => ($this->page)("/admin/money/differences{$query}", 'admin/money/differences', $by)['differences']['data'];
    $this->ledger = fn (string $query = ''): array => ($this->page)("/admin/money/ledger{$query}", 'admin/money/ledger');
    $this->send = function (array $change = [], bool $stepUp = true) {
        app()->forgetScopedInstances();
        Back::signIn($this->ann, stepUp: $stepUp);
        $file = new UploadedFile(Sheets::csv([['Tran ID', 'Amount', 'Fee'], [$this->payment->tran_id, '500', '9.25']]), 'january.csv', null, null, true);

        return Back::write('/admin/money/bank-files', ['file' => $file, 'from' => '2027-01-15', 'to' => '2027-01-15', 'paid' => '490.75', 'number' => 'Tran ID', 'amount' => 'Amount', 'fee' => 'Fee', 'day' => '', ...$change], '/admin/money/bank-files');
    };
});

describe('the files', function (): void {
    it('takes one, shows it, and has its headings ready for the next', function (): void {
        expect(($this->files)())->toMatchArray(['headings' => ['number' => '', 'amount' => '', 'fee' => '', 'day' => ''], 'today' => '2027-01-15', 'gateway' => 'practice']);
        ($this->send)()->assertStatus(303)->assertSessionHasNoErrors();
        $page = ($this->files)();

        expect($page['files']['data'][0])->toMatchArray(['from' => '2027-01-15', 'to' => '2027-01-15', 'importedBy' => 'Ann Office', 'rowCount' => 1, 'matchedCount' => 1, 'openCount' => 0, 'netPaisa' => 49_075, 'roundedPaisa' => 25])
            ->and($page['headings'])->toBe(['number' => 'Tran ID', 'amount' => 'Amount', 'fee' => 'Fee', 'day' => '']);
    });

    it('asks for the PIN first: it writes to the books', function (): void {
        ($this->send)(stepUp: false)->assertSessionHas('auth_problem.code', 'step_up_required');

        expect(SettlementImport::query()->exists())->toBeFalse()->and(DB::table('files')->where('object_key', 'like', 'bank-files/%')->exists())->toBeFalse();
    });

    it('keeps the file itself where nobody can read it without us', function (): void {
        ($this->send)();
        $file = DB::table('files')->where('id', SettlementImport::query()->sole()->file_id)->first(['bucket', 'encryption', 'object_key', 'uploaded_by']);

        expect($file->bucket)->toBe('clinical-docs')->and($file->encryption)->toBe('envelope')->and($file->object_key)->toStartWith('bank-files/')->and($file->uploaded_by)->toBe($this->ann->id);
    });

    it('says what is wrong at its own field', function (array $change, string $field): void {
        $answer = ($this->send)($change)->assertRedirect();

        expect(array_keys(PeopleFixtures::errors($answer)))->toBe([$field])->and(SettlementImport::query()->exists())->toBeFalse();
    })->with([
        'no file' => [['file' => null], 'file'],
        'a day to come' => [['to' => '2027-01-16'], 'to'],
        'the last day before the first' => [['from' => '2027-01-15', 'to' => '2027-01-14'], 'to'],
        'no sum' => [['paid' => 'much'], 'paid'],
        'another sum than the file' => [['paid' => '490.74'], 'paid'],
        'a heading that is not there' => [['number' => 'Reference'], 'file'],
        'one heading for two things' => [['fee' => 'Amount'], 'fee'],
    ]);

    it('reads the sum in Bangla digits too', function (): void {
        ($this->send)(['paid' => '৪৯০.৭৫'])->assertSessionHasNoErrors();
        expect(SettlementImport::query()->sole()->net_paisa)->toBe(49_075);
    });
});

describe('the differences', function (): void {
    it('shows the open ones, the oldest first, and the red ones as red', function (): void {
        $new = MoneyDifference::factory()->create(['payment_id' => $this->payment->id]);
        $old = MoneyDifference::factory()->create(['kind' => 'ours_only', 'payment_id' => $this->payment->id, 'found_at' => $this->clock->now()->subDays(3)]);
        MoneyDifference::factory()->create(['status' => 'gone', 'solved_at' => $this->clock->now()]);
        $rows = ($this->differences)();

        expect(array_column($rows, 'id'))->toBe([$old->id, $new->id])->and(array_column($rows, 'isRed'))->toBe([true, false])
            ->and($rows[1])->toMatchArray(['kind' => 'amount', 'expectedPaisa' => 50_000, 'foundPaisa' => 1_000, 'number' => $this->payment->tran_id, 'paymentUrl' => "/admin/money/payments/{$this->payment->id}", 'solveUrl' => "/admin/money/differences/{$new->id}/solve", 'whyNot' => null])
            ->and(array_column(($this->differences)('?filter[kind]=amount'), 'id'))->toBe([$new->id])
            ->and(array_column(($this->differences)('?filter[status]=closed'), 'status'))->toBe(['gone']);
    });

    it('ends one with a sentence, which is not shown again with the same numbers', function (): void {
        $one = MoneyDifference::factory()->create(['payment_id' => $this->payment->id]);
        Back::signIn($this->ann, stepUp: false);
        Back::write("/admin/money/differences/{$one->id}/solve", ['note' => BANK13_NOTE])->assertSessionHas('auth_problem.code', 'step_up_required');

        Back::signIn($this->ann);
        Back::write("/admin/money/differences/{$one->id}/solve", ['note' => BANK13_NOTE])->assertStatus(303)->assertSessionHasNoErrors();

        expect(($this->differences)())->toBe([])->and(($this->differences)('?filter[status]=closed')[0])->toMatchArray(['status' => 'solved', 'solvedBy' => 'Ann Office', 'note' => BANK13_NOTE, 'solveUrl' => null]);
        Back::signIn($this->ann);
        $answer = Back::write("/admin/money/differences/{$one->id}/solve", ['note' => BANK13_NOTE]);
        expect(PeopleFixtures::errors($answer)['form'])->toBe(Words::get('payment_errors.difference_closed'));
    });

    it('writes the sentence nowhere but in the row', function (): void {
        $one = MoneyDifference::factory()->create(['payment_id' => $this->payment->id]);
        Back::signIn($this->ann);
        Back::write("/admin/money/differences/{$one->id}/solve", ['note' => BANK13_NOTE]);

        expect(Back::written())->not->toContain(BANK13_NOTE);
    });

    it('keeps the sentence in the audit trail when the difference belongs to nobody', function (): void {
        $one = MoneyDifference::factory()->create(['kind' => 'ledger', 'payment_id' => null, 'ledger_account_id' => DB::table('ledger_accounts')->where('code', '1100-gateway-clearing')->value('id')]);
        Back::signIn($this->ann);
        Back::write("/admin/money/differences/{$one->id}/solve", ['note' => BANK13_NOTE])->assertSessionHasNoErrors();

        expect(DB::table('audit_logs')->where('action', 'money_difference.solved')->sole()->reason)->toBe(BANK13_NOTE);
    });

    it('has no button for the own side, and the server refuses it too', function (): void {
        $one = MoneyDifference::factory()->create(['payment_id' => $this->payment->id]);
        Pay::samePhone($this->ann, $this->user);
        expect(($this->differences)()[0])->toMatchArray(['solveUrl' => null, 'whyNot' => 'own_side']);
        $answer = Back::write("/admin/money/differences/{$one->id}/solve", ['note' => BANK13_NOTE]);

        expect(PeopleFixtures::errors($answer)['form'])->toBe(Words::get('payment_errors.own_money'))->and($one->refresh()->status)->toBe('open');
    });

    it('sends a refund that nobody can say anything about to its own page', function (): void {
        $one = MoneyDifference::factory()->create(['kind' => 'refund_unknown', 'payment_id' => null, 'refund_id' => Refund::factory()->create()->id]);
        expect(($this->differences)()[0])->toMatchArray(['solveUrl' => null, 'whyNot' => 'on_refunds']);
        $answer = Back::write("/admin/money/differences/{$one->id}/solve", ['note' => BANK13_NOTE]);

        expect(PeopleFixtures::errors($answer)['form'])->toBe(Words::get('payment_errors.difference_is_refund'));
    });

    it('has words for every kind, in both languages', function (string $locale): void {
        foreach (DifferenceKind::cases() as $kind) {
            foreach (['title', 'what', 'next'] as $part) {
                expect(trans()->hasForLocale("money_office.difference.{$kind->value}.{$part}", $locale))->toBeTrue("{$kind->value}.{$part}");
            }
        }
    })->with(['bn', 'en']);
});

describe('the books', function (): void {
    it('shows one account, the newest line first, and its balance', function (): void {
        $page = ($this->ledger)('?filter[account]=1100-gateway-clearing');

        expect($page)->toMatchArray(['account' => '1100-gateway-clearing', 'balanceTaka' => 500])
            ->and($page['lines']['data'])->toHaveCount(1)->and($page['lines']['data'][0])->toMatchArray(['kind' => 'checkout_settled', 'debitTaka' => 500, 'creditTaka' => 0]);
    });

    it('goes by days of Dhaka, both ends included', function (string $from, string $to, int $count): void {
        expect(($this->ledger)("?filter[account]=1100-gateway-clearing&filter[from]={$from}&filter[to]={$to}")['lines']['data'])->toHaveCount($count);
    })->with([['2027-01-15', '2027-01-15', 1], ['2027-01-16', '2027-01-31', 0], ['2027-01-01', '2027-01-14', 0]]);

    it('shows no account of a patient or a doctor', function (): void {
        expect(array_filter(BankPages::companyAccounts(), static fn (string $code): bool => str_contains($code, 'wallet') || str_contains($code, 'doctor') || str_starts_with($code, 'T')))->toBe([]);
        Back::signIn($this->ann);
        foreach (['2200-patient-wallet', '2110-doctor-payable-available', 'nothing'] as $code) {
            expect(OfficeFixtures::visit("/admin/money/ledger?filter[account]={$code}", ['Accept' => 'application/json'])->status())->toBe(422);
        }
        expect(OfficeFixtures::visit('/admin/money/ledger?filter[from]=2027-02-31', ['Accept' => 'application/json'])->status())->toBe(422);
    });

    it('has a name for every account and every kind of entry, in both languages', function (string $locale): void {
        foreach (BankPages::companyAccounts() as $code) {
            expect(trans()->hasForLocale('money_office.account_name.'.str_replace('-', '_', $code), $locale))->toBeTrue($code);
        }
        foreach (EntryKind::cases() as $kind) {
            expect(trans()->hasForLocale("money_office.entry.{$kind->value}", $locale))->toBeTrue($kind->value);
        }
    })->with(['bn', 'en']);

    it('reads its list by the index', function (): void {
        DB::enableQueryLog();
        ($this->ledger)('?filter[account]=1000-bank');
        $asked = array_values(array_filter(DB::getQueryLog(), static fn (array $one): bool => str_contains($one['query'], 'from "journal_lines"')));
        expect($asked)->toHaveCount(1)->and(IndexPlan::of($asked[0]['query'], $asked[0]['bindings']))->toContain('journal_lines_account_newest_index');
    });
});

it('is shut for the office and open to finance and to the admin', function (): void {
    [$desk, $admin] = [OfficeFixtures::office(['OPS'], 'Cem Office'), OfficeFixtures::office(['ADM'], 'Ada Admin')];
    foreach (['bank-files', 'differences', 'ledger'] as $page) {
        Back::signIn($desk);
        expect(OfficeFixtures::visit("/admin/money/{$page}")->status())->toBeIn([403, 404]);
        Back::signIn($admin);
        expect(OfficeFixtures::visit("/admin/money/{$page}")->status())->toBe(200, $page);
    }
    Back::signIn($this->ann);
    expect(Back::write('/admin/money/differences/'.Str::uuid7().'/solve', ['note' => BANK13_NOTE])->status())->toBe(404);
});

it('leads from the first page of finance to the list', function (): void {
    Back::signIn($this->ann);
    $page = json_decode((string) json_encode(OfficeFixtures::visit('/admin/money')->assertOk()->viewData('page')), true);

    expect($page['props']['urls']['differences'])->toBe('/admin/money/differences');
});
