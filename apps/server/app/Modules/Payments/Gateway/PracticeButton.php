<?php

declare(strict_types=1);

namespace App\Modules\Payments\Gateway;

/** The buttons of the practice bank page (plan-WP-13 decision 2). */
enum PracticeButton: string
{
    case Paid = 'paid';
    case Failed = 'failed';

    /** Paid now, but the bank tells us only after the time was kept. */
    case Late = 'late';

    /** Two tries under one number, both paid. */
    case Twice = 'twice';

    case Risky = 'risky';

    /** One taka less than we asked for. */
    case WrongAmount = 'wrong_amount';

    /** Paid, but the bank gives no answer when it is asked. */
    case SaysNothing = 'says_nothing';
}
