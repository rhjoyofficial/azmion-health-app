<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Models\User;
use Carbon\CarbonImmutable;

/** An open session as a request works in it: the worker who helps, the proof, and the login of the patient to which everything belongs. */
final readonly class OpenHelp
{
    public function __construct(public User $worker, public Assist $assist, public User $login, public CarbonImmutable $endsAt) {}

    public function personId(): string
    {
        return $this->assist->personId;
    }

    /** The address of this session; every address on its pages begins with it. */
    public function at(string $path = ''): string
    {
        return "/hw/sessions/{$this->assist->sessionId}".($path === '' ? '' : "/{$path}");
    }
}
