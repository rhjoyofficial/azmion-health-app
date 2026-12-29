<?php

declare(strict_types=1);

namespace App\Modules\Booking\Actions\Queue;

use App\Models\User;
use Illuminate\Http\Request;
use LogicException;

/** The whole line for a supervisor of a shift that runs; everybody else gets a 404. */
final class ShowLine
{
    /** @return array<string, mixed> DutyLinePage */
    public function handle(User $user, Request $request): array
    {
        throw new LogicException('WP-12b group G builds this');
    }
}
