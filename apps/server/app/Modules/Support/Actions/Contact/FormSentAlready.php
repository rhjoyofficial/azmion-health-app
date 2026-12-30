<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Contact;

use Illuminate\Contracts\Debug\ShouldntReport;
use RuntimeException;

/** This form of the contact page has been sent, with other words; nothing was written. The website says it with a fresh form. */
final class FormSentAlready extends RuntimeException implements ShouldntReport
{
    /** @param  string  $number  of the message that stands */
    public function __construct(public readonly string $number)
    {
        parent::__construct('contact_sent');
    }
}
