<?php

declare(strict_types=1);

namespace App\Modules\Payments\Enums;

/** night_runs.part. A night takes them in the order they stand here. */
enum NightPart: string
{
    /** Paid and not compared with the bank yet, and everything that does not agree with it. */
    case Paid = 'paid';

    /** The unpaid of seven days: the bank may have money we never heard of. */
    case Payments = 'payments';

    /** The refunds on their way: has the money arrived? */
    case Refunds = 'refunds';

    case WalletPayouts = 'wallet_payouts';

    case Sums = 'sums';

    /** The parts that ask the bank, one after the other. WP-13b adds the wallet money on its way to a card here. */
    public const array ASKING = ['paid', 'payments', 'refunds'];

    /** Our own sums. They wait for nobody, so they have a job of their own. */
    public const array OWN_SUMS = ['sums'];

    /** The parts that share `payments.nightly_check_limit`. */
    public const array LIMITED = ['paid', 'payments'];
}
