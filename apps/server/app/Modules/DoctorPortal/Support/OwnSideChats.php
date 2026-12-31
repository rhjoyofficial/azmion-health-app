<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Support;

use App\Models\User;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Accounts\Support\Scope;
use App\Modules\DoctorPortal\Models\DoctorChat;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The cases of the inbox on the side of the person they are about (plan-WP-21, routes): whoever may act for the person now. An adult who
 * only reads something of them may not. Every no is the same 404.
 */
final readonly class OwnSideChats
{
    public function __construct(private PersonGuard $people) {}

    /** @return array{0: DoctorChat, 1: PersonBasis} */
    public function find(User $reader, string $chatId): array
    {
        $chat = Str::isUuid($chatId) ? InboxChats::query()->whereKey(strtolower($chatId))->first() : null;
        if ($chat === null) {
            throw new NotFoundHttpException;
        }
        $basis = $this->people->authorize($reader, $chat->person_id, Scope::ActFor);
        if ($basis === PersonBasis::Shared) {
            throw new NotFoundHttpException;
        }

        return [$chat, $basis];
    }

    /**
     * Of the notices: which of these cases this reader may still open.
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    public function readable(User $reader, array $ids): array
    {
        $chats = $ids === [] ? [] : InboxChats::query()->whereKey($ids)->get(['id', 'person_id'])->all();

        return array_values(array_map(static fn (DoctorChat $chat): string => $chat->id, array_filter($chats, fn (DoctorChat $chat): bool => in_array(
            $this->people->basisOf($reader, $chat->person_id, Scope::ActFor), [PersonBasis::Own, PersonBasis::FamilyManager, PersonBasis::Caregiver], true))));
    }
}
