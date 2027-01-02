<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Support;

use App\Core\Time\Clock;
use App\Core\Ui\HomeAsk;
use App\Core\Ui\HomeLine;
use App\Core\Ui\HomePart;
use App\Core\Ui\HomeReads;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Accounts\Support\Scope;
use App\Modules\DoctorPortal\Models\DoctorChat;
use App\Modules\Payments\Support\PayAddress;

/** A question to a doctor that waits for its fee, on the home page (PA-15, WP-26): only for whoever may pay it (DoctorChatPurpose). */
final readonly class ChatHome implements HomePart
{
    private const array SIDE = [PersonBasis::Own, PersonBasis::FamilyManager, PersonBasis::Caregiver];

    public function __construct(private PersonGuard $people, private HomeReads $reads, private Clock $clock) {}

    public function for(HomeAsk $ask): array
    {
        return [self::WAITS => fn (): array => $this->waits($ask)];
    }

    /** @return list<HomeLine> */
    private function waits(HomeAsk $ask): array
    {
        $basis = $this->people->basisOf($ask->viewer, $ask->personId, Scope::ActFor);
        if (! in_array($basis, self::SIDE, true) || ! in_array($this->people->basisOf($ask->viewer, $ask->personId, Scope::Payments), self::SIDE, true)
            || ! $ask->viewer->can('payments.checkout.pay')) {
            return [];
        }
        $open = array_values(InboxChats::query()->where('person_id', $ask->personId)->where('status', 'awaiting_payment')->where('pay_by', '>', $this->clock->now())
            ->orderBy('pay_by')->orderBy('id')->limit(InboxChats::ROWS)->get()->all());
        if ($open !== [] && $basis !== PersonBasis::Own) {
            $this->reads->write($ask, $open, PersonAccess::accessBasis($basis));
        }

        return array_map(static fn (DoctorChat $chat): HomeLine => new HomeLine('chat_fee', PayAddress::chat($chat->person_id, $chat->id), taka: $chat->fee_taka), $open);
    }
}
