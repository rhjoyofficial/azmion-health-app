<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Finance;

use App\Core\Http\InvalidListQuery;
use App\Core\Http\ListQuery;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Http\Support\FinanceRows;
use App\Modules\Payments\Models\Payment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/** Every payment, newest first, by cursor. The ids are made in the order of time, so the key of the table is the order of the list. */
final class ListPayments
{
    /**
     * @return array{data: list<array<string, mixed>>, meta: array<string, int|string|bool|null>} the rows are of FinancePaymentRow
     *
     * @throws InvalidListQuery 422
     */
    public function handle(Request $request): array
    {
        $page = ListQuery::from($request)->filters([
            'status' => static fn (Builder $query, string $status) => $query->where('status', PaymentStatus::tryFrom($status)->value ?? throw InvalidListQuery::filter('status', 'Not a state of a payment.')),
            // Our number or the number of the bank, whole: it comes from a patient or out of the panel of the bank.
            'number' => static fn (Builder $query, string $number) => $query->where('tran_id', trim($number))->orWhere('gateway_bank_tran_id', trim($number)),
        ])->defaultSort('-id')->cursor(Payment::query())->through(FinanceRows::payment(...));

        return ['data' => $page->data, 'meta' => $page->meta];
    }
}
