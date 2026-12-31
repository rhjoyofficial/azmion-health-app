<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Payouts;

use App\Core\Audit\AuditLogger;
use App\Core\Sheets\SheetFolder;
use App\Core\Sheets\SheetWriter;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Payments\Contracts\DoctorPayees;
use App\Modules\Payments\Contracts\PayoutAccount;
use App\Modules\Payments\Models\PayoutItem;
use App\Modules\Payments\Models\PayoutRun;
use App\Modules\Payments\Support\PaymentProblem;
use App\Modules\Payments\Support\TwoPeople;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use RuntimeException;

/**
 * The approved batch as a table for the bank (plan-WP-24 decision 14): the lines that are still to be paid, with the whole account numbers. It goes
 * straight to whoever asked and is kept nowhere. No bank has given us a form of its own yet.
 */
final readonly class BankList
{
    private const array HEADS = ['line', 'holder', 'way', 'provider', 'branch', 'number', 'amount', 'reference'];

    public function __construct(private DoctorPayees $doctors, private TwoPeople $people, private AuditLogger $audit, private SheetFolder $folders) {}

    /**
     * @param  key-of<SheetWriter::MIME>  $format
     * @return array{name: string, mime: string, content: string} the content in base64
     *
     * @throws PaymentProblem own_money, item_moved (409)
     * @throws AuthorizationException
     */
    public function handle(User $by, string $runId, string $format): array
    {
        foreach (ReadItemAccount::KEYS as $key) {
            Gate::forUser($by)->authorize($key);
        }
        $this->folders->sweep();

        return DB::transaction(function () use ($by, $runId, $format): array {
            $run = PayoutRun::query()->lockForUpdate()->findOrFail($runId);
            $rows = $run->status === 'approved' ? $this->rows($by, $run) : [];
            if ($rows === []) {
                throw new PaymentProblem('item_moved');
            }
            $this->audit->audit('payout_run.bank_list', $run, after: ['kind' => $format, 'items_count' => count($rows)]);

            return ['name' => "bank-list-{$run->scheduled_for->toDateString()}.{$format}", 'mime' => SheetWriter::MIME[$format], 'content' => base64_encode($this->written($rows, $format))];
        }, 3);
    }

    /** @return list<list<int|string|null>> */
    private function rows(User $by, PayoutRun $run): array
    {
        $items = PayoutItem::query()->where('payout_run_id', $run->id)->orderBy('id')->get()->values();
        $payees = $this->doctors->of(array_values(array_unique(array_map(strval(...), $items->pluck('doctor_id')->all()))));
        foreach ($payees as $payee) {
            $this->people->assertNotOwn($by, $payee->userId);
        }
        // The same line keeps its reference when others of the batch are paid.
        $batch = $run->scheduled_for->format('Ymd').'-'.strtoupper(substr($run->id, -4));
        $rows = [];
        foreach ($items as $place => $item) {
            if ($item->status !== 'pending') {
                continue;
            }
            $account = PayoutAccount::read($item->account_enc) ?? throw new PaymentProblem('item_moved');
            $rows[] = [count($rows) + 1, $account->holder, Words::get("money_office.bank_list.{$account->method}"), $account->method === PayoutAccount::MFS ? Words::get("money_office.account.{$account->provider}") : $account->provider, $account->branch, $account->number,
                $item->amount_taka, $batch.'-'.($place + 1)];
        }

        return $rows;
    }

    /**
     * A CSV is written in memory alone. The parts of an XLSX need a folder, gone again before the answer leaves.
     *
     * @param  list<list<int|string|null>>  $rows
     */
    private function written(array $rows, string $format): string
    {
        return $format === 'csv' ? self::table($rows, $format) : $this->folders->during('bank-list', static fn (string $folder): string => self::table($rows, $format, $folder));
    }

    /** @param  list<list<int|string|null>>  $rows */
    private static function table(array $rows, string $format, ?string $folder = null): string
    {
        $memory = fopen('php://memory', 'w+b') ?: throw new RuntimeException('no memory for the list');
        $sheet = SheetWriter::open($memory, $format, $folder);
        $sheet->row(array_map(static fn (string $head): string => Words::get("money_office.bank_list.{$head}"), self::HEADS));
        array_map($sheet->row(...), $rows);
        $sheet->row([Words::get('money_office.bank_list.sum'), null, null, null, null, null, (int) array_sum(array_column($rows, 6)), null]);
        $sheet->close();

        return stream_get_contents($memory, offset: 0) ?: throw new RuntimeException('the list is empty');
    }
}
