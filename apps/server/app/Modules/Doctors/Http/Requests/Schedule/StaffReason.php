<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Requests\Schedule;

use App\Models\User;
use App\Modules\Doctors\Support\CalendarChange;

/** One request for both sides: staff who change the calendar of a doctor say why (plan-WP-11 decision 39), a doctor does not. */
trait StaffReason
{
    /** @return array<string, list<string>> */
    protected function reasonRules(): array
    {
        return $this->isStaff() ? ['reason' => ['required', 'string', 'max:500']] : [];
    }

    public function reason(): ?string
    {
        return $this->isStaff() ? trim((string) $this->input('reason')) : null;
    }

    protected function isStaff(): bool
    {
        $user = $this->user();

        return $user instanceof User && CalendarChange::isStaff($user);
    }
}
