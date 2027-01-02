<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support\Moves;

use App\Core\Auth\Contracts\OpenNumberMove;
use App\Models\User;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use App\Modules\Accounts\Support\PeopleLists;
use App\Modules\Accounts\Support\ReturnMark;

/** The support number move that waits on the own account, as long as "This was not me" stops it (ObjectToNumberMove). */
final class OwnNumberMove implements OpenNumberMove
{
    public function of(User $owner): ?array
    {
        $open = PhoneChangeRequest::query()->where('user_id', $owner->id)->where('method', 'support_check')
            ->whereIn('status', ['pending', 'verified'])->orderByDesc('created_at')->orderByDesc('id')->first();
        // On a way back that the mark holds open the press only writes down what this side says: that has its own page, from the SMS.
        if ($open === null || $open->new_phone_enc === null || ReturnMark::stands($open)) {
            return null;
        }

        return [
            'newPhoneLast3' => substr($open->new_phone_enc, -3),
            'askedAt' => PeopleLists::iso($open->created_at),
            'objectUrl' => "/app/phone-moves/{$open->id}/object",
        ];
    }
}
