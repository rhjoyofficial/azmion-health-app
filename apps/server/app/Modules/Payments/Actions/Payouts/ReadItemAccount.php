<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Payouts;

use App\Core\Audit\AuditLogger;
use App\Models\User;
use App\Modules\Payments\Contracts\DoctorPayees;
use App\Modules\Payments\Contracts\PayoutAccount;
use App\Modules\Payments\Support\PaymentProblem;
use App\Modules\Payments\Support\PayoutRows;
use App\Modules\Payments\Support\TwoPeople;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/** The whole account of one line of a batch, for whoever sends the money now (plan-WP-13 decision 39). One at a time, and each look is written down. */
final readonly class ReadItemAccount
{
    /** Who marks a payout needs the number, and only with the right to read the bank details of a doctor. */
    public const array KEYS = ['payments.payout_items.mark_paid', 'doctors.bank_details.read'];

    public function __construct(private PayoutRows $rows, private DoctorPayees $doctors, private TwoPeople $people, private AuditLogger $audit) {}

    /**
     * @return array{method: string, holder: string, provider: string, branch: string|null, number: string}
     *
     * @throws PaymentProblem own_money, item_moved (409)
     * @throws AuthorizationException
     */
    public function handle(User $by, string $itemId): array
    {
        foreach (self::KEYS as $key) {
            Gate::forUser($by)->authorize($key);
        }

        return DB::transaction(function () use ($by, $itemId): array {
            $item = $this->rows->lockItem($itemId);
            $this->people->assertNotOwn($by, $this->doctors->of([$item->doctor_id])[$item->doctor_id]->userId);
            $account = PayoutAccount::read($item->account_enc);
            if ($account === null || $item->status !== 'pending' || $item->run()->value('status') !== 'approved') {
                throw new PaymentProblem('item_moved');
            }
            $this->audit->audit('payout_item.account_read', $item, after: ['doctor_id' => $item->doctor_id]);

            return $account->facts();
        }, 3);
    }
}
