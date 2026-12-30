<?php

declare(strict_types=1);

namespace App\Modules\Web\Support;

use App\Core\Time\Clock;
use App\Modules\Support\Support\SupportProblem;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

/**
 * The token of the form of the contact page, which has no session (plan-WP-15 decision 32). Sealed in it: the id of the message to come,
 * so a second press is the same message, and when the page was made. Faster than a person can write, or a day old, is refused with a
 * fresh token; the words stay on the page.
 */
final class ContactForm
{
    private const int FASTEST_SECONDS = 2;

    private const int OLDEST_HOURS = 24;

    public function __construct(private readonly Clock $clock) {}

    public function token(): string
    {
        return Crypt::encryptString('contact|'.Str::uuid7($this->clock->now()).'|'.$this->clock->now()->getTimestamp());
    }

    /**
     * @param  string  $trap  a field that people do not see and machines fill in
     * @return string the id of the message
     *
     * @throws SupportProblem
     */
    public function id(string $token, string $trap): string
    {
        try {
            [$what, $id, $made] = [...explode('|', Crypt::decryptString($token)), '', ''];
        } catch (DecryptException) {
            [$what, $id, $made] = ['', '', ''];
        }
        $age = $this->clock->now()->getTimestamp() - (int) $made;
        if ($trap !== '' || $what !== 'contact' || ! Str::isUuid($id) || $age < self::FASTEST_SECONDS || $age > self::OLDEST_HOURS * 3600) {
            throw new SupportProblem('contact_form_old');
        }

        return $id;
    }
}
