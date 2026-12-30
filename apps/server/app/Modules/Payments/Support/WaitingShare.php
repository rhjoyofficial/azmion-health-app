<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Payments\Actions\Approvals\PartnerShare;
use App\Modules\Payments\Http\Support\MoneyAddress;
use App\Modules\Payments\Models\MoneyApproval;

/** The question about the share of one partner that waits for its second person, for the page of that partner. */
final readonly class WaitingShare
{
    public function __construct(private PartnerShare $shares, private TwoPeople $people, private Clock $clock) {}

    /** @return array{isOwnSide: bool, waiting: array<string, mixed>|null} */
    public function of(User $viewer, string $partnerId): array
    {
        $isOwn = $this->shares->ownSide($viewer, [$partnerId])[$partnerId];
        $row = MoneyApproval::query()->where('kind', PartnerShare::KIND)->where('subject_id', $partnerId)->where('status', 'pending')
            ->where('expires_at', '>', $this->clock->now())->first();
        if ($row === null) {
            return ['isOwnSide' => $isOwn, 'waiting' => null];
        }
        $whyNot = match (true) {
            $isOwn => 'own_side',
            $this->people->isSamePerson($row->requested_by, $viewer->id) => 'asked_yourself',
            default => null,
        };

        return ['isOwnSide' => $isOwn, 'waiting' => [
            'shareBp' => $row->payload['bp'] ?? null,
            'askedBy' => StaffNames::of([$row->requested_by])[$row->requested_by] ?? null,
            'note' => $row->reason,
            'askedAt' => $row->created_at->toIso8601ZuluString(),
            'endsAt' => $row->expires_at->toIso8601ZuluString(),
            'approveUrl' => $whyNot === null ? MoneyAddress::approval($row->id, 'approve') : null,
            'refuseUrl' => $whyNot === null ? MoneyAddress::approval($row->id, 'refuse') : null,
            'whyNot' => $whyNot,
        ]];
    }
}
