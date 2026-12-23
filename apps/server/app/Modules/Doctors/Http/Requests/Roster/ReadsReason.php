<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Requests\Roster;

use Illuminate\Foundation\Http\FormRequest;

/** @mixin FormRequest */
trait ReadsReason
{
    private const array REASON = ['reason' => ['required', 'string', 'max:500']];

    public function reason(): string
    {
        return (string) $this->validated('reason');
    }
}
