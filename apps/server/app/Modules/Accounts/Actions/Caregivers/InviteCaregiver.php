<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Caregivers;

use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Models\User;
use App\Modules\Accounts\Actions\Consent\RecordConsent;
use App\Modules\Accounts\Actions\Invitations\CreateInvitation;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\CaregiverLinks;
use App\Modules\Accounts\Support\ConsentRows;
use App\Modules\Accounts\Support\ConsentTarget;
use App\Modules\Accounts\Support\Families;
use App\Modules\Accounts\Support\InviteLimit;
use App\Modules\Accounts\Support\IssuedInvitation;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Accounts\Support\SensitiveAction;
use Illuminate\Support\Facades\DB;

/**
 * The person, or who manages them, invites a caregiver by phone number with the scopes they tick (plan-WP-08 decision
 * 21). Nothing opens yet: the link and its grants come with the accept. Sending it is the consent to share, written
 * on the `caregiver_link` text with the invitation as its target; the accept writes it again for the link. Step-up and
 * cool-off (decision 46).
 */
final class InviteCaregiver
{
    public const string CONSENT = 'caregiver_link';

    public function __construct(
        private readonly PersonGuard $guard,
        private readonly SensitiveAction $sensitive,
        private readonly InviteLimit $limit,
        private readonly CaregiverLinks $links,
        private readonly Families $families,
        private readonly CreateInvitation $invitations,
        private readonly ConsentRows $consent,
        private readonly RecordConsent $record,
    ) {}

    /**
     * @param  string  $phone  E.164
     * @param  list<string>  $scopes  as CaregiverLinks::ordered() gives them
     * @param  array<array-key, mixed>  $versions  document key => the version of the text the form showed
     * @param  string|null  $shownLocale  the language of that text; null: the one of the request
     */
    public function handle(User $actor, string $personId, string $phone, array $scopes, ?int $endPresetDays, array $versions, ?string $shownLocale = null): IssuedInvitation
    {
        $this->guard->authorize($actor, $personId, Scope::Manage);
        $this->sensitive->check($actor);
        ConsentRows::assertVersion($this->consent->current(self::CONSENT)->firstOrFail(), $versions);
        $this->limit->count($actor);
        $phoneHash = BlindIndex::of(BlindIndex::PHONE, $phone);
        if ($actor->phone_hash === $phoneHash) {
            throw new AccountsProblem('invite_self', 422, 'phone');
        }

        return DB::transaction(function () use ($actor, $personId, $phone, $phoneHash, $scopes, $endPresetDays, $versions, $shownLocale): IssuedInvitation {
            $person = $this->guard->lock($personId);
            $this->guard->authorize($actor, $personId, Scope::Manage);
            $account = User::query()->where('phone_hash', Bytea::literal($phoneHash))->where('account_kind', 'patient')->first();
            if ($account !== null) {
                if (in_array($account->id, array_column($this->families->managersOf($person), 'id'), true)) {
                    throw new AccountsProblem('already_manages', 409, 'phone');
                }
                if ($this->links->live()->where('person_id', $personId)->where('caregiver_user_id', $account->id)->exists()) {
                    throw new AccountsProblem('already_linked', 409, 'phone');
                }
            }
            // Again and held: a text published since the check above is not the one that was read.
            $document = $this->consent->held($shownLocale, self::CONSENT)->firstOrFail();
            ConsentRows::assertVersion($document, $versions);
            $issued = $this->invitations->handle($actor, 'caregiver', $phone, personId: $personId, scopes: $scopes, linkValidUntil: $this->links->endOf($endPresetDays));
            $this->record->handle($personId, $document, 'given', 'in_app_tick', 'caregiver_link', $actor, target: new ConsentTarget('account_invitation', (string) $issued->invitation->id));

            return $issued;
        }, 2);
    }
}
