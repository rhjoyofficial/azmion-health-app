<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Core\Ui\HomeAsk;
use App\Core\Ui\HomeLine;
use App\Core\Ui\HomePart;
use App\Modules\Payments\Models\PatientDue;

/** What this person still has to pay, on the home page (PA-15, WP-26): only for whoever may pay it. */
final readonly class DuesHome implements HomePart
{
    public function __construct(private OwnDues $dues) {}

    public function for(HomeAsk $ask): array
    {
        return [self::WAITS => fn (): array => $this->waits($ask)];
    }

    /** @return list<HomeLine> */
    private function waits(HomeAsk $ask): array
    {
        if (! $ask->viewer->can('payments.dues.pay_own') || ! $this->dues->mayPay($ask->viewer, $ask->personId)) {
            return [];
        }
        $open = PatientDue::query()->toBase()->where('person_id', $ask->personId)->where('status', 'open')->selectRaw('count(*) AS many, coalesce(sum(owed_taka), 0) AS taka')->first();

        return $open === null || (int) $open->many === 0 ? [] : [new HomeLine('dues', "/app/people/{$ask->personId}/dues", count: (int) $open->many, taka: (int) $open->taka)];
    }
}
