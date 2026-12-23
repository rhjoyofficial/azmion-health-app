<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Database\Casts\Bytea;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Models\Person;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The invitations to the signed-in account's own number (plan-WP-08 decision 14): the only way an invitee reaches one, so
 * every other account gets 404. Until it is accepted a card says its kind and nothing else.
 */
final class ReceivedInvitations
{
    /**
     * The kinds with a code. `own_account` (decision 38) is group F's: it joins this list with AcceptOwnAccountMove.
     */
    public const array KINDS = ['family_adult', 'caregiver'];

    /** More open invitations to one number than this are not shown; the first ones are answered first. */
    private const int ON_PAGE = 50;

    public function __construct(private readonly Clock $clock, private readonly ConsentRows $consent) {}

    /** The invitation when it is to this account's number, in any state; else 404. */
    public function own(User $user, string $id): AccountInvitation
    {
        return Str::isUuid($id) ? $this->to($user)->whereKey($id)->first() ?? throw new NotFoundHttpException : throw new NotFoundHttpException;
    }

    /**
     * The open ones of a sender whose account is active: the accept refuses the others (AcceptInvitation), so they are not
     * offered either; one is offered again when a locked account is opened again. The same for an invitation to care for
     * somebody who is removed or switched off now.
     *
     * @return list<array<string, mixed>> ReceivedInvitationRow of types/accounts-pages.d.ts, the oldest first
     */
    public function forPage(User $user): array
    {
        $now = $this->clock->now();
        $rows = $this->to($user)->where('status', 'pending')->where('expires_at', '>', $now)
            ->whereIn('invited_by', User::query()->select('id')->where('status', 'active'))
            ->where(fn (Builder $q) => $q->whereNull('person_id')->orWhereIn('person_id', Person::query()->open()->select('id')))
            ->where(fn (Builder $q) => $q->whereNull('link_valid_until')->orWhere('link_valid_until', '>', $now))
            ->orderBy('created_at')->orderBy('id')->limit(self::ON_PAGE)->get();
        $membership = $rows->contains('kind', 'family_adult') ? ConsentPages::documents($this->consent->current('family_membership')) : [];

        return array_values($rows->map(fn (AccountInvitation $row): array => [
            'invitationId' => $row->id,
            'kind' => $row->kind,
            'expiresAt' => PeopleLists::iso($row->expires_at),
            'codeLength' => 6,
            'documents' => $row->kind === 'family_adult' ? $membership : [],
            'turnsOnTwoStep' => $row->kind === 'caregiver',
            'acceptUrl' => "/app/invitations/{$row->id}/accept",
            'declineUrl' => "/app/invitations/{$row->id}/decline",
        ])->all());
    }

    /** @return Builder<AccountInvitation> */
    private function to(User $user): Builder
    {
        return AccountInvitation::query()->where('phone_hash', Bytea::literal((string) $user->phone_hash))->whereIn('kind', self::KINDS);
    }
}
