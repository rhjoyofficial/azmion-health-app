<?php

declare(strict_types=1);

namespace App\Modules\Support\Support;

use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use Illuminate\Support\Facades\DB;

/**
 * CMP-<Dhaka year>-<at least 6 digits> for a complaint, MSG-... for a message of the contact page (plan-WP-15 decisions 26 and 32).
 * The count is a database sequence, as for bookings: nobody waits for anybody, and what was rolled back leaves a gap.
 */
final class CaseNumber
{
    public function __construct(private readonly Clock $clock) {}

    public function forComplaint(): string
    {
        return $this->next('CMP', 'complaint_number_seq');
    }

    public function forContactMessage(): string
    {
        return $this->next('MSG', 'contact_number_seq');
    }

    private function next(string $letters, string $sequence): string
    {
        return sprintf('%s-%s-%06d', $letters, DhakaTime::toDhaka($this->clock->now())->format('Y'), (int) DB::scalar('SELECT nextval(?::regclass)', [$sequence]));
    }
}
