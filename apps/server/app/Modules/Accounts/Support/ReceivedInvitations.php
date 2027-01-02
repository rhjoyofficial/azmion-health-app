<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Database\Casts\Bytea;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Actions\Moves\AcceptOwnAccountMove;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\Moves\PendingMove;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The invitations to the signed-in account's own number (plan-WP-08 decision 14): the only way an invitee reaches one, so
 * every other account gets 404. Until it is accepted a card says its kind and nothing else.
 */
final class ReceivedInvitations
{
    /** `own_account` (decision 38) has no code: AcceptOwnAccountMove takes it, and AcceptInvitation knows nothing of it. */
    public const array KINDS = ['family_adult', 'caregiver', 'own_account'];

    /** More open invitations to one number than this are not shown; the first ones are answered first. */
    private const int ON_PAGE = 50;

    public function __construct(private readonly Clock $clock, private readonly ConsentRows $consent, private readonly PendingMove $moves) {}

    /** What kind of invitation to this account's number it is; null when there is none. */
    public function kindOf(User $user, string $id): ?string
    {
        return Str::isUuid($id) ? $this->to($user)->whereKey($id)->value('kind') : null;
    }

    /** The invitation when it is to this account's number, in any state; else 404. */
    public function own(User $user, string $id): AccountInvitation
    {
        return Str::isUuid($id) ? $this->to($user)->whereKey($id)->first() ?? throw new NotFoundHttpException : throw new NotFoundHttpException;
    }

    /** How many the page of the invitations would offer now, for the home page. */
    public function waiting(User $user): int
    {
        return min($this->open($user)->count(), self::ON_PAGE);
    }

    /** @return list<array<string, mixed>> ReceivedInvitationRow of types/accounts-pages.d.ts, the oldest first */
    public function forPage(User $user): array
    {
        $rows = $this->open($user)->orderBy('created_at')->orderBy('id')->limit(self::ON_PAGE)->get();
        $documents = [
            'family_adult' => $rows->contains('kind', 'family_adult') ? ConsentPages::documents($this->consent->current('family_membership')) : [],
            'own_account' => $rows->contains('kind', 'own_account') ? ConsentPages::documents($this->consent->current(...AcceptOwnAccountMove::TEXTS)) : [],
        ];

        return array_values($rows->map(fn (AccountInvitation $row): array => [
            'invitationId' => $row->id,
            'kind' => $row->kind,
            'expiresAt' => PeopleLists::iso($row->expires_at),
            // Only of an own-account move that waits for the other managers (lead, 23 Dec 2026); null: at once.
            'acceptFrom' => $row->kind === 'own_account' ? $this->moves->from($row) : null,
            'codeLength' => $row->kind === 'own_account' ? null : 6,
            'documents' => $documents[$row->kind] ?? [],
            'turnsOnTwoStep' => $row->kind === 'caregiver',
            'acceptUrl' => "/app/invitations/{$row->id}/accept",
            'declineUrl' => "/app/invitations/{$row->id}/decline",
        ])->all());
    }

    /**
     * The open ones of a sender whose account is active: the accept refuses the others (AcceptInvitation), so they are not
     * offered either; one is offered again when a locked account is opened again. The same for an invitation to care for
     * somebody who is removed or switched off now.
     *
     * @return Builder<AccountInvitation>
     */
    private function open(User $user): Builder
    {
        $now = $this->clock->now();

        return $this->to($user)->where('status', 'pending')->where('expires_at', '>', $now)
            ->whereIn('invited_by', User::query()->select('id')->where('status', 'active'))
            ->where(fn (Builder $q) => $q->whereNull('person_id')->orWhereIn('person_id', Person::query()->open()->select('id')))
            ->where(fn (Builder $q) => $q->whereNull('link_valid_until')->orWhere('link_valid_until', '>', $now));
    }

    /** @return Builder<AccountInvitation> */
    private function to(User $user): Builder
    {
        return AccountInvitation::query()->where('phone_hash', Bytea::literal((string) $user->phone_hash))->whereIn('kind', self::KINDS);
    }
}
