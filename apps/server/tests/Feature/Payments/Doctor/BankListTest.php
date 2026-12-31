<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Payments\Actions\Payouts\PayItem;
use App\Modules\Payments\Models\PayoutRun;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Reader\XLSX\Reader;
use Tests\Support\DoctorMoneyFixtures as Earn;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\RefundFixtures as Back;

/*
 * The list for the bank (plan-WP-24 decision 14): the lines of an approved batch that are still to be paid, with the whole account numbers.
 * Only for whoever pays, after the PIN; it is sent straight, stands in no folder of ours, and each time is written down.
 */

beforeEach(function (): void {
    $this->withoutVite();
    Pay::boot();
    Queue::fake();
    [$this->ann, $this->ben, $this->admin] = [OfficeFixtures::office(['FIN'], 'Ann Office'), OfficeFixtures::office(['FIN'], 'Ben Office'), OfficeFixtures::office(['ADM'], 'Ada Admin')];
    $this->item = Earn::sent($this->ann, $this->ben, Earn::approved($this->ann, Earn::doctor(3000), 2000));
    $this->url = "/admin/money/batches/{$this->item->payout_run_id}/bank-list";
    $this->ask = function (string $format = 'csv', ?User $by = null, bool $stepUp = true): TestResponse {
        app()->forgetScopedInstances();
        Back::signIn($by ?? $this->ann, stepUp: $stepUp);

        return $this->postJson("{$this->url}/{$format}");
    };
    $this->looks = fn (): array => DB::table('audit_logs')->where('action', 'payout_run.bank_list')->orderBy('id')->get(['reason', 'after'])
        ->map(static fn (object $row): array => [$row->reason, json_decode($row->after, true)])->all();
});

it('gives every line that is still to be paid, and the sum', function (): void {
    $answer = ($this->ask)()->assertOk();
    $text = (string) base64_decode((string) $answer->json('content'), true);
    $lines = array_map(static fn (string $line): array => str_getcsv($line, escape: ''), array_values(array_filter(explode("\n", substr($text, 3)))));

    expect($answer->json('name'))->toBe('bank-list-2027-01-18.csv')->and($answer->json('mime'))->toBe('text/csv')
        ->and((string) $answer->headers->get('Cache-Control'))->toContain('no-store')
        ->and($lines)->toHaveCount(3)
        ->and(array_slice($lines[1], 0, 7))->toBe(['1', 'Dr Test', 'Bank', 'City Bank', 'Dhanmondi', Earn::NUMBER, '2000'])
        ->and($lines[1][7])->toMatch('/^20270118-[0-9A-F]{4}-1$/')
        ->and([$lines[2][0], $lines[2][6]])->toBe(['Sum', '2000']);
});

it('writes an account number as text, so no zero in front of it is lost', function (): void {
    $path = (string) tempnam(sys_get_temp_dir(), 'w24');
    file_put_contents($path, base64_decode((string) ($this->ask)('xlsx')->assertOk()->json('content'), true));
    $reader = new Reader;
    $reader->open($path);
    $rows = [];
    foreach ($reader->getSheetIterator() as $sheet) {
        foreach ($sheet->getRowIterator() as $row) {
            $rows[] = array_values($row->cells);
        }
    }
    $reader->close();
    unlink($path);

    expect($rows[1][5])->toBeInstanceOf(Cell\StringCell::class)->and($rows[1][5]->getValue())->toBe(Earn::NUMBER)
        ->and($rows[1][6])->toBeInstanceOf(Cell\NumericCell::class);
});

it('is only for whoever pays, after the PIN, and never for money of the own side', function (): void {
    expect(($this->ask)(stepUp: false)->json('code'))->toBe('step_up_required')
        ->and(($this->ask)(by: $this->admin)->status())->toBeIn([403, 404])
        ->and(($this->ask)(by: OfficeFixtures::office(['OPS']))->status())->toBeIn([403, 404])
        ->and(($this->looks)())->toBe([]);

    Pay::samePhone($this->ann, Earn::login($this->item->doctor_id));
    expect(($this->ask)()->assertStatus(409)->json('code'))->toBe('own_money')->and(($this->looks)())->toBe([]);
});

it('writes down each time with the batch and the number of lines, and leaves the numbers nowhere', function (): void {
    ($this->ask)()->assertOk();
    ($this->ask)('xlsx')->assertOk();

    expect(($this->looks)())->toBe([['csv', ['items_count' => 1]], ['xlsx', ['items_count' => 1]]])
        ->and(Back::written())->not->toContain(Earn::NUMBER)
        ->and(glob(storage_path('framework/cache/bank-list-*')))->toBe([]);
});

it('stands only behind an approved batch, and holds nothing that was paid', function (): void {
    $draft = Earn::batch($this->ann, Earn::approved($this->ben, Earn::doctor(3000), 2000));
    $this->url = "/admin/money/batches/{$draft->id}/bank-list";
    expect(($this->ask)()->assertStatus(409)->json('code'))->toBe('item_moved');

    $this->url = "/admin/money/batches/{$this->item->payout_run_id}/bank-list";
    ($this->ask)('ods')->assertNotFound();
    DB::transaction(fn () => app(PayItem::class)->handle($this->ann, $this->item->id, 'BANK-1'));
    expect(($this->ask)()->assertStatus(409)->json('code'))->toBe('item_moved');
});

it('offers the button to those who get the list', function (): void {
    $url = function (User $by): ?string {
        app()->forgetScopedInstances();
        Back::signIn($by);

        return json_decode((string) json_encode(OfficeFixtures::visit("/admin/money/batches/{$this->item->payout_run_id}")->assertOk()->viewData('page')), true)['props']['bankListUrl'];
    };

    expect($url($this->ann))->toBe($this->url)->and($url($this->admin))->toBeNull()->and(PayoutRun::query()->count())->toBe(1);
});
